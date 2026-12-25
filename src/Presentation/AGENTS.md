# Presentation Layer – API / HTTP

> **But** : exposer l'API, valider, sécuriser et transformer les données.
> Couche `src/Presentation/`. Règles transverses : voir `AGENTS.md` racine.

---

## Rôle & dépendances

- Gère : ressources API Platform, DTOs d'entrée (Input), Processors / Providers, Presenters, validators, sécurité.
- Peut dépendre de :
  - `CommandBusInterface`, `QueryBusInterface`, DTOs Application (Commands/Queries/Outputs),
  - Domain uniquement pour les **constantes publiques** de Value Objects,
  - Symfony (validation, sécurité, sérialisation), API Platform.
- Ne doit **pas** dépendre de : repositories Doctrine, services `src/Infrastructure/*` (hashers, FS, …), implémentations concrètes des Ports.
  - **Exception** : `stateOptions: new Options(entityClass: ...)` dans `#[ApiResource]` peut référencer une entité Doctrine — couplage imposé par l'ORM bridge d'API Platform, acceptable **uniquement** pour ce paramètre `entityClass`. Aucune ressource de ce service ne s'en sert
    aujourd'hui (pas d'ORM) : la règle PHPat ne l'exclut donc pas, il faudrait l'y ajouter le jour venu.
- Vérifié par `DependencyRule` (`make stan`), trois règles :
  - `testPresentationTalksToApplicationThroughBuses` — d'Application, seuls `Shared\CQRS`, les Commands/Queries
    (pas leurs handlers), les read models et deux Ports : `FileInterface`, `ProductImageUrlResolverInterface`
    (les presenters construisent l'URL publique d'une image). Une constante dont la Presentation a besoin
    vit sur la Query, pas sur un Port (`DisplayListProductQuery::SORT_FIELDS` et ses trois sœurs).
  - `testPresentationIgnoresInfrastructure` — sans exception.
  - `testPresentationNeverBuildsDomainObjects` — du Domain, seuls les `ValueObject` sont visibles. PHPat ne
    distingue pas `CustomerStatus::ACTIVE` de `CustomerStatus::fromInt()` : l'appel de factory reste à chercher
    à part (skill `regle-dependance`).

---

## Flux typique

**Écriture** (POST/PUT/PATCH/DELETE) :
```
HTTP Request → Input DTO (validation) → Processor → Command → CommandBus → Handler → Domain/Ports → Output → Resource
```

**Lecture** (GET/collection) :
```
HTTP Request → Provider → Query → QueryBus → Handler → Read model → Presenter → Resource
```

---

## Structure recommandée

```text
src/Presentation/
├── User/
│   ├── ApiResource/   # Endpoints API Platform
│   ├── Dto/           # DTOs d'entrée (Input + validation)
│   ├── State/         # Processors / Providers (CQRS côté API)
│   ├── Presenter/     # Domain/Output → Resource
│   ├── Security/      # Traits & helpers de sécurité
│   └── Validator/     # Validateurs personnalisés Symfony
└── Shared/
    ├── Adapter/       # SymfonyFileAdapter → FileInterface
    └── State/         # Providers/Processors génériques
```

---

## Providers / Processors (State)

- Valider le type de `$data` (ou la présence des `$uriVariables`) et lever `LogicException(PresentationErrorCode::INVALID_INPUT->value)` si incohérent.
- Construire un `...Command` / `...Query` et dispatcher via les Buses (`CommandBusInterface` / `QueryBusInterface`) — **jamais** d'appel direct à `handle()`.
- Convertir les outputs Domain en ressources via un Presenter (ex. `UserResourcePresenter`).
- Presentation ne crée ni n'injecte de Handlers.
- La logique de **rendu** (mapping/formatage) se fait ici (Presenter), **pas** dans un handler Application.

---

## Validation & Sécurité

