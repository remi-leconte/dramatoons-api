---
paths:
  - "config/packages/monolog.yaml"
  - "docker/nginx/default.conf"
  - "docker/php/Dockerfile"
  - "src/EventListener/CopieSessionListener.php"
  - "src/Validator/MotDePasseNonFuiteValidator.php"
  - "src/EventListener/MotDePasseFuiteListener.php"
  - "tests/Api/Utilisateur/MotDePasseFuiteTest.php"
  - "tests/Api/Utilisateur/CopieSessionExtensionTest.php"
  - "tests/Api/Utilisateur/ReglesMotDePasseTest.php"
  - "tests/Api/Utilisateur/CompteSansEmailTest.php"
---
# Journaux

En recette et en production, les accès ne sont notés que par le proxy : nginx (`access_log off`) et php-fpm (`access.log`, coupé dans l'image de production) n'en écrivent pas. En dev, sans proxy, il ne reste que les lignes `/index.php` de php-fpm. Les erreurs de nginx (niveau `error`) et de php-fpm vont dans les journaux de leur conteneur.

MonologBundle (`config/packages/monolog.yaml`). En prod, tout va sur stderr en JSON, que php-fpm renvoie dans les journaux du conteneur `php` : les erreurs (`main`, `fingers_crossed`, avec les 50 messages qui les précèdent) et le canal `securite` dès le niveau warning (copie de session de l'extension repérée, mot de passe accepté, au choix ou à la connexion, sans vérification des fuites). En test, seuls les messages `critical` (erreurs 500) s'affichent ; le canal `securite` va dans un `TestHandler` (`monolog.handler.securite`), lu par les tests.
