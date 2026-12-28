---
paths:
  - "config/packages/monolog.yaml"
  - "config/packages/sentry.yaml"
  - "src/EventListener/ErreurServeurListener.php"
  - "src/Service/PreparationErreur.php"
  - "tests/SuiviErreursSimule.php"
  - "tests/erreur-fatale.php"
  - "tests/Api/SuiviErreursTest.php"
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
# Journaux et suivi des erreurs

## Journaux

En recette et en production, les accès ne sont notés que par le proxy : nginx (`access_log off`) et php-fpm (`access.log`, coupé dans l'image de production) n'en écrivent pas. En dev, sans proxy, il ne reste que les lignes `/index.php` de php-fpm. Les erreurs de nginx (niveau `error`) et de php-fpm vont dans les journaux de leur conteneur.

MonologBundle (`config/packages/monolog.yaml`). En prod, tout va sur stderr en JSON, que php-fpm renvoie dans les journaux du conteneur `php` : les erreurs (`main`, `fingers_crossed`, avec les 50 messages qui les précèdent) et le canal `securite` dès le niveau warning (copie de session de l'extension repérée, mot de passe accepté, au choix ou à la connexion, sans vérification des fuites). En test, seuls les messages `critical` (erreurs 500) s'affichent ; le canal `securite` va dans un `TestHandler` (`monolog.handler.securite`), lu par les tests.

## Suivi des erreurs
`sentry/sentry-symfony` (`config/packages/sentry.yaml`) envoie les erreurs à GlitchTip, en plus des journaux, quand `SENTRY_DSN` est rempli (vide en dev).
- Sont signalés : une requête dont une exception donne une réponse finale de code 500 ou plus (pas le 503 de `/sante`, rendu sans exception ; `ErreurServeurListener`, à la place de l'écouteur du bundle, qui décide avant que le code soit connu), une commande en échec, un message du worker après son dernier essai, une erreur fatale de PHP, et une copie de session de l'extension (`CopieSessionListener`, un problème par session). Un refus normal n'est jamais signalé : une exception qui en exprime un doit donner une réponse 4xx.
- `PreparationErreur` (`before_send`) voit chaque événement avant son envoi : elle y met l'id du compte connecté, et son login avec le lien vers sa fiche dans un contexte à part, et en retire ce qui peut contenir une donnée d'un lecteur. Base injoignable, l'erreur part sans le compte, qui ne peut pas être relu. Une donnée d'un lecteur ajoutée à un événement passe par elle, et la politique de confidentialité du front la dit.
- Le mail d'alerte est une simple notification : GlitchTip y recopie le titre du problème, qui ne contient donc jamais de donnée d'un lecteur. `PreparationErreur` n'y laisse que le type de l'exception, et met son message dans le contexte `erreur`, lisible dans l'outil seulement. Un texte fixe peut rester dans le titre (mail abandonné, copie de session).
- En test, `SuiviErreursSimule::evenements()` donne les événements depuis le début du test.