- Validation dans les DTOs Presentation (`Assert\*`, validators custom) — côté HTTP uniquement, **pas de logique métier**.
- Un message de contrainte écrit à la main (`message:`, `minMessage:`, `maxMessage:`…) est en anglais et reçoit sa traduction française dans `translations/validators.fr.xlf`, en `trans-unit` d'`id` `shop.…` : la violation arrive dans la langue de la requête. `ValidationTranslationsTest` casse sinon.
- Les Value Objects Domain ne sont autorisés dans Presentation **que pour leurs constantes publiques** : rôles dans les expressions de sécurité, choix Symfony (`Assert\Choice`) ou valeurs par défaut API. Presentation ne construit, ne type ni ne transporte jamais une instance de VO Domain (`new`, `from*()`, propriété/paramètre/retour typé VO).
- Les Inputs et les `Command`/`Query` restent scalaires (sauf exceptions transverses explicitement admises, comme `Pagination` et `FileInterface`) ; la conversion scalaire → VO et la validation des invariants métier se font dans le handler Application.
- Sécurité : `security` / `security_post_denormalize` sur les opérations API Platform ; `Security` Symfony dans les Processors/Providers si besoin.
- Endpoints `/me` : utiliser `CustomerMeSecurityTrait` (garantit 401/403 correct, entry point JWT) — ne pas lever d'exception HTTP directe.
- Rôles écrits en toutes lettres dans les expressions `security` : `"is_granted('ROLE_ADMIN')"`. Ce sont
  les valeurs du claim `roles` du JWT, signé par `service_identity` ; ce service ne les valide pas, et leur
  hiérarchie vit dans `config/packages/security.yaml`.

---

## API Platform

- `shortName` sur `#[ApiResource]`, `name` stable sur chaque `Operation`.
- UUID : `App\Presentation\RouteRequirements::UUID` pour les paramètres `{id}`.
- **Variable d'URI ≠ identifiant de la ressource** : si l'`uriTemplate` a une variable qui ne correspond pas à l'identifiant (ex. `/cart/items/{productId}` sur `ShopCart` identifié par `id`), API Platform génère par défaut une `uriVariable` nommée `id` → `InvalidIdentifierException` → **404 « Invalid uri variables »**. Déclarer alors explicitement : `uriVariables: ['productId' => new Link(fromClass: SelfResource::class, identifiers: ['productId'])]`. La propriété (`productId`) n'existant pas sur la ressource, aucune transformation n'est tentée et la valeur brute (string) arrive dans le Processor/Provider. Ajouter aussi `read: false` quand l'opération n'a ni `provider` ni `stateOptions` (cible résolue par le Processor, ex. via le client courant).
- Endpoints sécurisés : `security` + OpenAPI `security: [['ApiKeyAuth' => []]]`.
- Pagination : `PaginatedCollectionProvider` → attributs Request `_total_items` / `_total_pages` → `PaginationHeaderListener` produit `X-Total-Count` / `X-Total-Pages`. **Ne pas recalculer/poser manuellement** ces headers.
- Pas d'endpoints hors API Platform si `ApiResource` + `Provider/Processor` suffit.
  - **Seule exception : `GET /health`** (`Shared/Controller/HealthController`), contrôleur Symfony.
    Une sonde doit dépendre du moins de choses possible : hors préfixe `/api`, hors OpenAPI, sans
    sérialiseur ni provider, sans aucune dépendance d'infrastructure. Même contrat dans
    `service_identity`. Test : suite `api.health`, qui n'hérite pas de `BaseTest`.

---

## Sérialisation & groupes

- Convention `snake_case` basée sur `shortName` : `user:read`, `send_mail:write`.
- Champ réservé aux admins : `#[ApiProperty(security: "is_granted('ROLE_ADMIN')")]` sur la propriété de la
  ressource (ex. `ProductResource::$category`). Pas de groupe `{shortName}:admin` : `AdminGroup`, qui
  l'ajoutait, a été retiré, aucune propriété ne le portant plus.
- Ne pas créer de groupes ad-hoc non liés au `shortName`/opération.
- Les groupes `:read` vivent sur les ressources, les groupes `:write` sur les Inputs **seulement**. Un
  groupe d'écriture posé sur une ressource référencée par IRI dans un Input (`CategoryResource`) rend
  la relation embarquable (`writableLink`) : `{"parent": {"id": …}}` était accepté à côté de l'IRI, et
  un objet sans `id` répondait 500.

### Décision : la ressource est la réponse — pas d'Output DTO (2026-12-02)

C'est le patron que recommande la documentation d'API Platform 4, **« DTO as a Resource »**
(*Using Data Transfer Objects*) : la classe marquée `#[ApiResource]` **est** le DTO, et devient le
contrat de l'API. Les *General Design Considerations* la décrivent comme un POPO qui porte la **forme
publique** de l'endpoint (approche *design-first*), sans lien avec la persistance, hydratée par un
**state provider** et lue par un **state processor**, et dont API Platform tire la documentation
OpenAPI. C'est déjà ce qui découple ici le contrat HTTP du modèle interne. Les `input:` / `output:` y
sont des options pour une opération qui s'écarte de cette forme. L'exemple de la doc (`GetCollection`
avec `output: BookCollection::class`) repose sur `stateOptions` et l'ObjectMapper vers une entité
Doctrine, ce qui ne correspond à aucun des deux services. Un Output n'est donc pas « la façon propre »
de contrôler ce qui sort : les groupes de la ressource le font, sans perdre ce que la ressource apporte.

