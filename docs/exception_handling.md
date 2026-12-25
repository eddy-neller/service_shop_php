# Gestion des exceptions → statuts HTTP

Les exceptions métier du catalogue sont traduites en réponses HTTP par API Platform. Le Domain ne
connaît ni HTTP ni Symfony : la correspondance est définie uniquement dans
`config/packages/api_platform.yaml`, sous `api_platform.exception_to_status`.

## Mapping actuel

| Catégorie du Domain | Statut HTTP | Cas du catalogue |
|---|---:|---|
| `CustomerDisabledException` (exception ciblée, hors catégorie) | 403 | client désactivé agissant sur son panier ou ses adresses (`/me`) |
| `InvalidArgumentInterface` | 422 | UUID, slug, titres, sous-titres et descriptions invalides, montant invalide |
| `ConflictInterface` | 409 | titre de catégorie ou de produit déjà utilisé |
| `EntityNotFoundInterface` | 404 | catégorie ou produit absent |
| `DomainException` | 400 | fallback pour toute exception métier non catégorisée |
| `Symfony\Component\Serializer\Exception\ExceptionInterface` | 400 | corps mal formé : objet à la place d'une IRI, `"price": "abc"`, IRI invalide |
| `ApiPlatform\Metadata\Exception\InvalidArgumentException` | 400 | argument refusé par API Platform |

Les interfaces marqueur vivent dans `src/Domain/SharedKernel/Exception/`. Les exceptions du
catalogue héritent de `CatalogDomainException`, elle-même rattachée à `ShopDomainException` puis à
`DomainException`. Elles implémentent en plus l'interface qui décrit leur sens HTTP : l'héritage
reste propre au module et la catégorie est transversale.

```text
DomainException                              fallback 400
        ↑
ShopDomainException
        ↑
CatalogDomainException
        ↑
CategoryNotFoundException ─ implements EntityNotFoundInterface → 404
```

## Ordre du mapping

API Platform parcourt `exception_to_status` dans l'ordre et retient le premier type compatible.
Les catégories sémantiques doivent donc précéder le fallback générique :

```yaml
exception_to_status:
    App\Domain\Customer\Exception\CustomerDisabledException: 403   # exception ciblee d'abord
    App\Domain\SharedKernel\Exception\InvalidArgumentInterface: 422
    App\Domain\SharedKernel\Exception\ConflictInterface: 409
    App\Domain\SharedKernel\Exception\EntityNotFoundInterface: 404
    App\Domain\SharedKernel\Exception\DomainException: 400
    Symfony\Component\Serializer\Exception\ExceptionInterface: 400
    ApiPlatform\Metadata\Exception\InvalidArgumentException: 400
```

Une exception technique non mappée reste une erreur 500 : elle ne doit pas être artificiellement
transformée en erreur métier.

## Cette liste remplace celle d'API Platform

`exception_to_status` n'est **pas fusionné** avec les valeurs par défaut d'API Platform : le
déclarer les efface. Les deux dernières lignes en sont la copie. Sans elles, tout corps mal formé
répondait **500** — objet à la place d'une IRI, mauvais type de champ, IRI invalide — et rien ne
le signalait, puisque aucun test n'envoyait de tel corps (corrigé le 2026-12-11).

- **400, pas 422.** Ce sont des erreurs de forme, levées par le sérialiseur avant tout cas d'usage :
  aucune règle métier n'a été évaluée. Le message est générique (« The input data is misformatted. »).
- **La règle du Domain tient.** Une exception SPL brute (`\UnexpectedValueException`,
  `\InvalidArgumentException`) reste en 500 : seules les classes qui implémentent l'interface du
  sérialiseur, ou la sous-classe d'API Platform, sont visées.
- **Le prix.** L'interface couvre aussi les échecs de **normalisation** : un bug qui empêcherait de
  sérialiser une réponse répondrait 400 au lieu de 500. C'est le comportement par défaut d'API
  Platform, accepté tel quel.
- La troisième valeur par défaut, `Doctrine\ORM\OptimisticLockException: 409`, vise l'ORM, absent
  de ce service.

Vérification : `make unit-suite s=api.catalog.product` et `s=api.catalog.category`, cas
`Category as an object`, `Price not a number` et `Parent as an object`.

## Langue du détail

API Platform recopie le message de l'exception dans le `detail` de la réponse. Le message reste en
anglais dans le code ; `TranslatedErrorProvider` (décorateur de `api_platform.state.error_provider`)
le traduit dans la langue de la requête (`Accept-Language`, anglais par défaut) :

- la **clé** est le gabarit du message (`DomainException::getMessageTemplate()`), dans le domaine
  `exceptions` ;
- ses **valeurs** viennent de `getMessageParameters()` : un message qui en porte les nomme
  (`%min%`) et les passe à part, `new self('… %min% …', parameters: ['%min%' => $min])`. Avec un
  `sprintf`, la clé changerait à chaque valeur et ne serait jamais trouvée ;
- sans traduction, le message anglais reste.

`ExceptionTranslationsTest` relève les messages des sources et casse quand l'un manque dans
`translations/exceptions.fr.yaml`, quand une traduction ne sert plus, quand elle perd une valeur, ou
quand un message est composé (`sprintf`, concaténation). Une erreur technique (500) n'est pas une
`DomainException` : son détail n'est pas traduit.

Un client affiche le `detail`, il ne le compare pas : ce texte change avec la langue et les
corrections.

Un fichier de traduction ajouté n'est vu qu'à la compilation du conteneur : après en avoir créé un,
vider le cache (`bin/console cache:clear`, avec `--env=test` pour les tests).

## Ajouter une exception métier

1. La placer sous `src/Domain/Catalog/.../Exception/` et la faire hériter de l'exception de bounded
   context appropriée.
2. Lui faire implémenter `InvalidArgumentInterface`, `ConflictInterface` ou
   `EntityNotFoundInterface` si l'une de ces catégories convient.
3. Pour un statut réellement hors catégorie, ajouter une ligne explicite avant le fallback dans
   `exception_to_status`.
4. Traduire son message dans `translations/exceptions.fr.yaml`.
5. Ajouter les tests Domain et fonctionnels de l'opération API concernée.

Exemple :

```php
final class ProductTitleAlreadyUsedException extends CatalogDomainException implements ConflictInterface
{
}
```

Cette exception devient automatiquement une réponse 409 ; aucun code HTTP n'est ajouté au Domain.

`config/routes/api_platform.yaml` ne gère pas les erreurs : il déclare seulement les routes API
Platform, sans préfixe `/api`, car ce service expose directement `/shop/...`.
