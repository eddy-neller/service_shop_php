# AGENTS.md — service_shop

> Guide pour humains **et** agents. Service du bounded context Shop.
> Jalon 1 : authentification. Jalon 2, etape A : `Catalog` sur MongoDB.
> **Jalon 2, etape B : Domain Events, outbox MongoDB, worker, cache de queries.**

---

## Perimetre : pile PHP uniquement

`back_php/` et `back_js/` sont **deux implementations paralleles et independantes du meme systeme**,
construites pour la montee en competence. Elles ne communiquent **jamais** entre elles.

Ce service appartient a la pile PHP. Son emetteur de tokens est `service_identity/`. `back_js/service_identity`
n'intervient a aucun moment — ne pas raisonner sur les deux piles a la fois.

---

## Ce que ce service est, et n'est pas

- **Est** : un consommateur de JWT. Il valide signature + `exp` et reconstruit l'identite depuis les
  claims. Il possede desormais **ses propres donnees** : le catalogue, dans **sa** base MongoDB.
- **N'est pas** : un emetteur. Il ne detient que la cle **publique**. Il est structurellement
  incapable de forger un token, et cette propriete doit etre preservee.
- **N'a pas** : le moindre acces a la base de `service_identity`, ni aucune infrastructure partagee
  avec lui. L'outbox des Domain Events est une collection de **sa** base ; son RabbitMQ est
  **interne** (transport `async`, a terme les reactions a ses Domain Events) et ne porte jamais de
  trafic entre services ; le cache de queries vit dans un Redis **dedie** a ce service, partage entre
  ses replicas et jamais mutualise avec `service_identity`.

Le service demarre et repond **seul**, sans la stack de `service_identity`. C'est une propriete verifiee par
`GET /health`, a preserver. Sa base lui appartient : `docker-compose.yaml` ne pointe vers aucune
stack externe. L'override declare bien un reseau `external`, mais `make network` le cree lui-meme —
voir « Topologie Docker ».

---

## Decision d'architecture : fenetre de revocation de 900 s

**Un compte revoque conserve l'acces aux endpoints de ce service pendant au maximum la duree de vie
d'un access token (`jwt_ttl` de `service_identity`, 900 s). C'est un choix delibere, pas un trou de
securite.**

Le token emis par `service_identity/` porte un claim `auth_version` : ce service **l'ignore volontairement**.
Le verifier imposerait un etat partage entre services (Redis commun) ou une invalidation de cache
distribuee — deux couplages juges plus couteux que la fenetre.

La revocation qui fait autorite reste dans le service emetteur : `POST /api/auth/token/refresh` +
suppression des refresh tokens (`RevokeSessionsHandler` cote `service_identity`). Un compte revoque
ne peut pas obtenir de **nouveau** token ; seul l'access token deja emis survit jusqu'a son `exp`.

Avant de proposer une revocation immediate ici, relire ce paragraphe.

---

## Regles sur les cles

- `config/jwt/public.pem` — cle **publique** de l'emetteur, copiee depuis
  `service_identity/config/jwt/public.pem` (`make jwt-public-key`). Non versionnee.
- **Ne jamais copier `private.pem` ni `JWT_PASSPHRASE` dans ce depot.** Un service qui valide ne doit
  pas pouvoir emettre.
- `config/jwt/test/` — paire dediee aux tests, **versionnee volontairement** : elle ne protege rien
  et rend la suite reproductible. Elle n'a aucun rapport avec la paire de l'emetteur.
- Corollaire : l'emetteur doit signer en **asymetrique** (RS256). Si un jour il passait a un secret
  symetrique, ce service detiendrait la cle de signature et pourrait forger des tokens admin.

---

## Persistance : MongoDB, et ce que ca change

Le catalogue est stocke dans **MongoDB**, via **Doctrine ODM** : c'est un choix de persistance
polyglotte assume.

Le domaine ne s'en apercoit pas, et c'est la propriete a preserver. Les 155 tests a ports mockes
(76 `domain.catalog` + 46 `appli.catalog` + 33 `pres.state.catalog`) en sont le garde-fou.

