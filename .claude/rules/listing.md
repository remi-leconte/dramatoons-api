---
paths:
  - "config/packages/cache.yaml"
  - "src/State/WebtoonProvider.php"
  - "src/Repository/WebtoonRepository.php"
  - "src/Entity/Webtoon.php"
  - "src/Entity/WebtoonUser.php"
  - "src/EventListener/WebtoonCacheInvalidatorListener.php"
  - "src/State/WebtoonTitleDeleteProcessor.php"
  - "tests/Api/FiltresTest.php"
  - "tests/Api/Webtoon/WebtoonListingTest.php"
  - "tests/Api/Webtoon/WebtoonParametresTest.php"
---
# Listing `GET /webtoons`

Lu par `WebtoonProvider`, et non par les filtres d'API Platform (`order[…]` y est ignoré). Les paramètres sont déclarés sur l'opération `GetCollection` de `Webtoon` (`parameters`, avec leurs valeurs permises, par défaut et leur description OpenAPI) : une valeur invalide donne 422, et le provider lit les valeurs validées.
- **`mode`** (obligatoire) : `bibliotheque` (suivis avec un état, un chapitre non nul ou une note, et dépubliés créés par l'utilisateur), `catalogue` et `search` (publiés), `ext` (comme `bibliotheque`, pour l'extension), `admin` (tous, `MODO_EMAIL_VALIDE` seulement : 403 sinon). Un visiteur non connecté reçoit une liste vide (403 pour `admin`).
- **Filtres** : `title` (titre principal ou secondaire), `status[]` et `exclude_status[]` (état du suivi), `statusWebtoon` (`completed` ou `ongoing`), `id`, et en mode admin `publish=false`. Un `id` ou un `title` vide est ignoré.
- **Tri** : `sortBy` = `added` (défaut), `title`, `rating`, `user_rating`, `user_updated` (bibliothèque et extension : dernière modification du suivi, ou du webtoon sans date de suivi ; ailleurs, comme `added`), `id`, `status`, `publish`, `updated` ; `sortOrder` = `asc`, `desc`, `ASC` ou `DESC` (`desc` par défaut). Ex aequo rangés par `id`, pour une pagination stable.
- **Pagination** : par API Platform (service `Pagination`) : `page` (400 si inférieure à 1 ou non numérique), `itemsPerPage` (20 par défaut, 100 au plus ; 400 si négatif), `pagination=false` (l'extension lit toute la bibliothèque d'un coup ; accepté dans tous les modes, il lève le plafond de 100). Chaque webtoon porte `userProgress`, le suivi de l'utilisateur courant.
- **Cache Redis à tags** : ids et total seulement, 10 jours ; `webtoons_list` (écriture sur un webtoon ou un titre, ou d'un suivi qui change la note) et `user_{id}` (écriture d'un suivi), vidés après le flush par `WebtoonCacheInvalidatorListener`. Quand une transaction englobe ce flush, le code qui l'ouvre vide de nouveau les mêmes tags après elle (par exemple `WebtoonTitleDeleteProcessor`).
- `src/Repository/WebtoonRepository.php` : contient les requêtes du listing.
