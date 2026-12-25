# Cache HTTP — Varnish

Le cache HTTP partagé est assuré par Varnish, placé devant nginx :

```text
client → Varnish → nginx → app → MongoDB
```

Varnish est construit depuis `docker/varnish/`. En production,
`docker-compose.prod.yaml` lui donne l'alias réseau `service-shop` visé par Kong. En développement,
nginx reçoit directement cet alias et le port 20910 : le profiler Symfony voit alors la requête
courante, sans en-têtes de profiler resservis par un hit. Varnish reste démarré sur le réseau interne
pour recevoir les BAN des commandes.

Le backend Varnish est nginx sous l'alias privé unique `shop-nginx` : le nom générique `nginx` est
ambigu sur le réseau partagé avec `service_identity`. MongoDB et Redis ne sont joints ni par Varnish
ni par Kong.

## En-têtes de cache

Les opérations `GET` publiques de `CategoryResource` et `ProductResource` annoncent (mesuré le
2026-10-26) :

```text
Cache-Control: max-age=0, public, s-maxage=86400
```

Soit **aucune fraîcheur côté navigateur**, et vingt-quatre heures pour Varnish, qui lit
`s-maxage`. C'est la seule façon pour une purge de tenir : Varnish obéit à un `BAN`, un navigateur
non. Avec une copie navigateur fraîche, une modification du catalogue resterait invisible à ce
client jusqu'à son expiration, quelle que soit la purge. Ces en-têtes sont définis par opération
dans :

- `src/Presentation/Catalog/ApiResource/CategoryResource.php` ;
- `src/Presentation/Catalog/ApiResource/ProductResource.php`.

API Platform active également les ETags dans ses en-têtes par défaut
(`config/packages/api_platform.yaml`). Aucun listener `Last-Modified` n'est installé dans ce
service.

Après le commit MongoDB, `CacheInvalidationMiddleware` traduit les Domain Events du catalogue en
IRIs API Platform et envoie un `BAN` à `VARNISH_URL` (`http://varnish`). Les collections sont toujours
invalidées ; l'item affecté et les catégories concernées le sont aussi. Ainsi un déplacement de
catégorie purge le cache partagé avant la réponse HTTP. Le VCL traite les `BAN` avant le filtre des
méthodes cacheables et n'autorise que le réseau interne Docker.

Les réponses avec `Authorization` ou `Cookie` sont systématiquement transmises à nginx sans être
stockées. Un `BAN` ne corrige pas une réponse déjà gardée par un navigateur : c'est la raison du
`max-age=0` ci-dessus.

## La langue

Le `detail` d'une erreur suit `Accept-Language` ([`exception_handling.md`](exception_handling.md)), et
Symfony ajoute donc cet en-tête au `Vary` de toutes les réponses. Varnish garde une copie par valeur
distincte : le VCL la ramène à `fr` ou `en`, soit deux copies au plus. Une langue ajoutée à
`config/packages/translation.yaml` s'ajoute aussi au VCL.

## La taille de `Cache-Tags`

`Cache-Tags` liste l'IRI de **chaque élément** d'une collection, environ 80 octets chacun : à
100 éléments, l'en-tête pèse près de 8 Ko. Les tampons d'en-têtes par défaut ne le laissaient pas
passer : nginx (4 Ko de `fastcgi_buffer_size`) cédait dès 50 produits par page, Kong (son
`proxy_buffer_size`) au même seuil, et Varnish (8 Ko de `http_resp_hdr_len`) à 100 catégories.
Chacun répondait 502 ou 503 alors que l'application avait répondu 200.

Trois réglages tiennent ensemble, dimensionnés pour un plafond :

| Où | Réglage |
|---|---|
| `src/Application/Shared/ReadModel/Pagination.php` | `itemsPerPage` plafonné à **100**, sans erreur (comme le `maximum_items_per_page` d'API Platform) |
| `docker/nginx/conf.d/default.conf` | `fastcgi_buffer_size 32k` |
| `docker/varnish/Dockerfile` | `http_resp_hdr_len=32k`, `http_resp_size=64k`, posés dans l'image pour partir en production avec elle |
| `back_php/gateway/docker-compose.yaml` | `KONG_NGINX_PROXY_PROXY_BUFFER_SIZE: 32k` |

Sans le plafond, aucun tampon ne suffirait : `itemsPerPage=1000` produirait 80 Ko de tags.
**Relever le plafond impose de relever les tampons.** Le VCL retire enfin `Cache-Tags` de la
réponse livrée (`vcl_deliver`) : le `BAN` lit les tags de l'objet stocké, le client n'en a pas
l'usage. En développement, nginx sert Kong en direct et l'en-tête arrive donc jusqu'au client.

Vérification, des trois côtés (mesuré le 2026-12-10, 200 partout) :

```bash
curl -s -o /dev/null -w '%{http_code}\n' 'localhost:20910/api/shop/products?itemsPerPage=100'   # nginx
curl -s -o /dev/null -w '%{http_code}\n' 'localhost:20800/api/shop/products?itemsPerPage=100'   # Kong
docker compose exec -T varnish wget -S -q -O /dev/null \
  'http://localhost/api/shop/products?itemsPerPage=100' 2>&1 | grep -E 'HTTP/|X-Total-Pages'   # Varnish
```

`X-Total-Pages` doit valoir 10 pour 1000 produits, que `itemsPerPage` vaille 100 ou 1000.

## Vérification

Après `make up`, deux GET publics identiques doivent faire apparaître deux identifiants dans
`X-Varnish` sur le second : il est servi depuis le proxy. Après un PATCH de catégorie, un GET
identique doit redevenir un miss avec un seul identifiant : la commande a émis le
`CategoryMovedEvent`, puis le middleware a envoyé le BAN.
