# Infrastructure Layer – Adapters & Frameworks

> **But** : implémenter les Ports Application et encapsuler les frameworks.
> Couche `src/Infrastructure/`. Règles transverses : voir `AGENTS.md` racine.
>
> **Ce fichier décrit `service_shop`.** La persistance est MongoDB via Doctrine
> **ODM** ; il n'y a ni ORM, ni migration, ni clé étrangère. RabbitMQ est le broker **interne** du
> service (transport `async`), jamais partagé. Redis est autorisé seulement
> pour le cache applicatif dédié et partagé entre les replicas de ce service. DQL, `Paginator`,
> `#[ORM\Index]` et un `OneToMany` inverse ne s'appliquent pas ici.

---

## Rôle

- Implémenter **tous les Ports** Application : repositories, horloge, slug, résolution d'URL d'image.
- Encapsuler : Doctrine ODM, Symfony (services, events, console), Ramsey (UUID), système de fichiers.
- Implémenter les buses CQRS avec les bus Symfony Messenger **synchrones** et héberger leurs
  middlewares techniques.

---

## Dépendances

- Infrastructure peut dépendre de : `App\Application\...\Port\...Interface` (Ports seulement),
  `App\Domain\...` (agrégats, VOs, events), frameworks & libs externes.
- Infrastructure ne doit **jamais** dépendre de `App\Presentation\*`.
- « Ports seulement » se lit au sens large : ce qu'Application expose comme **contrat** —
  `…\Port\*`, `Shared\CQRS\*` (buses, interfaces de messages, pour les adapters Messenger) et
  `…\ReadModel\*`. Jamais un use case (Command, Query, Handler) ni un service applicatif.
- **Une exception, les handlers d'intégration** (`Symfony/Messenger/Event/Integration/Identity/Handler/`) :
  adaptateurs d'entrée du bus, ils traduisent un fait de `service_identity` en **Command** qu'ils
  dispatchent sur `CommandBusInterface`. Ils peuvent nommer la Command, jamais son handler ni une Query.
- Vérifié par `DependencyRule::testInfrastructureSeesOnlyApplicationContracts`,
  `testIntegrationHandlersDispatchCommandsOnly` et `testInfrastructureIgnoresPresentation` (`make stan`).

---

## Ports → Implémentations

| Port (Application) | Implémentation | Emplacement |
|---|---|---|
| `Shared\Port\ClockInterface` | `SystemClock` | `Adapter/Time/` |
| `Shared\Port\TransactionalInterface` | `MongoTransactional` | `Persistence/Mongo/` |
| `Shared\Port\SlugGeneratorInterface` | `SymfonySlugGenerator` | `Adapter/Slug/` |
| `Shared\Port\FileInterface` | `SymfonyFileAdapter` | **`src/Presentation/Shared/Adapter/`** |
| `Shared\Port\DomainEventBusInterface` | `MongoDomainEventBus` | `Symfony/Messenger/Event/Domain/` |
| `Catalog\Port\CategoryRepositoryInterface` | `MongoCategoryRepository` | `Persistence/Mongo/Catalog/` |
| `Catalog\Port\ProductRepositoryInterface` | `MongoProductRepository` | `Persistence/Mongo/Catalog/` |
| `Catalog\Port\ProductImageUrlResolverInterface` | `ProductImageUrlResolver` | `Adapter/Storage/Catalog/` |
| `Catalog\Port\ProductImageStorageInterface` | `S3ProductImageStorage` | `Adapter/Storage/Catalog/` |
| `Catalog\Port\ProductImageValidatorInterface` | `NativeProductImageValidator` | `Adapter/Storage/Catalog/` |

Deux points contre-intuitifs dans ce tableau :

- **`FileInterface` est implémenté dans Presentation**, pas ici : `SymfonyFileAdapter` enveloppe un
  `UploadedFile` HTTP, il n'a de sens qu'au contact de la requête. Ce n'est pas une entorse à corriger.