La classe `#[ApiResource]` porte la forme de l'item **et** de la collection ; les groupes, posés par
`AutoGroup` (`{shortName}:item:read`, `{shortName}:col:read`…), font la différence. Une classe d'Output
n'existe que pour un objet imbriqué qui n'est pas une ressource (`CartLineOutput`).

Des Output DTO pour les réponses (`output:` sur les opérations) ont été essayés en trois variantes, puis
abandonnés. **Ne pas reproposer cette migration**, même limitée aux collections, sans répondre d'abord
à chacun de ces points :

- **`Cache-Tags`.** API Platform ne tire ces en-têtes que des ressources qu'il sérialise. Un Output n'en
  porte aucun : un item servi par un Output n'est plus purgé par les BAN de Varnish (24 h de cache). Les
  contournements essayés — tags déclarés à la main dans les providers, attribut sur l'Output + `TagCollector`
  — ont été refusés : du code à maintenir pour retrouver ce qu'API Platform fait seul.
- **Collections.** Avec un Output, elles perdent le tag de chacun de leurs éléments et ne sont plus
  purgées que parce que `CatalogHttpCacheTags` vise toujours l'IRI des collections — un invariant
  implicite que rien ne teste.
- **IRI aléatoires.** API Platform donne à chaque Output une IRI skolem (`/.well-known/genid/…`) qu'il
  ajoute à `Cache-Tags` : l'en-tête grossit jusqu'au 502 de nginx, sauf à remplacer son collecteur de
  tags (`api_platform.http_cache.tag_collector`), point d'extension couplé à ses internes.
- **Sécurité.** `#[ApiProperty(security)]` ne s'applique pas à un Output : la règle « réservé aux
  admins » part dans le code des providers, et se retrouve écrite deux fois (item, collection).
- **IRI dans un Input.** API Platform résout `parent` / `category` par le provider du GET et exige une
  `CategoryResource` en retour : un provider qui renvoie un Output casse la résolution (« Invalid IRI », 500).
- **Bilan.** Une douzaine de classes de plus, les groupes dupliqués pendant la transition, pour un gain
  qui se limitait à une doc OpenAPI plus précise des collections.

---

## Uploads & fichiers (multipart)

- Déclarer `inputFormats: ['multipart' => ['multipart/form-data']]` et documenter le `RequestBody` OpenAPI (`format: binary`).
- Désérialisation via `MultipartDecoder` + `UploadedFileDenormalizer`.
- URLs fichiers : s'appuyer sur la couche de normalisation / upload Vich, sans calcul d'URL à la main dans les ressources.
- Adapter l'`UploadedFile` → `FileInterface` via `SymfonyFileAdapter` **avant** d'appeler Application — ne jamais faire transiter `UploadedFile` dans Application/Domain.

---

## Tests Presentation

Suites : `pres.state.catalog`, `pres.state.shared` (garde-fou `StateTestCoverageTest`) ; API (exécutables seulement si la stack Docker tourne, cf. `AGENTS.md` racine) : `api.catalog.category`, `api.catalog.product`.

L'intégration Doctrine d'API Platform étant coupée dans ce service, **tous** les providers et processors sont écrits à la main : `pres.state.shared` couvre donc l'intégralité du chemin HTTP de lecture et d'écriture, pas un résidu.

- Ne jamais modifier `tests/Presentation/Api/BaseTest.php` pour faire passer un test API spécifique. Ce helper est transverse. Le faire si demande explicite de refactor global de `BaseTest`.
- Tests API : ne pas utiliser `ApiTestCase::findIriBy()` pour résoudre l'IRI d'une fixture quand les `ApiResource` Presentation sont séparées des entités Doctrine (`stateOptions: entityClass`). API Platform reçoit alors l'entité Doctrine, qui n'est pas une ressource exposée, et peut générer une IRI Skolem (`/.well-known/genid/...`). Résoudre l'entité avec `getInstance(...)`, asserter son type, puis construire l'IRI attendue depuis la route API réelle (`self::URL_API_OPE . '/' . $entity->getId()->toString()`). `findIriByHttp()` reste réservé aux cas où la valeur recherchée dépend réellement du rendu HTTP, notamment les champs traduits.

### Conventions de test (à suivre pour tout nouveau test)

Tout nouveau test de State **doit** reproduire les conventions des tests existants (`State/Shop/Customer`, `State/Shop/Catalog`, `State/Shop/Ordering`). Ne pas réinventer un autre style.

