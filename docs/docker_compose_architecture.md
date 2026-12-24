# Architecture Docker Compose

`docker-compose.yaml` décrit le workload portable de `service_shop`. Il ne contient que les
processus nécessaires en développement comme en production. Le poste local est complété par
`docker-compose.override.yaml`, chargé automatiquement par Docker Compose.

## Topologie

```text
production : gateway Kong → service-shop (edge) → varnish → shop-nginx → app (PHP-FPM)

developpement : gateway Kong / localhost:20910 → service-shop (edge) → nginx → app (PHP-FPM)
                              |
                              +── mongodb (replica set rs0)
                              +── redis
                              +── s3 (emulateur, dev seulement)

worker ───────────────────────┘
```

En production, Varnish est raccordé au réseau externe `en_develop_v3_php_edge` sous l'alias public
`service-shop`, consommé par Kong. En développement, l'override y raccorde directement nginx avec
ce même alias, afin que le profiler Symfony reflète chaque requête. MongoDB, Redis et le service qui
n'est pas exposé restent sur le réseau Compose `default` : la passerelle et les autres bounded
contexts ne peuvent pas joindre les données.

Varnish rejoint à la fois `edge` et `default`. Il vise donc nginx sous l'alias privé unique
`shop-nginx`, et jamais sous le nom générique `nginx`, ambigu sur `edge` avec `service_identity`.

## Services

| Service | Rôle | Démarrage |
|---|---|---|
| `mongodb` | catalogue et outbox MongoDB | singleton, volume `mongodb_data`, replica set `rs0` |
| `redis` | cache applicatif de queries partagé | singleton dédié à Shop |
| `app` | PHP-FPM et requêtes HTTP | attend MongoDB et Redis sains |
| `worker` | consommateurs de l’outbox | même image que `app`, attend les mêmes dépendances |
| `nginx` | proxy FastCGI, backend privé de Varnish | attend `app` |
| `varnish` | cache HTTP public et réception des BAN | attend nginx |
| `s3` | **override seulement** : émulateur S3 (Adobe S3Mock) du bucket des images | singleton, volume `s3_data` ; en production, un bucket S3 |

MongoDB a une limite de 64 000 descripteurs : sans elle, `mongod` peut échouer avec
`TooManyFilesOpen`. Son healthcheck initialise `rs0` à la première exécution, puis vérifie son état
aux suivantes. Le replica set est obligatoire : les transactions MongoDB couvrent le flush ODM de
l’agrégat et de l’outbox.

## Une image, deux rôles

`app` et `worker` réemploient l’ancre de build et l’image
`en_develop_v3_php_service_shop_app:latest`. `SUPERVISOR_ROLE` sélectionne les processus :

- `web` démarre PHP-FPM ;
- `worker` démarre les deux consommateurs `domain_events`.

### Pas de cron dans le worker

Le worker est **répliqué** : une tâche planifiée qui y vivrait s’exécuterait une fois par réplique.
cron en a été retiré le 2026-09-14 — sa crontab ne contenait aucune tâche. Une tâche récurrente, le
jour où il y en aura une, tourne **en une seule instance** : un CronJob Kubernetes, ou à défaut un
conteneur dédié non répliqué. Jamais dans `worker`.

### Arrêter le worker sans couper un message

Trois réglages se tiennent, et un seul qui manque suffit à tuer le worker en plein message :

- **`pcntl`** dans l'image : sans lui, `messenger:consume` ne voit pas SIGTERM et PHP meurt dès le
  signal. Avec lui, la commande finit le message en cours, puis sort ;
- **`stopwaitsecs=50`** côté Supervisor, qui transmet SIGTERM et attend ;
- **`stop_grace_period: 60s`** sur `worker`, dans `docker-compose.yaml` : Docker tue à 10 s par
  défaut, quoi que promette Supervisor. 60 s couvrent la plus longue borne d'appel au bus (30 s par
  réception, 10 s par publication).

Un arrêt brutal reste possible (`docker kill`, mémoire épuisée, machine perdue). Le message réservé
revient alors au bout du `redeliver_timeout` de l'outbox, ramené à **300 s** : 3600 s retardaient
d'une heure chaque fait laissé en route.

Les deux rôles peuvent ainsi évoluer indépendamment sans exécuter des versions différentes du code.
`app` n’a pas de `container_name`, ce qui autorise `make up APP_REPLICAS=…`.

## Varnish et invalidation

Les GET publics du catalogue passent par Varnish ; les requêtes avec `Authorization` ou `Cookie`
sont transmises sans être stockées. Après le commit MongoDB, le middleware de commandes transforme
les Domain Events du catalogue en `Cache-Tags` API Platform et envoie un BAN à `VARNISH_URL`.

La documentation détaillée du cache HTTP et de ses tags est dans
[`varnish_cache.md`](varnish_cache.md).

## Base et override

Le fichier de base ne publie aucun port, ne monte pas le code de l’hôte et construit la cible Docker
`prod`. L’override local ajoute le port nginx (`NGINX_EXPOSED_PORT`, 20910 par défaut), les bind
mounts, la cible `dev` et le réseau `edge`. Il publie aussi MongoDB, RabbitMQ et Redis, mais sur
`127.0.0.1` seulement, sans quoi les conteneurs de `service_identity` les joindraient par la
passerelle du bridge Docker. Il ajoute enfin l'émulateur S3 `s3` (port `127.0.0.1:20914`) et monte
`docker/nginx/dev.d/`, qui relaie `/uploads/images/catalog/product/` vers lui : en production, les
images passent par un CDN devant le bucket ([`image_storage.md`](image_storage.md)). `docker-compose.prod.yaml` raccorde au contraire Varnish
à `edge`; `make up-prod` combine ce fichier avec la base. Une production n’emporte donc ni Composer,
ni PCOV, ni une dépendance au système de fichiers du développeur.
