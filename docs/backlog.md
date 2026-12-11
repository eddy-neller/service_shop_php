# Travaux en attente

Correctifs et décisions repérés, pas encore faits. Chaque entrée dit ce qu'on observe, d'où ça vient
et par où commencer. **Retirer l'entrée dans le commit qui la règle.** Par ordre de priorité.

---

## 1. Un objet envoyé à la place d'une IRI répond 500 au lieu de 400

*Repéré le 2026-12-02, présent sur `main`.*

- **Symptôme.** `POST /api/shop/products` avec `"category": {"id": "…"}`, ou une catégorie avec
  `"parent": {…}`, répond 500 « The input data is misformatted. ». Une IRI est la seule forme
  acceptée, et c'est ce que l'admin envoie.
- **Cause.** Le refus est levé par le sérialiseur d'API Platform
  (`vendor/api-platform/serializer/ItemNormalizerTrait.php`), et son exception n'a pas de statut
  dans `exception_to_status` (`config/packages/api_platform.yaml`), qui ne liste que les exceptions
  du Domain.
- **Piste.** Identifier la classe exacte de l'exception (la trace en dev la donne), puis la
  rattacher à 400. Une erreur de forme n'est pas une violation métier : 400, pas 422.
- **Vérification.** Test API dans `api.catalog.product` et `api.catalog.category` : objet à la place
  de l'IRI → 400 ; IRI → inchangé.

## 2. Les catégories enfants ne sont jamais purgées par Varnish

*Repéré le 2026-12-02.*

- **Symptôme.** `CategoryResource::$children` n'est pas traité comme une relation : ses éléments
  n'entrent pas dans `Cache-Tags`, et l'OpenAPI le décrit en `items: {}`.
- **Cause.** Son type n'est écrit qu'en PHPDoc (`@var list<…>`). Pour le lire, Symfony PropertyInfo
  a besoin de `phpdocumentor/reflection-docblock` / `type-resolver`, absents : le docblock est ignoré.
- **Pourquoi ce n'est pas un simple `composer require`.** Le paquet fait lire **tous** les docblocks
  du service : types OpenAPI, contrôles de dénormalisation, relations détectées. C'est une décision
  pour tout le service, pas un correctif local.
- **Piste.** Comparer avant / après réponses, `Cache-Tags` et OpenAPI complet sur toutes les
  ressources. Alternative locale à évaluer : déclarer le type de `children` sans PHPDoc.

## 3. L'OpenAPI des collections annonce des champs réservés à l'item

*Mis de côté le 2026-12-02 ; même écart dans `service_identity` (`nbLogin` de la liste admin).*

- **Symptôme.** `GET /api/shop/products` est documenté avec le schéma complet de `ShopProduct`
  (10 champs) ; la réponse n'en contient que 6 (`description`, `subtitle`… sont `:item:read`).
- **Cause.** Le générateur OpenAPI ne voit que les groupes déclarés sur les opérations ; `AutoGroup`
  ajoute les siens au moment de la requête.
- **Piste.** Déclarer aussi les groupes en `normalizationContext` sur chaque opération : un schéma par
  forme, `AutoGroup` inchangé à l'exécution. Coût : groupes écrits à deux endroits, noms de schémas
  plus longs. À faire dans les deux services ou dans aucun.