- **`MongoDomainEventBus` vit dans `Symfony/Messenger/`, pas dans `Persistence/`**, alors qu'il
  écrit un document. Il n'est pas un repository : il encode un message avec le codec Messenger et
  délègue l'écriture à `Persistence/Mongo/Outbox/DomainEventOutbox`, seul endroit qui connaisse le
  `DocumentManager`. C'est cette séparation qui permet au `send()` du transport de réutiliser
  exactement le même encodage.

### Le binding est implicite, et c'est fragile

`config/services.yaml` ne déclare **aucun alias** Port → Implémentation. Symfony les crée seul :
lorsqu'une interface n'a **qu'une seule** implémentation enregistrée, il l'aliase automatiquement.

Conséquence à connaître avant d'ajouter une seconde implémentation d'un Port existant (un décorateur,
un cache, un double) : l'alias automatique disparaît et l'injection casse au moment de la compilation
du conteneur. Il faut alors déclarer l'alias explicitement. Ne pas en conclure qu'il faut aliaser
préventivement — le comportement par défaut est correct tant qu'il n'y a qu'une implémentation.

### Contrats internes à Infrastructure (≠ Ports)

Une interface dont **aucun** use case ni service applicatif n'est consommateur n'est pas un Port :
elle reste dans `src/Infrastructure/`, à côté de son implémentation — **sauf quand cette
implémentation connaît le schéma**, voir « Où vit l'accès Mongo » plus bas.

| Contrat interne | Implémentation | Consommateurs |
|---|---|---|
| `Adapter\Uuid\UuidGeneratorInterface` | `RamseyUuidGenerator` | repositories Mongo |
| `Adapter\Cache\QueryCacheInterface` | `SymfonyTagAwareQueryCache` | les deux middlewares de cache |
`QueryCacheInterface` est un contrat interne **par test** : aucun use case ne consomme son adapter.
`CacheableQueryInterface`, côté Application, décrit ce qui est cachable — jamais où ni comment.

`ProductImageStorageInterface` existe parce que les handlers de commande déposent puis, après un
commit réussi, effacent les images. Auparavant le dépôt vivait dans
`MongoProductRepository::updateImage()` — un repository qui écrivait sur le disque, et un agrégat dont
l'image changeait sans qu'il le sache, donc sans pouvoir enregistrer d'événement.

Les images de produit reçoivent un nom aléatoire et une extension canonique dérivée du MIME vérifié,
et vivent dans le **bucket S3 du service**, jamais sur le disque d'un conteneur : `nginx` ne voyait
pas les fichiers écrits par `app` (`ARCHITECTURE.md`, blocage n°1). Un nom appartient à un seul
produit et n'est jamais réécrit, donc l'ancienne image peut être supprimée directement après le
commit, sans comptage ni worker, et chaque objet porte un `Cache-Control` immuable.

`S3ProductImageStorage` est la seule implémentation chargée depuis `src/`, donc auto-aliasée.
Le double `InMemoryProductImageStorage` vit dans `tests/` : seul `when@test` l'enregistre et
déclare l'alias qui le substitue. Le client `S3Client` est construit par
`Adapter/Storage/BoundedS3ClientFactory` (30 s par appel, tentatives comprises). Détail, dev et
production : [`docs/image_storage.md`](../../docs/image_storage.md).

> Avant de créer une interface dans `src/Application/…/Port`, vérifier qu'elle est bien injectée par
> un handler ou un service applicatif. Sinon → `src/Infrastructure/`.

---

## Rangement de `Adapter/` — règle

**`Adapter/` est rangé par fonction**, jamais par module : `Cache/`, `Encoder/`, `Slug/`,
`Storage/`, `Time/`, `Uuid/`. Dans une fonction que plusieurs modules implémentent, **un dossier par
module**, et ce qui leur est commun reste à plat à côté d'eux :

