---
paths:
  - "src/Encoder/**"
  - "src/Serializer/UploadedFileDenormalizer.php"
  - "src/State/WebtoonCoverProcessor.php"
---

# Envoi d'une couverture

- `src/State/WebtoonCoverProcessor.php` : enregistre la couverture par `UploadHandler` de VichUploader, puis passe la main au processor de Doctrine.
- `src/Encoder/MultipartDecoder.php` : lecture du format `multipart`, reprise de la documentation d'API Platform (« Handling File Upload ») ; une opération l'accepte par `inputFormats`.
- `src/Serializer/UploadedFileDenormalizer.php` : laisse passer tel quel un fichier envoyé en `multipart`, repris de la même documentation.