- **Test unitaire pur** : `final class …Test extends PHPUnit\Framework\TestCase` (pas de `KernelTestCase`/conteneur). Namespace = miroir de `src/` (cf. règle d'arborescence ci-dessous).
- **Doubles** :
  - **Mocker** les Buses (`CommandBusInterface`, `QueryBusInterface`) et l'`Operation`.
  - **Instancier les vrais collaborateurs** `CurrentCustomerResolver` et les `Presenter` (ne **pas** les mocker) : ils font partie du comportement à vérifier.
  - `Security` mocké/stub ; utiliser `CustomerUserTrait::createUser($uuid)` pour les endpoints `/me`.
  - `createMock(...)` quand on pose des attentes ; `createStub(...)` sur les chemins négatifs où le collaborateur ne doit pas être sollicité.
  - Verrou systématique dans `setUp()` : `$this->operation->expects($this->never())->method('getName');`.
- **Assertions sur le dispatch** : via `willReturnCallback`, vérifier dans la closure (1) `assertInstanceOf(…Command|…Query::class, $arg)`, (2) l'égalité des Value Objects avec `->equals(…)` (jamais `assertSame` sur deux VOs), (3) `assertSame` sur les scalaires. Quand un même Bus reçoit plusieurs messages (ex. résolution du client + requête métier), brancher sur `instanceof` et `exactly(N)`.
- **Cas couverts par State** : au minimum le **chemin nominal** (résultat = bonne `Resource` + champs clés mappés) **et** chaque **chemin d'erreur** levant `LogicException(PresentationErrorCode::INVALID_INPUT->value)` (`expectException` + `expectExceptionMessage`). Sur les chemins d'erreur, asserter que les Buses **ne sont pas** appelés (`expects($this->never())->method('dispatch')`).
- **Garde d'`uriVariable` identifiante** : valider l'identifiant brut avec `!is_string($raw) || '' === $raw` (rejette à la fois le non-string **et** la chaîne vide), puis le réutiliser pour construire le VO. Tester les **deux** rejets : variable absente (`[]` → `null`) et chaîne vide (`['productId' => '']`). Ne pas se contenter d'un seul `!is_string(...)`, qui laisse passer `''`.
- **Données de test** : UUID littéraux fixes et lisibles ; construire les modèles Domain via `reconstitute(...)` (arguments nommés) et les read models via leur constructeur (arguments nommés). Factoriser la création d'un agrégat dans une méthode privée `create…()` du test (cf. `createAddress`, `createCart`).
- **Retour `void`** (Delete/Clear) : appeler `process(...)` sans capturer le retour ni `assertNull` (PHPStan rejette `assertNull` sur `void`) ; la couverture vient des attentes sur les mocks (`expects(...)`) et des assertions dans les callbacks. Pour un Processor retournant `?object`, en revanche, `assertNull($result)` reste valide.

### Couverture garantie (garde-fou)

La présence d'un test par **State** (Provider/Processor API Platform) est **vérifiée automatiquement** :
`StateTestCoverageTest` (suite `pres.state.shared`) scanne `src/Presentation/**/State` et casse le build
dès qu'un Provider/Processor est livré sans test.

- Tout nouveau Provider/Processor doit donc être accompagné de son test, sinon `pres.state.shared` échoue.
- Les **Presenters ne sont pas garde-fous** : ils sont exercés indirectement par les tests des States qui les consomment.
- L'arborescence des tests **reflète `src/`**, en remontant le segment `State` :
  `src/<Context>/State/<rest>/<Name>.php` → `tests/Unit/State/<Context>/<rest>/<Name>Test.php`
  (ex. `Catalog/State/Category/CategoryGetProvider` → `State/Catalog/Category/CategoryGetProviderTest`).
- Le code pas encore branché peut être listé dans `StateTestCoverageTest::EXCLUDED` (FQCN + commentaire) ;
  **retirer l'entrée dès qu'il est implémenté**.

---

## Checklist Presentation

- [ ] Aucune dépendance vers les repos / services de `src/Infrastructure/`.
- [ ] Communication avec Application **uniquement** via `CommandBusInterface` / `QueryBusInterface`.
- [ ] Input HTTP → Input DTO → Command/Query — pas de Domain direct dans les endpoints.
- [ ] Output Application/Domain → Presenter → Resource API.
- [ ] Chaque State (Provider/Processor) a son test (garde-fou `StateTestCoverageTest`, suite `pres.state.shared`), conforme aux **conventions de test** (Buses mockés, Resolver/Presenter réels, chemins nominal + erreur).
- [ ] Validation & sécurité gérées ici, pas dans Application/Infra.