```text
Adapter/Storage/
├── BoundedS3ClientFactory.php   le client S3 borné, commun à tous les modules
└── Catalog/                     S3ProductImageStorage, NativeProductImageValidator, ProductImageUrlResolver
```

Une nouvelle fonction ouvre son dossier au premier niveau d'`Adapter/`, sur le même modèle. C'est
la règle de `service_community`, qui l'applique à cinq modules.

`tests/` le reproduit.

---

## Persistance MongoDB

### Où vit l'accès Mongo

**Un fichier qui connaît le schéma vit dans `src/Infrastructure/Persistence/`.** Le critère n'est pas
« est-ce un document ? » mais « ce fichier nomme-t-il une collection, un champ, ou un opérateur du
pilote ? ».

Co-localiser interface et implémentation reste la norme — `Adapter/Uuid/`, `Adapter/Cache/`, dossiers
nommés par la **fonction**, implémentation nommée par la technologie. Ramsey et le cache Symfony ne
nomment aucune collection, donc rien ne les sépare de leur contrat.

Dès que la persistance entre en jeu, ce service sépare, et il le fait déjà deux fois :

| Contrat, chez ses consommateurs | Accès Mongo, dans `Persistence/` |
|---|---|
| `Application/Customer/Port/CustomerRepositoryInterface` | `Persistence/Mongo/Customer/MongoCustomerRepository` |
| `Symfony/Messenger/Transport/MongoOutboxTransport` | `Persistence/Mongo/Outbox/DomainEventOutbox` |

Le transport de l'outbox est le cas le plus parlant : il vit dans `Symfony/` parce qu'il implémente
un contrat Messenger, et **délègue tout accès collection** à `DomainEventOutbox`. Son propre docblock
le dit — « ce qui garde Doctrine hors de `Symfony/` ».

Mettre un contrat auprès de son adaptateur de persistance coûterait trois choses : la flèche de
dépendance s'inverserait (le consommateur dépendrait du paquet de persistance jusque dans son
namespace), le nom laisserait croire que Doctrine fait partie du contrat, et un second adaptateur —
un double en mémoire dans un test, un stockage Redis — n'aurait plus de place logique.

Vérification, qui ne doit rendre que les exceptions ci-dessous :

```bash
grep -rn '^use Doctrine' src/ | grep -v 'src/Infrastructure/Persistence'
```

- **Exception assumée** : les fixtures (`Symfony/DataFixtures/**`) étendent le `Fixture` du bundle et
  reçoivent un `ObjectManager`. Il n'existe pas de version sans Doctrine.
- **Exception assumée** : `Symfony/Command/Catalog/NbProductCommand` injecte le `DocumentManager`,
  interroge `CategoryDocument` et flushe lui-même. C'est un outil de **réparation ponctuel** du
  compteur dénormalisé, pas un chemin nominal : les cas d'usage du catalogue maintiennent déjà
  `nbProduct` dans la transaction qui écrit le produit. Aucun repository n'est impliqué, et la
  commande pilote sa propre transaction ODM — l'extraire derrière un contrat ajouterait une
  indirection sans rien protéger. Son docblock porte le même raisonnement.

### Contrat des repositories

- `save()` et `delete()` se contentent de `persist()` / `remove()` ;
- le flush unique est déclenché par `MongoTransactional::transactional()` ;
- **aucun `flush()` dans un repository.** L'ODM ne rend transactionnelles que les opérations d'un
  même flush : en ajouter un casserait l'atomicité sans faire échouer un seul test existant.

Détail et garde-fou : [`docs/src/Infrastructure/Persistence/Mongo/MongoTransactional.md`](../../docs/src/Infrastructure/Persistence/Mongo/MongoTransactional.md).

### Ce que la base ne fait plus pour nous

