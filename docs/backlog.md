# Travaux en attente

Correctifs et décisions repérés, pas encore faits. Chaque entrée dit ce qu'on observe, d'où ça vient
et par où commencer. **Retirer l'entrée dans le commit qui la règle.** Par ordre de priorité.

---

## 1. Les catégories enfants ne sont jamais purgées par Varnish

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

## 2. L'OpenAPI des collections annonce des champs réservés à l'item

*Mis de côté le 2026-12-02 ; même écart dans `service_identity` (`nbLogin` de la liste admin).*

- **Symptôme.** `GET /api/shop/products` est documenté avec le schéma complet de `ShopProduct`
  (10 champs) ; la réponse n'en contient que 6 (`description`, `subtitle`… sont `:item:read`).
- **Cause.** Le générateur OpenAPI ne voit que les groupes déclarés sur les opérations ; `AutoGroup`
  ajoute les siens au moment de la requête.
- **Piste.** Déclarer aussi les groupes en `normalizationContext` sur chaque opération : un schéma par
  forme, `AutoGroup` inchangé à l'exécution. Coût : groupes écrits à deux endroits, noms de schémas
  plus longs. À faire dans les deux services ou dans aucun.