L'etape B a rouvert `Application/` — mais pas pour la persistance. Les sept command handlers ont
gagne un argument `DomainEventBusInterface`, ce qui a impose de retoucher la suite `appli.catalog`
(47 tests aujourd'hui). C'est un **Port applicatif de plus**, pas une fuite d'infrastructure : la
regle « les suites a ports mockes passent sans modification » vise la persistance, et elle tient
toujours pour `domain.catalog` et `pres.state.catalog`, restees intactes.
Le seul endroit ou MongoDB est visible est `src/Infrastructure/Persistence/Mongo/`, plus les alias
de `config/services.yaml`.

### Le replica set n'est pas optionnel

**MongoDB refuse les transactions multi-documents sur un serveur standalone.** Retirer le replica set
ne provoquerait aucune erreur au demarrage : `MongoTransactional` deviendrait simplement une suite
d'ecritures independantes, et l'atomicite disparaitrait en silence.
`tests/Infrastructure/Integration/Persistence/MongoTransactionalTest.php` (suite `infra.persist`)
est ce qui s'en apercevrait : deux de ses cas ecrivent un document valide **puis** un document qui
viole un index unique, et verifient que le premier n'a pas survecu au rejet du second. Sans
transaction, il survit — ils passent au rouge.

### La limite de descripteurs non plus

Meme classe de reglage, meme mode de defaillance : Docker accorde **1 024** descripteurs par defaut,
MongoDB en demande **64 000**. Sous cette limite, mongod ne ralentit pas — il leve `TooManyFilesOpen`
en creant un eventfd, **segfault**, et redemarre. La suite fonctionnelle le declenchait de facon
fiable, et les tests tombaient alors sur un `ReplicaSetNoPrimary` qui ne designe pas la cause.
D'ou le bloc `ulimits.nofile` du service `mongodb` dans `docker-compose.yaml`.

C'est pourquoi `replication.replSetName` vit dans **`docker/mongodb/mongod.conf`**, versionne et
commente, et non dans un `command:` de docker-compose : un reglage dont depend l'atomicite des
ecritures ne doit pas tenir dans un argument de ligne de commande qu'un nettoyage ferait disparaitre
sans bruit. Le fichier est copie dans l'image (`docker/mongodb/Dockerfile`), pas monte en volume.

L'`rs.initiate()`, lui, reste dans le healthcheck du service : il ne peut avoir lieu qu'une fois le
serveur en ecoute. C'est un effet de bord dans une sonde — assume, en echange d'une vraie barriere
`depends_on: service_healthy` pour `app`.

Verification :

```bash
docker compose exec mongodb mongosh --quiet --eval \
  "const c = db.adminCommand({getCmdLineOpts: 1}); print(c.parsed.config + ' / ' + c.parsed.replication.replSetName + ' / ' + rs.status().members[0].stateStr)"
# /etc/mongod.conf / rs0 / PRIMARY
```

### `save()` ne flushe pas

L'ODM ne rend transactionnelles **que les operations d'un meme flush** — pas les requetes manuelles,
pas les agregations. Le contrat des repositories est donc le suivant :

- `save()` et `delete()` se contentent de `persist()` / `remove()` ;
- le flush unique est declenche par `MongoTransactional::transactional()` ;
- deux `save()` d'un meme cas d'usage (creer un produit + incrementer le compteur de sa categorie)
  commitent donc ensemble, ou pas du tout.

Ajouter un `flush()` dans un repository casserait cette garantie sans faire echouer un seul test
existant. Ne pas le faire.

### Les lectures sont hors transaction

`findByTitle()` dans un handler est un check-then-act : il ne protege de rien face a une ecriture
concurrente. Ce sont les **index uniques** declares dans le mapping des documents qui garantissent
reellement l'unicite des titres et des slugs. Ils ne sont poses par aucune migration : `make db-index`.

### Fixtures

`make fixtures` charge le catalogue de developpement : **30 categories** sur 4 niveaux (2 / 4 / 8 / 16)
et **1000 produits**, dont les 8 visuels de reference. La commande **purge la base** —
d'ou le groupe `dev`, qui n'est joue nulle part ailleurs.

La suite API vit dans `service_shop_test` et pose son propre jeu a chaque scenario, apres un
`deleteMany()`. `BaseTest` ne connait que le cycle de vie commun ; les seeders Catalog et Customer
vivent dans leurs repertoires de tests respectifs et chaque classe declare les donnees dont elle a
besoin. Cette duplication est volontaire : Doctrine MongoDB ODM ne fournit pas de connexion
transactionnelle ambiante comme DBAL/DAMA. `MongoTransactional` ouvre et valide sa propre session
pour chaque cas d'usage, donc une transaction demarree seulement par PHPUnit ne pourrait pas
l'annuler. Le detail est documente dans [`docs/api_test_database.md`](docs/api_test_database.md).

**Ne jamais remettre un `drop()` dans la remise a zero d'un test.** Il emporte les index, qu'il faut
alors reposer : mesure faite, `drop()` + `ensureIndexes()` coute **155 ms** par test la ou un
`deleteMany()` en coute **0,8**. C'etait 90 % du temps de la suite — le seed programmatique complet,
lui, ne pese que 16 ms. Les index sont poses **une fois par processus** ; ils doivent exister, sans
quoi les tests de conflit de titre et les deux cas de rollback de `MongoTransactionalTest` passeraient
au vert sans rien prouver.

Trois proprietes du seed sont contraintes par les assertions et ne doivent pas etre reduites sans
relire les tests : **6 categories** (la pagination est testee en `page=3&itemsPerPage=2`), une
categorie d'ancrage dotee d'**un parent, d'un enfant et d'une description** (le serializer omet les
valeurs nulles, donc `parent`/`children`/`description` disparaitraient du JSON), et des produits
**porteurs d'une image** (sans quoi `imageUrl` est nul, donc absent).

Le bundle ODM fournit sa propre chaine (`doctrine:mongodb:fixtures:load`, base
`Doctrine\Bundle\MongoDBBundle\Fixture\Fixture`, tag `doctrine.fixture.odm.mongodb`) :
`doctrine/doctrine-fixtures-bundle` est specifique a l'ORM et n'est **pas** installe ici.

Deux points a retenir avant d'en ecrire d'autres :

- **Une fixture ecrit des documents, pas des agregats.** Elle court-circuite donc les repositories,
  et doit poser elle-meme le `nbProduct` denormalise. Gedmo Tree calcule `path` et `level` au
  flush a partir de la relation `parent` ; une fixture ne doit pas les ecrire elle-meme.
- Les collections portent un index unique sur `title` **et** sur `slug`. Les titres sont tires en
  `unique()`, et `DataFixturesTrait::uniqueSlug()` suffixe les collisions de slug — sinon la fixture
  echouerait une fois sur dix, au hasard du tirage.

Les fixtures sont enregistrees sous `when@dev` uniquement (`config/services.yaml`) : elles dependent
de `fakerphp/faker`, une dependance de dev, et les declarer inconditionnellement casserait la
compilation du conteneur apres un `composer install --no-dev`.

### Ce que la base ne fait plus pour nous

MongoDB n'a ni cle etrangere ni cascade. Une categorie ne peut donc etre supprimee que si elle ne
porte aucun produit et n'a aucun enfant : `Category::delete()` fait respecter cet invariant avant
que le repository ne retire son seul document. Gedmo Tree maintient le materialized path, le niveau
et la propagation vers les descendants pendant le flush transactionnel. Le parent est une relation
ODM `ReferenceOne` stockee comme identifiant ; il n'existe pas de second champ `parentId` persiste.

---

## Domain Events : un outbox qui doit rejoindre le flush

> Cycle de vie complet — evenements, transport, worker, idempotence : [`docs/domain_events.md`](docs/domain_events.md).
> Ce que ce service **recoit** de `service_identity` par le bus, et comment il le traduit :
> [`docs/integration_events.md`](docs/integration_events.md).
> Deduplication a la reception, et pourquoi un message arrive deux fois :
> [`docs/src/Infrastructure/Persistence/Mongo/Inbox/Inbox.md`](docs/src/Infrastructure/Persistence/Mongo/Inbox/Inbox.md).
> Cache de lecture et invalidation : [`docs/query_cache.md`](docs/query_cache.md).
> Chaque option de `config/packages/messenger.yaml`, option par option :
> [`docs/config/packages/messenger.md`](docs/config/packages/messenger.md) — `docs/config/` et
> `docs/src/` reflettent l'arborescence du code.
> Audits d'architecture dates, non normatifs et jamais reecrits : `docs/audits/AAAA-MM-JJ-architecture.md`,
> produits par le skill `audit-archi`.

Les douze evenements du catalogue sont enregistres par les agregats, publies par les command
handlers **dans** le callback transactionnel, et consommes par un worker Messenger.

```php
$this->transactional->transactional(function () use ($product): void {
    $this->productRepository->save($product);
    $this->eventBus->publishAll($product->releaseEvents());   // meme flush
});
```

### La regle qui ne doit jamais bouger

`MongoDomainEventBus` **`persist()` un document**. Il ne dispatche pas, il n'insere pas par le
pilote. C'est ce qui met la ligne d'outbox dans le flush unique de `MongoTransactional`, donc dans
la transaction de l'agregat.

Une ecriture emise a cote du flush n'a pas la session de la transaction : elle
s'engage seule, survit au rollback, et **rien ne le signale**. Les evenements arriveraient dans la
collection, le worker les consommerait, aucune erreur nulle part — seul un rollback publierait un
`CategoryCreatedEvent` pour une categorie qui n'existe pas.

`tests/Infrastructure/Integration/Persistence/DomainEventOutboxTest.php` est ce qui s'en apercoit :
deux de ses cas ecrivent un agregat valide puis provoquent l'echec du flush, et verifient que
l'outbox est vide. Remplacer le `persist()` par un `insertOne()` les fait passer au rouge, et rien
d'autre dans la suite ne bronche.

### Le transport est maison, et son `send()` n'est pas le chemin nominal

`mongodb-outbox://<file>` (`MongoOutboxTransport`) lit la collection par `findOneAndUpdate`
atomique, ce qui rend deux workers surs. Il implemente aussi `ListableReceiverInterface`, donc
`messenger:failed:show` et `messenger:failed:retry` fonctionnent.

Son `send()` **flushe** — ce qui serait une faute dans le chemin nominal. Il ne sert qu'aux chemins
de reprise (retry differe, copie vers la file d'echec, rejeu manuel), qui s'executent tous hors
transaction metier et exigent une ecriture durable immediatement.

### Ce que le worker fait reellement

Deux processus Supervisor consomment `domain_events`. Aujourd'hui, `LogDomainEventHandler`, type
sur `DomainEventInterface`, journalise tout.

Chaque image de produit a un nom aleatoire et appartient a un seul produit. Les handlers de commande
suppriment l'ancienne image apres le commit MongoDB. Le bucket S3 reste ainsi hors transaction,
sans worker ni comptage de references ([`docs/image_storage.md`](docs/image_storage.md)).

### L'invalidation de cache ne passe pas par le worker

Elle vit dans `CacheInvalidationMiddleware`, sur `command.bus`, et purge les tags Redis ainsi que
les tags HTTP Varnish **apres le commit et avant la reponse**. Confiee au worker, elle arriverait
quelques dizaines de millisecondes trop tard : le client qui relit juste apres son ecriture ne
verrait pas sa propre modification.

Tout fait du catalogue purge les **deux** collections, parce que les read models se citent : un
`ProductItem` porte le titre de sa categorie, un `CategoryItem` porte `nbProduct`.

---

## Topologie Docker

En production (`make up-prod`) :

```text
front ──> gateway Kong :20800 ──> varnish (alias `service-shop`) ──> nginx ──> app (php-fpm:9000)
          (back_php/gateway)      │                                          worker (Messenger)
                                  │                                              │
                                  └── reseau `en_develop_v3_php_edge` ───────────┘
                                                                             ├─ mongodb (replica set rs0)
                                                                             ├─ rabbitmq (broker interne)
                                                                             └─ redis (cache de queries)
```

En developpement (`make up`), l'entree `service-shop` et le port local 20910 visent directement
nginx afin que le profiler Symfony decrive chaque requete.

### Le worker, et lui seul, rejoint le bus

```text
worker ──> reseau `en_develop_v3_php_bus` ──> aws_local : LocalStack (SNS + SQS)
           (dev uniquement)                   — en production, AWS, joint par l'egress normal
```

C'est lui qui consomme la file `shop-user-events` ([`docs/integration_events.md`](docs/integration_events.md)).
Ni `app`, ni `nginx`, ni les bases n'ont de raison d'y acceder, et les y attacher donnerait a
LocalStack un chemin vers eux. Le rattachement vit dans l'**override** : en production il n'y a pas
de reseau Docker a rejoindre.

Deux consequences a connaitre :

- **`networks:` declare sur un service remplace son rattachement implicite.** `default` est donc
  liste explicitement a cote de `bus`, faute de quoi le worker perdrait MongoDB et RabbitMQ.
- **`messenger:stats` sans argument echoue depuis `app`**, qui ne peut pas joindre SQS. C'est le
  cloisonnement qui fonctionne : lancer la commande depuis `worker`, ou lui passer les transports
  locaux.

### « Le service demarre seul » tient toujours, mais il faut savoir pourquoi

`docker-compose.override.yaml` declare un reseau **`external`** : absent, `docker compose up`
**echoue**. Pris tel quel, cela ferait dependre le demarrage de ce service du dépot de la passerelle
— exactement ce que ce fichier interdit depuis le jalon 1.

Ce n'est pas le cas parce que **`make network` cree les reseaux lui-meme** (`docker network create …
|| true`, idempotent), et que `make up` en depend. Il y en a deux : `en_develop_v3_php_edge` pour la
passerelle, `en_develop_v3_php_bus` pour le worker. Creer un reseau ne suppose aucune autre stack
demarree : `make up` puis `curl localhost:20910/health` fonctionne toujours passerelle **et** brique
`aws_local` eteintes, y compris apres un `docker network rm`. **Ne pas deplacer cette creation dans
le depot de la passerelle ni dans celui de la brique.**

Le cloisonnement, lui, est renforce et non affaibli : en **production**, seul `varnish` rejoint
`en_develop_v3_php_edge`; en **developpement**, l'override y attache directement `nginx` pour conserver un
profiler fiable. MongoDB, RabbitMQ, Redis et le service non expose restent sur le reseau par defaut de la
stack, donc la regle « aucun acces a la base de `service_identity` » est garantie **par la
topologie**, pas par discipline. Un reseau unique a plat la retrograderait en simple convention,
sans qu'aucun test ne s'en apercoive.

L'alias `service-shop` est **obligatoire et explicite** : il est porte par `varnish` en production et
par `nginx` en developpement. Les deux noms generiques sont ambigus sur le reseau partage avec
`service_identity`. C'est l'equivalent d'un Service Kubernetes, et il survit a la disparition des
`container_name`.

Le backend Varnish vise de meme l'alias prive **`shop-nginx`**, jamais `nginx` : Varnish rejoint aussi
le reseau partage et `nginx` y resoudrait sinon l'instance de `service_identity` selon l'ordre DNS.

### Une seule image, deux roles

`app` et `worker` sont **le meme artefact**, distingue par `SUPERVISOR_ROLE` que lit le `[include]` de
`supervisor.conf` : `web` ne lance que php-fpm, `worker` ne lance que les consommateurs Messenger
(`async` sur RabbitMQ, deux `domain_events` sur l'outbox). Pas de cron : replique, le worker executerait chaque tache une fois par instance —
voir `docs/docker_compose_architecture.md`. L'ancre YAML `&app_image` garantit qu'ils designent la meme image.

Construire deux images pour un meme code les ferait deriver en silence : **un worker qui ne tourne pas
sur le binaire teste est une classe de panne entiere.** Ne pas separer les Dockerfile.

### Le workload d'un cote, le poste de dev de l'autre

`docker-compose.yaml` ne contient que ce qui doit tourner partout. Ports publies et bind mount du code
vivent dans `docker-compose.override.yaml`, que Compose charge automatiquement en local et
qu'un deploiement ne prend pas. C'est ce qui remplace les anciens « Commenter la ligne suivante en
production » — une consigne qu'il fallait penser a appliquer devient une propriete du fichier.
**Ne pas remettre de reglage de developpement dans le fichier de base.**

Le Dockerfile suit le meme decoupage : `base` → `vendor` → `prod` / `dev` / `ci`. **`nano`,
`telnet` et `ping` ne sont que dans `dev` ; PCOV et Composer, dans `dev` et `ci`** — PCOV, eteint,
pour mesurer la couverture en CI avec le meme pilote qu'en dev ([`docs/coverage.md`](docs/coverage.md)) ; l'etape `vendor`
lance `composer install --no-dev` dans l'image, ce qui rend l'artefact reproductible et independant
du poste qui l'a construit. Mesure : 1,80 Go avant, **769 Mo** en `prod`, contexte de build
**1,1 Go → 5,9 Mo**.

L'etape `ci` est l'image des jobs de `.gitlab-ci.yml`. Elle part de `base`, et non d'un Dockerfile a
part, pour que les tests tournent sur les extensions PHP de l'image deployee. Apres toute
modification de `base` : `make ci-image-push`.

**L'image `:ci` du registre vieillit seule, et c'est `composer install` qui le dit.** `base` part du
tag flottant `php:8.4-fpm`, mais l'image du registre n'est reconstruite qu'a la main. Or
`roave/security-advisories` est verrouille en `dev-latest` : des qu'une version de PHP sort pour une
faille, le job echoue sur « roave/security-advisories dev-latest conflicts with php … <8.4.27 »,
alors que tout passe en local, ou la base a ete retiree entre-temps. **Le lock n'y est pour rien, ne
pas y toucher** : `make ci-image` (qui tire la base avec `--pull`), verifier la version de PHP dans
l'image, puis `make ci-image-push`. Vecu le 22/10/2026 sur `service_identity` : image en 8.4.25,
8.4.27 exigee. L'image `prod` est dans le meme cas : la reconstruire avec `--pull`.

Deux exclusions du `.dockerignore` sont volontairement **absentes**, et doivent le rester :
`public/bundles/` (les assets de l'UI d'API Platform — exclus, `/api/docs` rend des 404 en prod) et
`config/jwt/public.pem` (sans lui le service ne peut valider aucun token). Seul `config/jwt/test/`
est exclu.

### Ni `container_name`, ni `fastcgi_pass` en dur sur `app` et `nginx`

Docker refuse de repliquer un service portant un `container_name`. Il n'en reste que sur les
singletons (`mongodb`, `redis`, `varnish`).

Le `fastcgi_pass` de nginx passe par une variable et le resolveur `127.0.0.11`. **Ecrit en dur, le nom
est resolu une seule fois au demarrage** de nginx, qui parle ensuite a une IP figee : toutes les
repliques sauf une restent a zero requete, **sans la moindre erreur**. Mesure avant correction :
`151627 / 0 / 0` octets de logs sur trois instances. Verification :

```bash
docker compose up -d --scale app=3
for c in $(docker compose ps -q app); do
  printf "%-40s %s\n" "$(docker inspect --format '{{.Name}}' $c)" \
    "$(docker logs $c 2>&1 | grep -c 'GET /index.php')"
done
# 12 / 9 / 9 pour 30 requetes — la somme doit retomber sur le nombre envoye
```

Compter des **lignes** d'access log, pas des octets : le volume depend de l'etat du cache Redis, le
nombre de requetes non. `resolver local=on` n'est pas supporte par cette build de nginx — il est
interprete comme un nom d'hote et `nginx -t` echoue.

> Routage, cloisonnement et regles de la passerelle : `back_php/gateway/AGENTS.md`.
> Vue d'ensemble de la pile PHP : `back_php/ARCHITECTURE.md`.
> Detail du workload Compose : [`docs/docker_compose_architecture.md`](docs/docker_compose_architecture.md).

---

## Pieges rencontres (ne pas les re-decouvrir)

- **`read: false` sur les operations sans `provider:`.** `stateOptions(entityClass:)` ne servait pas
  qu'a l'OpenAPI : il alimentait le ReadProvider par defaut d'API Platform pour les operations
  `Patch` et `Delete`, qui n'ont pas de provider explicite. En le retirant avec l'ORM, ces
  operations repondaient **404** avant meme d'atteindre leur processor. Le correctif est `read: false`.
- **Les attributs `Groups` d'une ressource ne servent a rien sans `normalizationContext`.**
  `CategoryResource` et `ProductResource` declaraient soigneusement `shop_*:read` et
  `shop_*:item:read`, mais aucune operation n'activait de groupe : le serializer exposait donc
  **tout**, et les collections laissaient fuiter `description`, `subtitle` et `updatedAt` — champs
  que le contrat de lecture documente reserve a la vue d'item. Aucune erreur, juste des payloads
  trop bavards. Les contextes sont desormais declares operation par operation.
- **Les tokens de test sont forges localement**, avec la paire `config/jwt/test/` declaree sous
  `when@test` dans `lexik_jwt_authentication.yaml`. Sortir ce bloc de `when@test` donnerait a dev et
  prod la capacite d'emettre des tokens admin, et retirerait au service la propriete qui justifie
  toute son architecture de validation.
- **API Platform active son integration ODM des qu'il voit le bundle Doctrine MongoDB**, et exige
  alors `api-platform/doctrine-odm`. On la coupe (`doctrine_mongodb_odm: false`) : toutes les
  ressources passent par des State Providers ecrits a la main.
- **L'outbox ne peut pas etre un transport Messenger ordinaire.** C'est le piege central de
  l'etape B. Sur Doctrine ORM, `doctrine://` emet son INSERT sur la connexion courante et rejoint
  donc la transaction ouverte sans que personne ait rien a faire. Une transaction MongoDB, elle,
  appartient a la session portee par le flush de l'ODM : une ecriture emise par le pilote a cote de
  ce flush s'engage seule et **survit au rollback de l'agregat**. `MongoDomainEventBus` fait donc
  `persist()`, jamais `insertOne()`, et le `send()` du transport ne sert qu'aux chemins de reprise.
  `DomainEventOutboxTest` est ce qui s'en apercevrait — remplacer le `persist()` par une ecriture
  directe fait passer au rouge ses deux cas de rollback, et rien d'autre.
- **Un message d'integration ne doit jamais implementer `DomainEventInterface`.** Ce ne sont pas des
  evenements de ce domaine, et la consequence serait silencieuse mais totale :
  `LogDomainEventHandler` declare `sign: true`, donc Messenger exige une signature HMAC de
  `kernel.secret` pour tout message de ce type. `service_identity` n'a pas notre `APP_SECRET` —
  chaque message serait refuse a la lecture, **donc supprime de la file**. Meme raison pour ne pas
  mettre `sign: true` sur les handlers d'integration.
- **Le serialiseur d'un transport n'est pas sa classe concrete.** `LogDomainEventHandler` declare
  `sign: true`, et Symfony decore alors le serialiseur de **chaque** transport par `SigningSerializer`.
  Un service qui injecte `UserIntegrationEventSerializer` par sa classe recoit donc un
  `SigningSerializer` : `TypeError` a la construction, **a l'execution seulement**, que Messenger
  prend pour un echec ordinaire et rejoue. Typer `SerializerInterface`, avec
  `#[Autowire(service: UserIntegrationEventSerializer::class)]`. Les tests unitaires ne peuvent pas le
  voir — ils instancient la classe a la main : c'est `infra.symfony.messenger.wiring` qui le garde.
  Vecu le 2026-10-23, attrape par la verification de bout en bout.
- **Un rejeu rate depuis une file d'echec etait perdu, ou mal range.** Messenger envoie un message
  rejoue qui echoue encore dans la file d'echec **de la file lue** : la globale `failed_domain_events`
  pour `failed_user_events` et `failed_async`, et rien du tout pour `failed_domain_events`, sa propre
  file d'echec — il y renonce, et le worker retire le message. Verifie : rejoue depuis
  `failed_domain_events`, un message toujours en echec a disparu. `KeepFailedReplayInFailureTransportListener`
  le renvoie dans la file d'ou il a ete lu. Ne pas « corriger » en declarant une file comme sa propre
  `failure_transport` : c'est exactement le cas ou Messenger renonce.
- **Un corps qui viole le contrat ne doit jamais faire lever le serialiseur.** Leve au decodage,
  l'exception est attrapee par `AmazonSqsReceiver`, qui **supprime le message** puis la relance — et
  le worker meurt. Ni file d'echec, ni DLQ : le message etait perdu. Le serialiseur rend donc un
  `UndecodableIntegrationEvent`, que son handler rejette sans retry vers `failed_user_events`, corps
  complet compris. Remettre un `throw` sur le contrat ferait rougir `UserIntegrationEventSerializerTest`.
- **`Worker::run()` ne protege pas `$receiver->get()`, et le recepteur SQS est un generateur.** Une
  file injoignable tuait donc `messenger:consume user_events` a chaque essai, jusqu'au `FATAL` de
  Supervisor apres une vingtaine de minutes de panne. `BusOutageTolerantTransport` le fait attendre
  a la place. Un `try` autour du seul appel a `get()` n'attraperait rien — la reception a lieu a
  l'iteration, d'ou le `iterator_to_array()`. Le retirer ne fait rougir aucun test d'API : seulement
  `BusOutageTolerantTransportTest`.
- **Une rafale sur la file SQS finissait en DLQ sans erreur.** Le transport recevait les messages
  par lots de 9 et le worker le réinitialise après chaque message : le `reset()` rendait visibles
  ceux du lot pas encore traités, qui se faisaient recevoir de nouveau jusqu'au `maxReceiveCount` (5)
  puis partaient en DLQ, sans log ni file d'échec. D'où `options.buffer_size: 1` sur `user_events`,
  gardé par `UserEventsTransportBufferTest`. Relevé par le check d'autonomie le 2026-12-17.
- **Une panne de MongoDB arretait l'outbox pour de bon.** Meme piege que pour le bus, sur la
  base : la reservation d'un message levait « No suitable servers found » a chaque essai, la
  commande mourait avant `startsecs`, et Supervisor la passait `FATAL` apres environ quatre minutes
  de panne. La base revenue, plus rien ne consommait l'outbox jusqu'a un `supervisorctl start` a la
  main. `DatabaseOutageTolerantTransport` fait attendre le consommateur a la place. Releve par le
  check d'autonomie du 2026-10-24, corrige le 2026-12-11. Le consommateur `async` avait le meme
  defaut face a RabbitMQ : `BrokerOutageTolerantTransport`, corrige le meme jour. Son recepteur est
  un generateur, comme celui de SQS.
- **Une connexion SQS coupee sans reponse ne levait jamais.** Worker detache du reseau du bus : sa
  connexion restait `ESTABLISHED`, aucun avertissement en dix minutes, et pas de reprise au retour
  du bus — seul `--time-limit=3600` l'aurait relance. Trois causes, toutes silencieuses : aucune
  borne de duree (le `resolve(0.1)` du transport neutralise `default_socket_timeout`), une reception
  ratee que la `Connection` garde et dont AsyncAws relance l'erreur a chaque lecture sans nouvelle
  requete, et une reception **en attente** prise pour un retour du bus. D'ou
  `BoundedSqsTransportFactory` (30 s par requete), le `reset()` et la preuve par `getMessageCount()`
  dans `BusOutageTolerantTransport`. Vecu le 2026-10-24 ; la recette est dans
  [`docs/integration_events.md`](docs/integration_events.md).
- **Le cache des queries et son invalidation sont indissociables.** `QueryCacheMiddleware` seul
  servirait des lectures perimees des la premiere ecriture. Les deux ont ete branches ensemble, et
  ne doivent jamais etre desactives separement.
- **`sync://` ne sert a rien pour les tests de cet outbox.** `sync://` agit au `send()`, et le
  chemin nominal n'en emet pas. Les evenements iraient
  quand meme dans la collection.
- **Les evenements portent un `BusNameStamp('event.bus')`.** Le chemin nominal n'etant pas un
  dispatch, personne ne le pose pour nous. Sans lui, le `RoutableMessageBus` du worker retombe sur
  le bus par defaut — `command.bus`, qui n'a aucun handler d'evenement.
- **Le conteneur compile de l'environnement `test` n'est pas invalide par un changement de source.**
  `test` tourne en `debug=false` : Symfony ne surveille pas les fichiers, et un constructeur qui gagne
  un argument produit un `ArgumentCountError` ou un `TypeError` a l'execution — jamais une erreur de
  compilation. Le symptome est trompeur : des dizaines de tests d'API tombent en **500** avec des
  messages qui accusent le code applicatif, alors que seul le cache est perime. Reflexe apres toute
  modification de signature ou de `services.yaml` : `bin/console cache:clear --env=test`. C'est aussi
  ce qui peut faire passer une suite au vert sur un conteneur qui ne correspond plus au code.
- **`getPreferredLanguage()` rend `null` sans en-tete `Accept-Language` si `kernel.enabled_locales`
  est vide.** Gedmo refuse alors la locale vide et `LocaleListener` faisait repondre
  **500 a `GET /health`** — c'est-a-dire a tout appel `curl` et a toute sonde de supervision.
  `translation.yaml` declare aujourd'hui `en` et `fr` ; le repli sur `app.default_locale` protege
  d'un retour a la liste vide.

- **`symfony/runtime` est obligatoire.** Sans lui, `FrameworkBundle::boot()` prend la branche
  `ErrorHandler::register(null, false)` et enregistre un gestionnaire d'exceptions global a chaque
  boot, sans jamais le restaurer — PHPUnit 11 marque alors tous les tests comme *risky*. Ne pas
  « corriger » cela avec `failOnRisky="false"`.
- **Flex est bien installe, mais le squelette n'a pas ete genere par lui.** La nuance compte, parce
  que la version courte (« pas de Flex ici ») est fausse et se verifie en trois secondes :
  `symfony/flex` est dans `require`, autorise dans `allow-plugins`, et `symfony.lock` porte
  **26 recettes appliquees** — dont les marqueurs `###> phpunit/phpunit ###` du `.gitignore`.
  Ce qui est vrai, c'est que `config/` a ete ecrit a la main et non depose par `symfony/skeleton`.
  `allow-contrib: false` ne limite pas pour autant les recettes au depot officiel : quatre viennent
  de `recipes-contrib` (`phpstan`, `php_codesniffer`, `stof/doctrine-extensions-bundle`,
  `stripe/stripe-php`), acceptees une a une. Le reglage reste a `false` pour que la suivante soit
  aussi une decision. Pour en installer une :
  `SYMFONY_ALLOW_CONTRIB=1 composer recipes:install <paquet>`, **jamais avec `--force`**. Celui-ci
  ecrase les fichiers suivis — la recette stof remplacerait `stof_doctrine_extensions.yaml` par un
  simple `default_locale`, sans les listeners MongoDB dont depend Gedmo — et renomme `.env` en
  `.env.local` des que `.env.dist` existe. Un paquet dont la recette contrib a ete refusee reste dans
  `symfony.lock` sous une entree nue (`version` seule) : la retirer avant l'installation suffit a se
  passer de `--force`. Enfin, Flex ne reconnait un bloc `.env` qu'a son marqueur
  `###> vendor/paquet ###` : sous un autre nom, il ajoute ses valeurs par defaut a la suite, et la
  derniere definition l'emporte sur la vraie cle locale.
  Consequence pratique inchangee : **rien ne declare `KERNEL_CLASS`**, il est donc pose a la main
  dans `phpunit.dist.xml`. Ne pas le retirer en croyant qu'une recette le fournira.
- **`secret_key` n'est pas requis** par `lexik/jwt-authentication-bundle` en validation seule :
  `public_key` suffit. Verifie en conditions reelles.
- **Le prefixe de route de l'emetteur est `/api/auth/…`**, pas `/…` : l'endpoint de login est
  `POST /api/auth/login` et il renvoie le champ **`accessToken`** (pas `token`).
- **Un `git commit` peut echouer sur des tests d'API verts en direct.** grumphp lance ses onze
  taches **en parallele** : `phpstan`, `rector` et `phpcsfixer` ecrivent dans `var/` pendant que
  phpunit amorce son noyau. Observe au jalon 3 — 22 erreurs et 15 echecs sur `api.catalog.*`, tous
  du meme type (`getInstance()` rendant `null` dans un `setUp`, donc un seed qui n'a rien produit),
  avec vert / rouge / vert sur trois executions successives. Ce n'est pas un probleme de donnees ni
  de code applicatif. Reflexe : relancer `vendor/bin/phpunit` seul pour trancher avant de chercher
  quoi que ce soit dans `src/`.

---

## Commandes

Tout s'execute dans le conteneur `app` — ne jamais lancer `composer` ou `bin/console` sur l'hote.
Une seule exception : `make consume-user-events` passe par `worker`, seul conteneur a rejoindre le
reseau du bus, donc seul a resoudre `aws-local`.

Pour synchroniser le depot apres un commit, executer `git ps && git f` : `ps` pousse la branche
courante vers GitLab, seul depot distant, et `f` recupere les references distantes en supprimant
celles qui sont obsoletes. GitHub est alimente par le miroir GitLab : ne jamais y pousser directement.

**Ce qui va dans `.env`, et ce qui n'y va pas** : l'environnement porte ce qui change d'un
déploiement à l'autre (hôtes, ports, DSN, URL, identifiants, secrets) ; une règle du produit (borne,
durée de vie, nombre d'essais) a une valeur fixe dans `config/services/parameters.yaml`. `.env.dist`
déclare toutes les variables lues, et rien d'autre ; le `.env` local en a exactement les clés.
Vérifié par la suite `tooling.env` (`tests/Environment/EnvironmentVariablesTest.php`), donc à chaque
commit.

```bash
cp makefile.conf.dist makefile.conf   # prerequis, une fois
cp .env.dist .env                     # puis renseigner APP_SECRET

make install          # build + up + vendors + cles de test + index Mongo
make up / make down
make up-prod          # topologie de production : Varnish porte `service-shop`
make network          # cree `en_develop_v3_php_edge` s'il est absent (idempotent, appele par `up`)
make unit             # toute la suite
make unit-suite s=... # une suite (cf. phpunit.dist.xml)
make unit-coverage    # coverage HTML dans coverage/
make coverage-check   # suite + garde-fou de couverture (aussi lance par GrumPHP et la CI)
make coverage-baseline # reecrit coverage-baseline.json (la dette ne peut que baisser)
make unit-filter f=...# une classe ou une methode
make bash-app
make bash-db          # shell mongosh
make db-index         # (re)pose les index declares dans le mapping ODM
make consume          # depile l'outbox a la main (Supervisor le fait deja en conteneur)
make consume-async    # depile le transport async (RabbitMQ interne)
make consume-user-events # idem pour les evenements d'integration recus par SQS — s'execute dans `worker`
make fixtures         # catalogue de dev : 30 categories, 1000 produits (PURGE la base)
make jwt-public-key   # recopie la cle publique de l'emetteur
make jwt-test-keys    # regenere la paire de test
```

### Suites de tests

**`phpunit.dist.xml` est la reference et doit decrire l'integralite de `tests/`.** Un `phpunit.xml`
local est gitignore et peut le surcharger, mais une suite qui n'existerait que la-bas ne serait
jouee nulle part en CI — et l'oubli passerait pour un run vert.

Regles :

- **Un test hors de toute suite n'est jamais joue**, meme par `make unit` : PHPUnit ne decouvre que
  les repertoires et fichiers declares dans `<testsuites>`. Aucune erreur, aucun avertissement.
- **Toute nouvelle suite est declaree dans `phpunit.dist.xml` et dans ce tableau, dans le meme
  commit.** Meme ordre dans les deux, pour qu'un ecart saute aux yeux.
- **Un renommage de suite se reporte partout ou elle est citee** : ce tableau, les `AGENTS.md` de
  couche, les commandes `make unit-suite s=…` documentees. Un nom obsolete fait echouer la commande
  sans rien dire du test qu'elle etait censee lancer.
- **« Touche Mongo » = oui** : la suite ecrit dans `service_shop_test`, exige `make up` et le replica
  set, et n'est pas executable hors de la stack. Une suite a « non » ne doit jamais en dependre —
  `api.health`, qui boote le noyau sans heriter de `BaseTest`, en est l'exemple.
- **Un fichier `*Test.php` abstrait** (`BaseTest`) n'appartient a aucune suite, et c'est normal.

| Suite | Repertoire | Touche Mongo |
|---|---|---|
| `appli.catalog` | `tests/Application/Unit/Catalog/UseCase` | non |
| `appli.customer` | `tests/Application/Unit/Customer/UseCase` | non |
| `appli.ordering` | `tests/Application/Unit/Ordering` | non |
| `appli.shared` | `tests/Application/Unit/Shared` | non |
| `domain.catalog` | `tests/Domain/Catalog/Unit` | non |
| `domain.customer` | `tests/Domain/Customer/Unit` | non |
| `domain.ordering` | `tests/Domain/Ordering/Unit` | non |
| `domain.shared` | `tests/Domain/SharedKernel/Unit` | non |
| `infra.adapter.cache` | `tests/Infrastructure/Unit/Adapter/Cache` | non |
| `infra.adapter.storage` | `tests/Infrastructure/Unit/Adapter/Storage` | non |
| `infra.adapter.storage.wiring` | `tests/Infrastructure/Integration/Adapter/Storage` | non |
| `infra.api-platform.encoder` | `tests/Infrastructure/Unit/ApiPlatform/Encoder` | non |
| `infra.api-platform.serializer` | `tests/Infrastructure/Unit/ApiPlatform/Serializer` | non |
| `infra.api-platform.state` | `tests/Infrastructure/Unit/ApiPlatform/State` | non |
| `infra.persist` | `tests/Infrastructure/Integration/Persistence` | **oui** |
| `infra.symfony.command` | `tests/Infrastructure/Unit/Symfony/Command` | non |
| `infra.symfony.event_listener` | `tests/Infrastructure/Unit/Symfony/EventListener` | non |
| `infra.symfony.messenger` | `tests/Infrastructure/Unit/Symfony/Messenger` | non |
| `infra.symfony.messenger.wiring` | `tests/Infrastructure/Integration/Symfony/Messenger` | non |
| `infra.symfony.security` | `tests/Infrastructure/Unit/Symfony/Security` | non |
| `pres.state.catalog` | `tests/Presentation/Unit/State/Catalog` | non |
| `pres.state.customer` | `tests/Presentation/Unit/State/Customer` | non |
| `pres.state.ordering` | `tests/Presentation/Unit/State/Ordering` | non |
| `pres.state.shared` | `tests/Presentation/Unit/State/Shared` | non |
| `pres.translation` | `tests/Presentation/Unit/Translation` | non |
| `api.catalog.category` | `tests/Presentation/Api/Catalog/CategoryTest.php` | **oui** |
| `api.catalog.product` | `tests/Presentation/Api/Catalog/ProductTest.php` | **oui** |
| `api.customer.customer` | `tests/Presentation/Api/Customer/CustomerTest.php` | **oui** |
| `api.customer.address` | `tests/Presentation/Api/Customer/AddressTest.php` | **oui** |
| `api.order.cart` | `tests/Presentation/Api/Ordering/CartTest.php` | **oui** |
| `api.health` | `tests/Presentation/Api/Shared/HealthTest.php` | non |
| `api.jwt` | `tests/Presentation/Api/Shared/JwtAuthenticationTest.php` | non |
| `tooling.coverage` | `tests/Coverage` | non |
| `tooling.env` | `tests/Environment` | non |

`infra.symfony.messenger` cite `DocumentManager` sans toucher Mongo : `MongoDomainEventBusTest` le
mocke. C'est l'usage reel qui classe une suite, pas les imports.

Verification — aucun fichier de test hors suite, stack demarree :

```bash
docker compose exec -T app vendor/bin/phpunit --list-test-files \
  | grep -oE 'tests/.*Test\.php' | sort -u > /tmp/phpunit_listed.txt
find tests -name '*Test.php' | sort | comm -13 /tmp/phpunit_listed.txt -
# seul tests/Presentation/Api/BaseTest.php (abstraite) doit sortir
```

### Les quatre garde-fous ne testent aucun comportement

`domain.shared`, `appli.shared` et `pres.state.shared` portent `DomainTestCoverageTest`,
`HandlerConventionTest` et `StateTestCoverageTest` : ils balayent `src/` et cassent le build des
qu'un `Model`, un Value Object, un State ou un cas d'usage est livre **sans test**, ou qu'un handler
s'ecarte de la convention de nommage sur laquelle repose le routage Messenger.

`DomainConventionTest` (`domain.shared`) les a rejoints : il verifie la **forme** des classes du
Domain — VO finaux, immuables, a constructeur prive et `equals()`, agregats sans setter public,
`updatedAt` par `touch()`, evenements porteurs d'un `eventId`, exceptions dans la hierarchie, horloge
hors Domain et Application. Son premier run a trouve `CustomerStatus` sans `equals()` et deux
setters publics, `Customer::setDefaultAddress()` et `CartLine::setQuantity()`, renommes en
`changeDefaultAddress()` et `changeQuantity()`. Detail : `src/Domain/AGENTS.md`, « Forme garantie ».

Ils ont ete poses au jalon 3, avant l'arrivee de `Customer` et `Ordering`, et leur premier run a
trouve ce que personne n'avait vu : `Money`, `Slug` et `Uuid` du `SharedKernel` etaient arrives au
jalon 2 **sans leurs tests**. C'est exactement ce qu'ils servent a empecher.

Ils n'ont **aucune liste d'exclusion**. Une trappe pre-percee finit toujours par servir ; en
rajouter une doit rester un geste visible en diff, pas remplir un trou deja pret.

### La regle de dependance est verifiee, pas seulement ecrite

`tests/Architecture/DependencyRule.php` (PHPat, extension de PHPStan) traduit les regles de
dependance des quatre `AGENTS.md` de couche : `make stan` les applique, donc GrumPHP a chaque commit
et la CI. Une violation sort comme une erreur PHPStan `phpat.<regle>`. Changer une regle, c'est
changer **les deux** : le `AGENTS.md` de la couche et la methode correspondante. Ne jamais faire
taire une violation par un `ignoreErrors` sans l'ecrire comme ecart connu dans le `AGENTS.md` de la
couche. Les regles vivent dans `phpstan.dist.neon` : un `phpstan.neon` local doit l'inclure
(`includes: [phpstan.dist.neon]`), sans quoi `make stan` et GrumPHP ne les verraient pas.
Diagnostic, angles morts (classes `MongoDB\…` comprises) et remedes : skill `regle-dependance`
(`back_php/.claude/skills/`).

Premier passage : quatre `SORT_FIELDS` lus par la Presentation sur des Ports de repository, remontes
sur leurs Queries (`DisplayListProductQuery::SORT_FIELDS`…).

Attention : **la tache `phpstan` de grumphp n'analyse que les fichiers suivis par git.** Un fichier
neuf non encore `git add` passe au vert sans avoir ete regarde. Lancer
`vendor/bin/phpstan analyse -c phpstan.dist.neon` a la main avant de conclure.

Si `domain.catalog` ou `pres.state.catalog` doit etre retouchee pour passer au vert, c'est que la persistance a fuite hors
d'`Infrastructure/`. `appli.catalog` a ete retouchee une fois, a l'etape B, pour un Port de plus
(`DomainEventBusInterface`) — pas pour une fuite ; voir la section « Persistance ».

Les trois dernieres ecrivent dans `service_shop_test` : ce sont elles qui attrapent les regressions
de mapping, d'index et de transaction, et elles exigent la stack `make up` avec son replica set.
`infra.persist` porte les deux gardes qui ne se voient nulle part ailleurs — atomicite du flush
(`MongoTransactionalTest`) et atomicite de l'outbox (`DomainEventOutboxTest`).

---

## Verification bout en bout

```bash
# 1. Le service vit seul
curl localhost:20910/health                     # 200
curl -s -o /dev/null -w '%{http_code}\n' localhost:20910/api/shop/customers   # 401

# 2. Avec un token reel de l'emetteur : la cle publique du shop correspond a la sienne
TOKEN=$(curl -s -X POST localhost:20900/api/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"venom@en-develop.fr","password":"userVenom1@"}' \
  | python3 -c "import sys,json; print(json.load(sys.stdin)['accessToken'])")

curl -s -o /dev/null -w '%{http_code}\n' -H "Authorization: Bearer $TOKEN" \
  localhost:20910/api/shop/customers            # 200 (compte admin)
# Les tokens refuses (expire, payload reecrit, `alg: none`, claims mal formes) : suite `api.jwt`.

# 3. Le catalogue, avec le meme token
CAT=$(curl -s -X POST localhost:20910/api/shop/categories -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" -d '{"title":"Guitares"}')
CATID=$(echo "$CAT" | python3 -c "import sys,json; print(json.load(sys.stdin)['id'])")

curl -X POST localhost:20910/api/shop/products -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"title\":\"Stratocaster\",\"subtitle\":\"Corps aulne\",\"description\":\"Six cordes\",\"price\":1299.90,\"category\":\"/api/shop/categories/$CATID\"}"   # 201

curl localhost:20910/api/shop/categories/$CATID   # nbProduct = 1 : les deux agregats ont commite ensemble
curl -X DELETE localhost:20910/api/shop/categories/$CATID -H "Authorization: Bearer $TOKEN"  # 204, produit supprime avec

# 4. Les Domain Events ont suivi le meme commit, et le worker les a depiles
docker compose exec app bin/console messenger:stats          # domain_events = 0, failed = 0
docker compose exec app sh -c 'grep "Domain event handled" var/log/dev.log | tail -5'
# shop.catalog.category.created / product.created / category.deleted / product.deleted

# 5. Le cache de queries est servi puis invalide par l'ecriture
reads() { docker compose exec -T app sh -c 'grep -c "MongoDB command: {\"find\":\"category\"" var/log/dev.log'; }
A=$(reads); curl -s -o /dev/null 'localhost:20910/api/shop/categories?page=1&itemsPerPage=3'
B=$(reads); curl -s -o /dev/null 'localhost:20910/api/shop/categories?page=1&itemsPerPage=3'
C=$(reads); echo "miss=$((B-A)) hit=$((C-B))"   # miss > 0, hit = 0
```

---

## Prochains jalons

> Correctifs et decisions en attente, par priorite : [`docs/backlog.md`](docs/backlog.md).

- **Jalon 3, etape A — fait.** `Customer` et `Cart` sont ici, adresses embarquees, verrou optimiste,
  Domain Events.
- **Jalon 3, etape B — moitie consommateur faite.** Le protocole est tranche : **chorégraphie par
  evenements**, topic SNS chez l'emetteur, file SQS par consommateur. Ce service consomme,
  deduplique et provisionne ([`docs/integration_events.md`](docs/integration_events.md)) ; ses deux
  cas d'usage sont commutatifs, donc l'ordre des messages lui est indifferent.
  **Il manque l'emetteur** : `service_identity` reagit toujours a ses evenements `User` derriere
  `ShopCustomerClientInterface`, dont l'unique adaptateur journalise. Rien n'arrive donc dans la
  file en dehors d'une publication a la main, et un compte cree n'a de client ici que si un admin
  appelle `POST /api/shop/customers`.
  Restent aussi, de cote : `ROLE_SERVICE` hors `role_hierarchy` — dont le bus a peut-etre supprime
  le besoin, plus aucun appel HTTP ne venant de l'autre service — la securite de `ShopCustomer` au
  niveau operation, et un endpoint de desactivation clee sur `userAccountId`.

---

## Checklist

- [ ] Aucune cle privee dans le depot (`ls config/jwt/private.pem` doit echouer).
- [ ] Aucun acces a la base de `service_identity`, aucune infrastructure partagee avec lui ; RabbitMQ
      reste interne a ce service et Redis dedie au cache applicatif partage entre ses replicas.
- [ ] `GET /health` repond sans que la stack de `service_identity` tourne.
- [ ] `make unit` vert, sans test *risky*.
- [ ] `make stan` vert : il porte la regle de dependance (`tests/Architecture/DependencyRule.php`).
- [ ] Aucun import Doctrine hors `src/Infrastructure/Persistence/`, hors les **deux exceptions
      assumees** — les fixtures et `NbProductCommand`, outil de reparation ponctuel. Critere et
      justification dans `src/Infrastructure/AGENTS.md`, « Ou vit l'acces Mongo ». Verifier avec
      `grep -rn '^use Doctrine' src/ | grep -v Persistence` : `grep -rn Doctrine src/` compte aussi
      les commentaires, et a masque la seule vraie violation.
- [ ] Aucun `flush()` dans un repository — seul `MongoTransactional` flushe. Le transport de
      l'outbox est la seule exception, et seulement dans son `send()`, hors transaction metier.
- [ ] Les Domain Events sont publies **dans** le callback transactionnel, apres le `save()`.
- [ ] `MongoDomainEventBus` `persist()` — jamais d'ecriture par le pilote dans le chemin nominal.
- [ ] Le cache des queries et son invalidation sont actifs tous les deux, ou aucun des deux.
- [ ] Les suites a ports mockes passent **sans modification** (cf. tableau des suites).
- [ ] Toute suite declaree dans un `phpunit.xml` local existe aussi dans `phpunit.dist.xml`.
- [ ] Aucun reglage de developpement (port publie, bind mount) dans `docker-compose.yaml`.
- [ ] Ni PCOV ni Composer dans l'etape `prod` du Dockerfile.
- [ ] `make coverage-check` vert : aucune ligne nouvelle sans test, et `coverage-baseline.json`
      n'a pas monte sans raison ecrite dans la MR. Regles : [`docs/coverage.md`](docs/coverage.md).
- [ ] `public/bundles/` et `config/jwt/public.pem` ne sont **pas** exclus par `.dockerignore`.
- [ ] Aucun `container_name` sur `app`, `worker` ou `nginx` — ils doivent rester replicables.
- [ ] `app` et `worker` partagent la meme image (ancre `&app_image`), jamais deux Dockerfile.
- [ ] En dev, `nginx` joint `en_develop_v3_php_edge` sous l'alias `service-shop`; en prod, c'est `varnish`.
- [ ] Seul `worker` rejoint `en_develop_v3_php_bus`, et il liste `default` a cote.
- [ ] Les images de produit vont dans le bucket S3, jamais sur le disque ; en dev, l'emulateur `s3`
      reste sur le reseau par defaut de la stack, et nginx n'en relaie que les GET.
- [ ] Aucune suite ne depend d'un S3 : `InMemoryProductImageStorage` en test, aliase sous
      `when@test`.
- [ ] Aucun message d'integration n'implemente `DomainEventInterface`, aucun de leurs handlers ne
      declare `sign: true`.
- [ ] Aucune suite ne depend de la brique `aws_local` : `USER_EVENTS_TRANSPORT_DSN=in-memory://` en
      test.
- [ ] Un corps qui viole le contrat finit dans `failed_user_events`, jamais en exception de decodage.
- [ ] Un `messenger:failed:retry` qui echoue de nouveau laisse le message dans sa file d'echec
      (`KeepFailedReplayInFailureTransportListener`).
- [ ] Le transport `user_events` reste decore par `BusOutageTolerantTransport`
      (`bin/console debug:container messenger.transport.user_events` doit le montrer).
- [ ] Le transport `domain_events` reste decore par `DatabaseOutageTolerantTransport`, et `async`
      par `BrokerOutageTolerantTransport` (`infra.symfony.messenger.wiring`).
- [ ] `user_events` garde `options.buffer_size: 1` : un lot plus grand renvoie une rafale en DLQ
      (`UserEventsTransportBufferTest`).
- [ ] Les requetes SQS restent bornees : `messenger.transport.sqs.factory` est
      `BoundedSqsTransportFactory` (`infra.symfony.messenger.wiring`), et `wait_time` reste sous
      sa borne de 30 s.
- [ ] `make up` fonctionne sans que la passerelle ait jamais tourne.
- [ ] `declare(strict_types=1);` dans tout nouveau fichier PHP.