MongoDB n'a ni clé étrangère, ni cascade. La suppression d'une catégorie est donc autorisée par
l'agrégat uniquement si elle est vide et sans enfant ; le repository retire alors son seul document.
Gedmo Tree maintient le materialized path, le `level` et la propagation des descendants dans le flush
unique de `MongoTransactional`. Le parent est une `ReferenceOne` ODM stockée comme identifiant ; ne
pas réintroduire un champ persistant `parentId` en parallèle. L'invariant qui nécessite encore du
code explicite est :

- **le `nbProduct` dénormalisé** — maintenu par le **cas d'usage** (`increaseProductCount()` /
  `decreaseProductCount()`), jamais par le repository. Tout code qui crée des produits hors use case
  (un seed, une commande) doit l'incrémenter lui-même, sinon le premier `DELETE` échoue sur
  « Product count cannot be negative ».

### Index & contraintes

- Déclarés **dans le document** via les attributs `#[MongoDB\UniqueIndex]` / `#[MongoDB\Index]`,
  nommés explicitement (`category_title_uniq`, `product_category_idx`).
- **Aucune migration ne les pose** : `make db-index` (`doctrine:mongodb:schema:create --index`).
  C'est une étape manuelle, et elle fait partie de `make install`.
- Ce sont eux — et non les `findByTitle()` des handlers, qui sont des check-then-act — qui
  garantissent réellement l'unicité des titres et des slugs.

### Mapping Domain ↔ Document

- Documents ODM **≠** agrégats Domain, mappers dédiés (`CategoryMapper`, `ProductMapper`).
- Le mapper consomme des VOs Domain et appelle `reconstitute()` pour reconstruire l'agrégat **sans
  événements**, en préservant les timestamps Domain.
- Les documents sont exclus du conteneur (`config/services.yaml`) : ce sont des structures de données,
  pas des services.

---

## `Messenger/Event/` : deux provenances, deux branches

```text
Symfony/Messenger/Event/
├── Domain/                             ← nos propres Domain Events, lus dans notre outbox
│   ├── MongoDomainEventBus.php
│   ├── PublishedDomainEventCollector.php
│   └── Handler/
├── Integration/                        ← les faits des autres services, un dossier par émetteur
│   └── Identity/                       ← ce que `service_identity` publie sur le bus
│       ├── UserIntegrationEventSerializer.php   la frontière : JSON du contrat → message
│       ├── Message/                    le contrat, une classe par type
│       ├── Handler/                    traduit un fait en Command du module Customer
│       └── Fallback/                   type inconnu acquitté, corps invalide conservé
└── Inbox/                              ← partagée par les deux branches
    ├── ProcessedEventLedgerInterface.php
    └── ProcessedEventSource.php        ses deux cases : `bus.identity` et `outbox`
```

**Règle, la même dans les trois services** : rien ne se pose à plat dans `Event/`, et `tests/`
reproduit cette arborescence. Un nouvel émetteur ajoute son dossier sous `Integration/` sans toucher
aux autres.

Les deux branches aboutissent sur le **même bus** (`event.bus`), par deux transports différents, et
c'est pourquoi elles sont sœurs plutôt qu'étrangères. Ce qu'elles partagent est rangé à part, dans
`Inbox/` : le registre, dont l'enum de provenance énumère les deux flux.

Ne pas les fondre : un message d'intégration n'est pas un Domain Event de ce service, et le
confondre a des conséquences silencieuses — voir la section « Événements d'intégration » plus bas.

---

## Domain Events : l'outbox rejoint le flush

Trois classes, trois responsabilités qu'il ne faut pas fondre :

| Classe | Emplacement | Rôle |
|---|---|---|
| `MongoDomainEventBus` | `Symfony/Messenger/Event/Domain/` | implémente le Port, encode, pose le `BusNameStamp` |
| `MongoOutboxTransport` | `Symfony/Messenger/Transport/` | traduit `OutboxRecord` ↔ `Envelope`, acquitte |
| `DomainEventOutbox` | `Persistence/Mongo/Outbox/` | **seul à connaître Doctrine** : `persist()`, `claim()`, `remove()` |

