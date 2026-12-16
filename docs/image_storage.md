# Stockage des images de produit

> **En bref.** Une image téléversée part dans un **bucket S3 propre à ce service**, jamais sur le
> disque d'un conteneur. L'API rend une URL publique construite à partir d'une base configurable :
> en développement, un chemin que nginx relaie vers un émulateur S3 ; en production, un CDN placé
> devant le bucket.

## Pourquoi pas le disque

`app` et `nginx` sont deux images, donc deux systèmes de fichiers. Hors du bind mount de dev, `app`
écrivait l'image dans **sa** copie de `public/uploads/`, et `nginx` répondait 404 en la cherchant
dans la sienne, dès une seule instance (`back_php/ARCHITECTURE.md`, blocage n°1). Un volume partagé
aurait réparé ce cas, mais pas plusieurs nœuds. Le bucket est commun à toutes les instances.

## Le parcours

```text
POST /api/shop/products/{id}/image
  └─ UpdateProductImageByAdminCommandHandler
       ├─ ProductImageStorageInterface::store()   → PutObject  (avant la transaction)
       ├─ transaction MongoDB : updateImage()
       │    └─ échec → remove() du nouvel objet, le produit garde l'ancien
       └─ après le commit : remove() de l'ancienne image → DeleteObject
```

- **Nom** : 32 caractères aléatoires et une extension dérivée du MIME vérifié. Aucun nom fourni par
  le client n'atteint le bucket.
- **Un objet n'est jamais réécrit** : il porte `Cache-Control: public, max-age=31536000, immutable`,
  et un CDN ou un navigateur peut le garder sans limite.
- **Suppression après le commit** : un échec n'annule pas la commande déjà validée. Il laisse un
  objet orphelin, journalisé (`Unable to delete product image object.`).
- **S3 injoignable** : le dépôt échoue (500, `Unable to store product image.`) au bout de 30 s au
  plus, tentatives comprises (`BoundedS3ClientFactory`). Mesuré, émulateur arrêté : 500 en 7 s, image
  précédente conservée, `/health` et le catalogue toujours à 200.

## Taille d'un envoi

Trois barrières, et leur ordre décide de ce que lit le client :

| Barrière | Limite | Au-delà |
|---|---|---|
| Kong | aucune | — |
| nginx, `client_max_body_size` (`docker/nginx/nginx.conf`) | 12M | 413 en `application/problem+json` : « The request body exceeds 12 MiB. » ; rien n'atteint PHP |
| PHP, `post_max_size` et `upload_max_filesize` (`docker/app/php-fpm/php.ini`) | 12M, comme nginx | — |
| validateur (`app.product_image.max_size`, 10 Mio) | la borne métier | 422, avec la borne exacte |

nginx porte la seule limite de transport, réglée sur la plus grosse borne métier plus une marge pour
l'enveloppe multipart : un fichier juste au-dessus de la borne reçoit le message du validateur, pas
un 413. PHP vaut autant que nginx : plus bas, il viderait une requête que nginx a laissé passer, et
le client lirait « fichier absent » au lieu d'une erreur de taille.

Les tests d'API passent par le noyau, sans nginx ni php-fpm : c'est `UploadLimitsTest`
(`tooling.env`) qui vérifie cet ordre, la marge, l'absence de limite démesurée et le message du 413.
Changer une borne métier peut donc imposer de changer les deux fichiers.

## Développement

| Pièce | Rôle |
|---|---|
| service `s3` de l'override | Adobe S3Mock, bucket `shop-product-images` créé au démarrage, volume `s3_data` |
| `docker/nginx/dev.d/product-images.conf` | relaie les **GET** de `/uploads/images/catalog/product/` vers le bucket |
| `.env` | `S3_ENDPOINT=http://s3:9090`, `S3_PATH_STYLE_ENDPOINT=true`, clés factices `test` |
| `make fixtures` | dépose les 8 visuels versionnés de `assets/images/` sous le nom stable de chaque produit |

L'émulateur vit sur le réseau **par défaut** de la stack, comme la base : aucun autre service ne
peut joindre le bucket, et `app` l'atteint **sans** rejoindre le réseau du bus, que seul le worker
doit voir. La brique `aws_local` n'y est pour rien, et la stack démarre sans elle.

S3Mock ne vérifie aucune signature. C'est pourquoi son port n'est publié que sur `127.0.0.1`, et
pourquoi nginx refuse tout autre verbe que GET (403) : sans ce verrou, un `curl -X PUT` sur le port
public de nginx écrirait dans le bucket.

Le style de chemin (`S3_PATH_STYLE_ENDPOINT=true`) est obligatoire avec l'émulateur : en style
d'hôte virtuel, AsyncAws viserait `shop-product-images.s3`, qu'aucun DNS Docker ne résout.
`S3ClientWiringTest` le vérifie.

Inspecter le bucket depuis l'hôte : `curl localhost:20914/shop-product-images`.

`make up-prod` ne charge pas l'override : il n'a donc ni émulateur ni relais, et les images y
répondent 404. Il sert à éprouver Varnish, pas le stockage.

## Production

| Local | Production |
|---|---|
| S3Mock dans l'override | bucket S3 créé par l'IaC, propre à ce service |
| clés `test`/`test` dans `.env` | aucune clé : EKS Pod Identity, rôle IAM limité à `s3:PutObject` et `s3:DeleteObject` sur ce bucket |
| `S3_ENDPOINT=http://s3:9090`, style de chemin | `https://s3.${AWS_REGION}.amazonaws.com`, `S3_PATH_STYLE_ENDPOINT=false` |
| `PRODUCT_IMAGE_PUBLIC_URL=/uploads/images/catalog/product`, relayé par nginx | URL du CDN (CloudFront avec accès d'origine restreint) ; le bucket reste privé |

## Tests

Aucune suite ne dépend d'un S3, que la CI n'a pas : en test, le Port est servi par
`InMemoryProductImageStorage`. L'adaptateur S3 est éprouvé sur le vrai `S3Client` contre un client
HTTP simulé (`infra.adapter.catalog`), la fabrique de même (`infra.adapter.storage`), et le câblage
du conteneur par `infra.adapter.storage.wiring`.
