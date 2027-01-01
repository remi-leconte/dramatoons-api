---
paths:
  - "src/Entity/Webtoon.php"
  - "src/Encoder/**"
  - "src/Serializer/UploadedFileDenormalizer.php"
  - "src/State/WebtoonCoverProcessor.php"
  - "src/State/BlocageCouvertureProcessor.php"
  - "src/State/DeblocageCouvertureProcessor.php"
  - "src/State/HomonymesProvider.php"
  - "src/Repository/WebtoonRepository.php"
---

# Couverture d'un webtoon

- `src/State/WebtoonCoverProcessor.php` : enregistre la couverture par `UploadHandler` de VichUploader, puis passe la main au processor de Doctrine.
- `src/Encoder/MultipartDecoder.php` : lecture du format `multipart`, reprise de la documentation d'API Platform (« Handling File Upload ») ; une opération l'accepte par `inputFormats`.
- `src/Serializer/UploadedFileDenormalizer.php` : laisse passer tel quel un fichier envoyé en `multipart`, repris de la même documentation.
- `src/State/BlocageCouvertureProcessor.php` et `DeblocageCouvertureProcessor.php` : retrait et blocage à la demande d'un ayant droit (`Webtoon::$coverBlockedAt`), et levée. Pourquoi bloquer le webtoon plutôt que l'image : fiche [0039](https://github.com/remi-leconte/dramatoons-workspace/blob/main/docs/decisions/0039-couverture-bloquee-sur-le-webtoon.md) du workspace.
- `src/State/HomonymesProvider.php` : webtoons de même titre à vérifier, pour l'avertissement de la fiche d'administration (requête : `findHomonymesDeBlocageInverse()` de `src/Repository/WebtoonRepository.php`).

## Endpoints
| Endpoint | Droits et particularités |
| --- | --- |
| `POST /webtoons/{id}/cover` | Opération de `Webtoon` : webtoon lu par API Platform (404), `WEBTOON_EDIT` (403). Multipart `file` (groupe `webtoon:cover`), JPEG ≤ 1 Mo, couverture non bloquée (422), nom unique à chaque envoi. Réponse 200 : `image` seulement (groupe `webtoon:cover:read`, plus les clés JSON-LD) |
| `/webtoons/{id}/cover/blocage` | `POST` (`MODO_EMAIL_VALIDE`, sans corps) : efface la couverture et la bloque ; 200 avec `coverBlockedAt` seulement ; 500 sans rien enregistrer si l'image n'a pas pu être effacée. `DELETE` (`ADMIN_EMAIL_VALIDE`) : lève le blocage, 204 |
| `GET /webtoons/{id}/homonymes` | `MODO_EMAIL_VALIDE`. Webtoons qui ont un titre en commun et dont la couverture est dans l'état inverse (bloquée ou non) : `id` et `title` |