Le découpage n'est pas cosmétique : il fait tenir la règle « aucune référence à Doctrine hors
`Persistence/` ». Les deux classes `Symfony/` ne manipulent que des chaînes déjà sérialisées et des
`OutboxRecord`.

**La règle** : `DomainEventOutbox::enqueue()` fait `persist()` et **ne flushe pas**, donc la ligne
rejoint le flush unique de `MongoTransactional` et commite avec l'agrégat. Son pendant
`enqueueAndFlush()` engage tout de suite, et n'est appelé que par le `send()` du transport. Toute écriture émise par le pilote à côté de ce
flush — `insertOne()`, ou un `SenderInterface` qui écrit tout de suite — s'engagerait seule et
survivrait au rollback, **sans lever d'erreur**.

Ne pas transposer la logique d'un transport SQL : `doctrine://` rejoint la transaction ouverte parce
qu'il emprunte la connexion DBAL courante.

`enqueueAndFlush()` **flushe**, seule exception à la règle « seul `MongoTransactional` flushe ». Il ne sert qu'aux chemins de reprise, exécutés hors transaction métier : retry différé,
copie vers `failed_domain_events`, `messenger:failed:retry`. Le chemin nominal ne l'emprunte pas.

Le transport et son stamp sont **exclus de l'autowiring** (`config/services.yaml`) : leurs arguments
scalaires viennent de la DSN, via `MongoOutboxTransportFactory`.

Cycle complet, retry, idempotence : [`docs/domain_events.md`](../../docs/domain_events.md).

---

## Événements d'intégration : ce qui vient de l'autre service

`Symfony/Messenger/Event/Integration/` porte ce que `service_identity` publie sur le bus — trois
messages, leur sérialiseur, et les handlers qui les traduisent en commandes. C'est la branche sœur
de `Event/Domain/`, et le nom du dossier est la seule chose qui empêche de les confondre à la
lecture. Rien de tout cela n'appartient au
Domain : ce sont des faits **de l'émetteur**, dans son vocabulaire, et **aucune classe n'est partagée
entre les deux services**.

| Classe | Rôle |
|---|---|
| `UserIntegrationEvent` + ses trois enfants | le contrat, une classe par type |
| `UserIntegrationEventSerializer` | JSON → message, et relecture de ses propres renvois de retry. Ne lève jamais sur le contrat : rend `UndecodableIntegrationEvent` |
| `Symfony/Messenger/Failure/KeepFailedReplayInFailureTransportListener` | un rejeu raté (`messenger:failed:retry`) retourne dans sa file d'échec, au lieu de partir dans la globale ou d'être supprimé |
| `UndecodableIntegrationEvent` + `Handler/RejectUndecodableIntegrationEventHandler` | un corps qui viole le contrat, conservé : rejeté sans retry vers `failed_user_events`, relu à chaque `messenger:failed:retry` |
| `Handler/*` | `once()` autour du dispatch |
| `Symfony/Messenger/Transport/BusOutageTolerantTransport` | décore `user_events` : un bus injoignable fait attendre le consommateur au lieu de le tuer ; jette la réception ratée et prouve le retour du bus |
| `Symfony/Messenger/Transport/DatabaseOutageTolerantTransport` | décore `domain_events` : un MongoDB injoignable fait attendre le consommateur de l'outbox au lieu de le tuer ; identifiants refusés et erreurs permanentes remontent |
| `Symfony/Messenger/Transport/BrokerOutageTolerantTransport` | décore `async` : un RabbitMQ injoignable fait attendre le consommateur au lieu de le tuer ; seule une `AMQPConnectionException` compte comme une panne |
| `Symfony/Messenger/Transport/BoundedSqsTransportFactory` | remplace la fabrique SQS de FrameworkBundle : chaque requête bornée à 30 s, pour qu'une connexion coupée sans réponse devienne une indisponibilité |

