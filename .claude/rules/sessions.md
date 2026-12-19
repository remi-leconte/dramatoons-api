---
paths:
  - "config/packages/security.yaml"
  - "config/packages/cache.yaml"
  - "config/packages/rate_limiter.yaml"
  - "config/packages/lock.yaml"
  - "config/packages/gesdinet_jwt_refresh_token.yaml"
  - "config/packages/lexik_jwt_authentication.yaml"
  - "docker/nginx/default.conf"
  - "src/Entity/User.php"
  - "src/Entity/RefreshToken.php"
  - "src/Repository/UserRepository.php"
  - "src/Security/**"
  - "src/Controller/SessionController.php"
  - "src/EventListener/**"
  - "src/State/UserProcessor.php"
  - "src/State/ResetPasswordProcessor.php"
  - "src/State/UserDeleteProcessor.php"
  - "src/State/SuppressionCompteProcessor.php"
  - "src/Validator/MotDePasseActuel*.php"
  - "tests/Api/Utilisateur/**"
  - "tests/Api/ApiTestCase.php"
---
# Connexions et sessions

- Tentatives de connexion (`login_throttling`, règle « compte » 8) : un seul limiteur pour `/login` et `/session/login` (`app.limiteur_connexion`, `config/packages/rate_limiter.yaml`, pool Redis `cache.limiteur_connexion`, vidé avant chaque test par `ApiTestCase`), protégé des essais simultanés par le verrou de `symfony/lock` (`LOCK_DSN=flock` : un fichier dans le conteneur `php`, qui reçoit seul les connexions ; à passer sur Redis si plusieurs conteneurs les recevaient). Chaque connexion a son pare-feu (`login`, `session_login`) parce que `login_throttling` compte toutes les authentifications de son pare-feu : dans `jwt` ou `main`, un blocage refuserait les requêtes de l'extension, son renouvellement ou la reconnexion par « se souvenir de moi ». `remember_me` est déclaré à l'identique dans `session_login` (qui pose le cookie) et `main` (qui le lit). Refus : 429 `{code, message}` et `Retry-After` (`TropDeTentativesListener`), au lieu du 401 de Lexik. Le mot de passe actuel demandé par le profil et la suppression de son compte (`MotDePasseActuelValidator`) consomme le même limiteur quand il n'est pas vide, sous le login enregistré (données d'origine de Doctrine : la requête peut le changer), et le remet à zéro quand il est juste ; refus : 429 au format d'erreur d'API Platform (`TooManyRequestsHttpException`), avec `Retry-After`. L'IP du client est `REMOTE_ADDR`, écrite par le nginx de l'API d'après la dernière adresse de `X-Forwarded-For`, celle qu'ajoute le proxy du serveur (`real_ip`, `real_ip_recursive off` : un seul proxy de confiance, `docker/nginx/default.conf`) ; Symfony n'a pas de `trusted_proxies`.
- Coupure des sessions du site : Symfony ferme une session dont le compte a changé (`User::isEqualTo()` : mot de passe, login, rôles, `rememberToken` ; un compte désactivé est refusé par `UserChecker`, relancé à chaque relecture du compte, `user_checker_on_refresh`), et efface alors le cookie « se souvenir de moi » de ce navigateur. Les cookies des autres navigateurs sont signés sur le mot de passe, le rôle et `User::rememberToken`, que `CoupureSessions` change (`couperToutes()`, ou `couperSite()` pour un changement de login ou de rôle ; un changement de rôle laisse l'extension connectée) : ils ne reconnectent plus après un nouveau mot de passe, un changement de login ou de rôle, ou une désactivation (même suivie d'une réactivation), ni pour un compte supprimé. Le hash réenregistré à la connexion par `UserRepository::upgradePassword()` (réglage plus ancien que l'actuel) ferme de même, une fois, toutes les sessions et cookies du site du compte, sauf la session qui se connecte par `/session/login` (elle enregistre déjà le nouveau hash) : une connexion par `/login` ferme donc aussi la session du site du même navigateur. Pas de `CoupureSessions` : l'extension reste connectée. Limite acceptée de la règle « compte » 7, choix dans la fiche de décision 0012 du workspace. Autre limite acceptée : deux connexions presque simultanées avec l'ancien hash écrivent chacune le sien, et la session du site dont le hash est écrasé se ferme une fois. La session de la requête qui fait le changement enregistre le compte modifié et ne se verrait pas changer : `CoupureSessions::couperSessionCourante()` la ferme à la fin de la requête (`Security::logout()`), après un nouveau mot de passe, un changement de login ou de rôle, ou la suppression de son compte (avant la suppression, qui efface l'id). `User::__serialize()` ne met en session que l'id, le login, les rôles et les empreintes du mot de passe et de `rememberToken`.
- Coupure des sessions de l'extension : `CoupureSessions::couperExtension()` (appelé aussi par `couperToutes()`) appelle `revokeAllForUser()` de Gesdinet après un nouveau mot de passe (`UserProcessor`, `ResetPasswordProcessor`), une désactivation, un changement de login (`UserProcessor`) ou la suppression du compte (`UserDeleteProcessor`, après la suppression réussie). Refresh tokens et marques sont enregistrés sous le login (`getUserIdentifier()`), pas sous l'id : un changement de login coupe donc sous l'ancien (`previous_data`), sinon un compte qui reprendrait ce login hériterait des sessions. `revokeAllForUser()` supprime les refresh tokens du compte et, avec `block_jwts_on_revocation`, pose une marque (pool `cache.revocation_sessions`, 1 h, au moins la durée d'un JWT) en base, table `revocation_sessions` (`cache.adapter.doctrine_dbal`), une par compte, réécrite à chaque coupure, qui fait refuser les JWT émis jusqu'à cette seconde comprise : un test qui se reconnecte après une coupure attend une seconde.