Trois règles, dont deux dont l'oubli ne lève rien :

- **Un handler traduit, il ne décide pas.** Pas de lecture, pas de règle, et surtout **pas de
  `transactional()`** : le cas d'usage ouvre la sienne, et une transaction englobante perdrait
  l'atomicité en silence.
- **Le marquage de l'inbox suit l'effet** : c'est l'ordre que tient `once()`, par
  `markProcessedAndFlush()`. La transaction du cas d'usage est déjà validée, un `markProcessed()`
  sans flush derrière n'écrirait rien.
- **Jamais `DomainEventInterface` sur un message d'intégration, jamais `sign: true` sur leurs
  handlers.** La signature est un HMAC de `kernel.secret` ; l'émetteur ne l'a pas, et chaque message
  serait refusé à la lecture, donc supprimé de la file.
- **Le décorateur ne tolère que l'indisponibilité** : réseau, 5xx, throttling. Élargi à toute
  `TransportException`, il ferait attendre en silence un consommateur mal configuré au lieu de le
  laisser mourir bruyamment. Un corps qui viole le contrat ne l'atteint plus — le sérialiseur le
  conserve —, et un renvoi de retry illisible doit continuer à remonter : c'est un bug d'ici. Il doit
  aussi reprendre **toutes** les capacités du transport SQS : Messenger les active par `instanceof`,
  et une capacité oubliée disparaîtrait sans erreur.

Détail, pièges du transport et vérification de bout en bout :
[`docs/integration_events.md`](../../docs/integration_events.md).

---

## CQRS : Messenger en adaptateur synchrone

`MessengerCommandBus` / `MessengerQueryBus` (`Symfony/Messenger/CQRS/`) exigent exactement un
`HandledStamp` et renvoient son résultat. Router un message CQRS vers un transport asynchrone
casserait ce contrat, puisqu'il n'y aurait plus de résultat immédiat.

`QueryCacheMiddleware` (sur `query.bus`) et `CacheInvalidationMiddleware` (sur `command.bus`) sont
actifs. Les brancher **séparément** est une erreur : le cache sans son invalidation servirait des
lectures périmées dès la première écriture.

L'invalidation vit dans un middleware et non dans une réaction du worker, pour purger après le commit
et **avant la réponse** : confiée au worker, elle arriverait après que le client a relu.

Le pool `cache.tag` utilise le Redis dédié du service et `cache.adapter.redis_tag_aware` : les
résultats et leurs invalidations sont communs aux replicas. Il ne contient que des données
recomputables et ne doit jamais être mutualisé avec `service_identity`.

Détail : [`docs/CQRS_messenger.md`](../../docs/CQRS_messenger.md) et
[`docs/query_cache.md`](../../docs/query_cache.md).

---

## Gestion du temps

`SystemClock` (`Adapter/Time/`) implémente `ClockInterface`.

`new DateTimeImmutable()` est **autorisé** dans Infrastructure — seule couche où l'horloge réelle est
instanciée : `SystemClock::now()`, event subscribers, commandes console. Domain et Application ne
doivent **jamais** l'instancier : ils reçoivent `$now` ou injectent `ClockInterface`.

---

## Fixtures

Un seul jeu, `dev`, sous `Symfony/DataFixtures/dev/` : 30 catégories sur 4 niveaux, 1000 produits.
`make fixtures` **purge la base**, d'où le groupe, qui n'est joué nulle part ailleurs.

- Enregistrées sous `when@dev` uniquement : elles dépendent de `fakerphp/faker`, dépendance de dev.
  Les déclarer inconditionnellement casserait la compilation du conteneur après un
  `composer install --no-dev`.
- Le bundle ODM fournit sa propre chaîne (`doctrine:mongodb:fixtures:load`, base
  `Doctrine\Bundle\MongoDBBundle\Fixture\Fixture`, tag `doctrine.fixture.odm.mongodb`) :
  `doctrine/doctrine-fixtures-bundle` est spécifique à l'ORM et **n'est pas installé**.
- **Une fixture écrit des documents, pas des agrégats** : elle court-circuite les repositories et doit
  donc poser elle-même le `nbProduct`. Gedmo Tree calcule `path` et `level` au flush depuis `parent`.
- Les titres sont tirés en `unique()` et `DataFixturesTrait::uniqueSlug()` suffixe les collisions de
  slug : sans cela la fixture échouerait une fois sur dix, au hasard du tirage.

**Il n'existe pas de fixtures `test`.** La suite pose son propre jeu — voir
[`docs/api_test_database.md`](../../docs/api_test_database.md) pour la raison et les contraintes de ce seed.

---

## Tests Infrastructure

Deux périmètres, jamais mélangés :

- **`tests/Infrastructure/Unit/`** — `PHPUnit\Framework\TestCase` uniquement. Aucun `bootKernel()`,
  aucun accès conteneur, aucune base : l'adapter est instancié à la main avec des doubles.
  Suites : `infra.symfony.command`, `infra.symfony.messenger`, `infra.api-platform.encoder`,
  `infra.api-platform.serializer`, `infra.adapter.cache`, `infra.adapter.storage`.
- **`tests/Infrastructure/Integration/`** — `KernelTestCase`, via `MongoPersistenceTestCase` : ce
  qu'on ne peut vérifier qu'avec un vrai MongoDB (mapping, index, transactions). Suite :
  `infra.persist`. Plus `infra.symfony.messenger.wiring`, qui ne touche pas MongoDB : elle construit
  chaque handler d'intégration depuis le vrai conteneur, seul endroit où se voit ce que Symfony
  injecte réellement (un sérialiseur de transport décoré par `SigningSerializer`, par exemple).

> Si un test a besoin du kernel, il n'a rien à faire dans `Unit/`. Inversement, un test qui boote le
> kernel sans jamais s'en servir doit passer en `TestCase`.

### La remise à zéro n'utilise pas `drop()`

`MongoPersistenceTestCase::resetDatabase()` fait un `deleteMany()` et pose les index **une fois par
processus**. Mesure faite : `drop()` + `ensureIndexes()` coûte **155 ms** par test, `deleteMany()` en
coûte **0,8** — c'était 90 % du temps de la suite.

Les index doivent malgré tout exister : sans eux, les deux cas de rollback de `MongoTransactionalTest`
et ceux de `DomainEventOutboxTest` ne provoqueraient plus aucun rejet et **passeraient au vert sans
rien prouver**. C'est la raison pour laquelle `drop()` ne doit pas revenir « par sécurité ».

`resetDatabase()` purge aussi `domain_event_outbox` : sans cela, les événements d'un test se
compteraient dans le suivant.

---

## Checklist Infrastructure

- [ ] Chaque Port Application a une implémentation, ou une absence assumée et documentée.
- [ ] Aucun `flush()` hors `MongoTransactional` — sauf `MongoOutboxTransport::send()`, hors transaction.
- [ ] Les Domain Events sont écrits par `persist()`, jamais par le pilote, dans le chemin nominal.
- [ ] Le mapping Domain ↔ Document passe par un mapper dédié, avec `reconstitute()`.
- [ ] La suppression sans enfant est gardée par l'agrégat ; Gedmo Tree maintient `path` et `level`.
- [ ] `nbProduct` est maintenu explicitement par les cas d'usage.
- [ ] Index déclarés dans le document, nommés explicitement, posés par `make db-index`.
- [ ] Aucun code Infra ne dépend de `src/Presentation/`.
- [ ] Aucune base relationnelle ajoutée ; RabbitMQ reste interne au service ; Redis reste dédié au cache applicatif partagé.
- [ ] `declare(strict_types=1);` dans tout nouveau fichier PHP.
