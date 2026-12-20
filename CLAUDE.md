# Dramatoons : API

Symfony 8.2, API Platform (JSON-LD et JSON), Doctrine ORM 3, PHP 8.4, MariaDB, Redis.
Auth, deux pare-feux (`security.yaml`), plus un pare-feu par connexion par mot de passe (`.claude/rules/sessions.md`) :
- `main`, le site : session par cookie (`POST /session/login`, `json_login` du pare-feu `session_login`, même contexte que `main`) et « se souvenir de moi » signé (`remember_me`, 15 jours prolongés à chaque usage), cookies `httpOnly`, `SameSite=Strict`, `Secure` en prod. Protection CSRF : `SameSite=Strict` arrête les autres sites, et `OrigineListener` refuse une requête qui modifie (contexte `main`, connexion comprise) si son `Origin` n'est pas dans `CORS_ALLOW_ORIGIN` : les autres sous-domaines de `dramatoons.ovh` (la recette) font partie du même site, et un formulaire multipart part sans requête préalable CORS. Session dans Redis : une session perdue n'est pas une déconnexion, le cookie « se souvenir de moi » la recrée. En dev, le front doit appeler l'API sur le même site que lui (même nom d'hôte, port indifférent), sinon le navigateur n'envoie pas les cookies.
- `jwt`, l'extension : JWT Lexik (15 min) et refresh token Gesdinet à usage unique (15 jours prolongés à chaque usage, au plus 60 jours après la connexion : `max_session_lifetime`, échéance de la famille fixée à la connexion), sans état. Un refresh token déjà utilisé et présenté de nouveau (`reuse_detection`, jetons consommés gardés 30 jours dans `cache.app`) coupe sa famille, c'est-à-dire cette session seulement ; `CopieSessionListener` l'écrit dans le journal `securite`. Les JWT déjà émis de la famille restent valables jusqu'à leur fin (15 min au plus). Connexion par `POST /login`, pare-feu `login`. `JwtRequestMatcher` lui envoie `/token/refresh` et toute requête avec `Authorization: Bearer`, sauf `/session/…`, qui reste au site.
- Tentatives de connexion (`login_throttling`) : `.claude/rules/sessions.md`.

Consignes propres à une partie du code : `.claude/rules/`, chargées avec les fichiers que vise leur en-tête `paths:`.

CI, relecture IA, publication, recette, livraison et configuration des serveurs : skill `ci-livraison` (workspace).

## Commandes
Toutes depuis `api/`, dans le conteneur `php` :

```sh
docker compose up -d                                              # dev (charge compose.override.yaml)
docker compose exec php php bin/console <commande>
docker compose exec php composer <commande>
docker compose exec php php bin/console doctrine:migrations:diff  # après modification d'une entité
docker compose exec php php bin/console doctrine:migrations:migrate
docker compose exec php php bin/console app:create-admin          # admin initial, via INITIAL_ADMIN_*
docker compose exec php php bin/console app:create-deleted-user   # compte « Utilisateur supprimé », via DELETED_USER_PASSWORD
docker compose exec php php bin/console app:test-data             # dev : supprime et recrée les données de test
docker compose exec php composer ci                               # vérifications de la CI
docker compose exec php composer test                             # tests PHPUnit
```

- `compose.override.yaml` (dev) se superpose à `compose.yaml` ; en recette et en prod, c'est `compose.prod.yaml` avec l'image publiée. En prod et en recette, l'entrypoint génère les clés JWT et applique les migrations au démarrage de `php-fpm`, et lance la console (`php …`) en `www-data` ; en dev, les migrations se lancent à la main.
- Service `worker` (même image que `php`) : `messenger:consume scheduler_default`, qui exécute les tâches planifiées ; il s'arrête toutes les heures ou au-delà de 128 Mo et Docker le relance. L'extension `pcntl` de l'image lui fait finir proprement le message en cours sur un arrêt de Docker (SIGTERM), au lieu d'attendre d'être tué 10 s plus tard. En dev, le relancer (`docker compose restart worker`) après une modification du planning.
- Données de test (`app:test-data`, dev uniquement) : comptes `test-…` (admin, modo, créateur, lecteur, inconnu, désactivé, non vérifié ; mot de passe `test-password`) et webtoons `[TEST] …` couvrant chaque cas de publication et de suivi. Utilisées par l'agent `testeur`.
- Migrations et changements de données (pouvoir toujours remettre la version précédente) : `.claude/rules/migrations.md`.
- Recipes Symfony : `.claude/rules/recipes.md`.
- `config/reference.php` et `config/schema.json` (options des bundles et leur schéma, lu par les éditeurs grâce à la première ligne des fichiers de `config/packages/`) sont régénérés en dev : les commiter avec la mise à jour qui les change.

## Configuration (dev)
- `.env`, versionné : valeurs par défaut du dev, sans secret. `.env.local`, non versionné : valeurs propres à la machine, lues par Symfony après `.env`. Dans les conteneurs, les vraies variables d'environnement l'emportent (`REDIS_URL` via `compose.yaml`).
- Compose ne lit que `.env` : MariaDB prend les valeurs par défaut de `compose.yaml`, auxquelles correspond le `DATABASE_URL` de `.env`. MariaDB ne lit ces variables qu'à la création de sa base : avec une base existante, `.env.local` définit le `DATABASE_URL` de ses vrais identifiants.
- En test, Symfony lit `.env.test` puis `.env.test.local` (pas `.env.local`) : en dev, `.env.test.local` donne un compte MariaDB qui peut créer la base de test.
- Une nouvelle variable d'environnement s'ajoute dans `.env` (valeur de dev) et dans l'`environment` de `compose.prod.yaml`.

## Journaux
MonologBundle (`config/packages/monolog.yaml`). En prod, tout va sur stderr en JSON, que php-fpm renvoie dans les journaux du conteneur `php` : les erreurs (`main`, `fingers_crossed`, avec les 50 messages qui les précèdent) et le canal `securite` dès le niveau warning (copie de session de l'extension repérée, mot de passe accepté sans vérification des fuites). En test, seuls les messages `critical` (erreurs 500) s'affichent ; le canal `securite` va dans un `TestHandler` (`monolog.handler.securite`), lu par les tests.

## Organisation
- `src/Entity/` : entités ; leurs `#[ApiResource]` définissent opérations, `security`, groupes et filtres des listes (`parameters`).
- `src/ApiResource/` : ressources qui ne sont pas des entités, sans traitement : `Me` (`/me`), dont le provider est dans `src/State/`.
- `src/Controller/SessionController.php` : réponse de `POST /session/login` (`user {id, login, roles, verified}`). `POST /session/logout` y est déclarée en `POST` seulement ; le `logout` du pare-feu `main` l'intercepte, et `LogoutListener` répond 204. Sa méthode n'est jamais exécutée (elle lève une exception si le pare-feu ne l'intercepte pas), et un `GET` reçoit 405 sans déconnecter.
- `src/Dto/` : données reçues par les actions sur un compte (mot de passe oublié, nouveau mot de passe, renvoi du lien de vérification, suppression de son compte). Ces actions sont des opérations de `User` (`input:` ce DTO, `output: false` : 204 sans contenu), traitées par un processor de `src/State/`.
- `src/State/` :
  - `WebtoonProvider` : listing de `GET /webtoons`, ses valeurs permises (`MODES`, `SORTS`) et son cache Redis (voir plus bas) ;
  - `WebtoonProcessor` : affecte le créateur et le titre ;
  - `WebtoonUserCreateProvider` : suivi à créer par `POST /webtoon_users` (`read: true`), dont `reader` est déjà l'utilisateur courant quand API Platform le remplit et le valide ;
  - `WebtoonCoverProcessor` : enregistre la couverture par `UploadHandler` de VichUploader, puis passe la main au processor de Doctrine ;
  - `UserProcessor` : hache le mot de passe, envoie le mail de vérification, coupe les sessions (ci-dessous) ;
  - `ForgotPasswordProcessor`, `ResetPasswordProcessor`, `ResendVerificationProcessor`, `UserVerificationProcessor` (nom de la route signée dans le lien du mail : `ROUTE`) : actions sur un compte ;
  - `MeProvider` : `/me` ;
  - `SuppressionCompteProcessor` : suppression de son propre compte, une fois le mot de passe actuel vérifié, par `UserDeleteProcessor` ;
  - `UserDeleteProcessor` : à la suppression d'un compte, supprime ses webtoons dépubliés que personne d'autre ne suit et donne les autres au compte « Utilisateur supprimé » (`User::DELETED_USER_LOGIN`, lui-même non supprimable).
- `src/Validator/` : `NouveauMotDePasse`, les règles d'un mot de passe choisi (règle « compte » 9), sur `plainPassword` de `User` et `ResetPasswordInput` : longueur, puis `MotDePasseNonFuite`, la contrainte `NotCompromisedPassword` de Symfony interrogée par le client HTTP `base_des_fuites.client` (délais dans `framework.yaml`), qui accepte sans vérifier quand la base ne répond pas et le note dans le canal `securite`. `MotDePasseActuel` : `UserPassword` de Symfony, dont chaque essai compte dans le limiteur de la connexion (`.claude/rules/sessions.md`) ; `MotDePasseActuelExige`, sur `User`, l'applique à `currentPassword` quand le propriétaire change son mot de passe, son email ou son login.
- `src/Repository/WebtoonRepository.php` : requêtes du listing.
- `src/Repository/UserRepository.php` : `upgradePassword()` (`PasswordUpgraderInterface`), que Symfony appelle après une connexion réussie (`/login`, `/session/login`) pour réenregistrer un hash dont le réglage est plus ancien que celui du hasher `auto`.
- `src/Encoder/MultipartDecoder.php` : lecture du format `multipart`, reprise de la documentation d'API Platform (« Handling File Upload ») ; une opération l'accepte par `inputFormats`.
- `src/Serializer/` :
  - `UploadedFileDenormalizer` : laisse passer tel quel un fichier envoyé en `multipart`, repris de la même documentation ;
  - `WebtoonNormalizer` : ajoute `canEdit` à chaque webtoon lu : vrai pour le créateur d'un webtoon dépublié que personne d'autre ne suit (`Webtoon::isEditableByCreator()`), quel que soit son rôle et même sans email validé (le front affiche alors les commandes et renvoie au profil ; `WEBTOON_EDIT` refuse) ; les seuls droits de modérateur ou d'administrateur ne le rendent jamais vrai, car hors administration ils n'ont que les droits d'un utilisateur ;
  - `UserContextBuilder` : `webtoon:write:modo` (`publish`) à `MODO_EMAIL_VALIDE`, seulement en complément de `webtoon:write` (pas sur la couverture) ; `user:read:owner` en lecture au propriétaire et à `ADMIN_EMAIL_VALIDE` ; `user:patch:owner` (login, email, mot de passe) au propriétaire ; `user:patch:admin` (login, email, un seul rôle, `publish`) à `ADMIN_EMAIL_VALIDE`, sur un compte existant seulement : jamais le mot de passe d'un autre compte.
- `src/EventListener/` : recalcul des stats d'un webtoon (`averageRating`, `readersCount`) à chaque écriture d'un suivi, invalidation du cache du listing (`WebtoonCacheInvalidatorListener`, seul endroit qui le vide), `lastLogin` à chaque connexion (mot de passe, reconnexion par « se souvenir de moi », renouvellement de jeton de l'extension ; pas à chaque requête de l'extension) et `user` dans la réponse de `/login`, réponse 204 de la déconnexion du site, contrôle de l'origine des requêtes du site (`OrigineListener`), réponse 429 d'un blocage des tentatives de connexion (`TropDeTentativesListener`), trace d'une copie de session de l'extension (`CopieSessionListener`, canal `securite` : login et nombre de sessions coupées, 0 si la session l'était déjà, sans IP).
- Mails (`src/Service/UserMailer.php`, modèles dans `templates/mail/`), tâches planifiées (`src/Scheduler/`) et Messenger : `.claude/rules/mails-taches.md`.
- Coupure des sessions du site et de l'extension : `.claude/rules/sessions.md`.
- `src/Security/` : `JwtRequestMatcher`, `CoupureSessions` (ci-dessus) ; `UserChecker` refuse un compte désactivé (`publish` faux) à la connexion, à chaque requête de l'extension (JWT et renouvellement) et du site (session relue, reconnexion par « se souvenir de moi ») ;
  - `EmailValideVoter` : `EMAIL_VALIDE` (`verified` vrai ; `null` : non validé), `MODO_EMAIL_VALIDE` et `ADMIN_EMAIL_VALIDE`, seuls contrôles d'administration (jamais `ROLE_MODO` ou `ROLE_ADMIN` seul) ; pourquoi pas un rôle : fiche 0013 du workspace ;
  - `WebtoonVoter` (webtoon, titres, couverture) : `WEBTOON_VIEW` : connecté, et webtoon publié, créé ou suivi, ou `MODO_EMAIL_VALIDE` ; `WEBTOON_EDIT` : `MODO_EMAIL_VALIDE`, ou créateur avec email validé d'un webtoon dépublié que personne d'autre ne suit (`Webtoon::isEditableByCreator()`, « Pas intéressé » compris).

## Endpoints
| Endpoint | Droits et particularités |
| --- | --- |
| `POST /session/login` `{login, password}` (JSON) | Site : pose les cookies de session et « se souvenir de moi », renvoie `user {id, login, roles, verified}`, sans jeton. Refus : 401 `{code, message}`, comme `/login` ; trop d'essais : 429 |
| `POST /session/logout` | Site : détruit la session, efface les cookies, 204 |
| `POST /login` `{login, password}` | Extension : renvoie `token`, `refresh_token`, `user {id, login, roles}`. Refus : 401 `{code, message}` ; trop d'essais : 429 |
| `POST /token/refresh` `{refresh_token}` | Nouveau `token` et nouveau `refresh_token` ; l'ancien n'est plus valable |
| `GET /me` | Connecté : `id`, `email` (absent si vide), `username`, `roles`, `total` (taille de la bibliothèque), `verified` (email validé) |
| `/users` | Liste : `ADMIN_EMAIL_VALIDE` (filtres `id`, `login`, `email`, `roles`, tri `order[…]`). Détail : connecté (`login`, `role`, `created` ; le reste au propriétaire et à `ADMIN_EMAIL_VALIDE`). `POST` = inscription. `email` exigé, sauf déjà vide (`EmailExige`) ; pris entre-temps : 409. `PATCH` : `ADMIN_EMAIL_VALIDE` ou soi-même ; le propriétaire qui change `plainPassword`, `email` ou `login` envoie `currentPassword` (422 sinon, 429 après trop d'essais). `DELETE` : `ADMIN_EMAIL_VALIDE`, sur le compte d'un autre ; son propre compte : `POST /users/{id}/suppression` `{currentPassword}`, 204. Le client écrit le mot de passe dans `plainPassword` (non enregistré, haché dans `password` par `UserProcessor`), jamais dans `password` |
| `POST /users/verify`, `/users/resend-verification` | Validation de l'email : `verify` reçoit les paramètres du lien dans l'URL, sans corps, et répond 204 (lien invalide ou d'une ancienne adresse : 404, expiré : 400 ; réutilisable jusqu'à son échéance). `resend-verification` répond pareil (204) pour toute adresse, mais n'envoie un lien qu'à un compte non vérifié |
| `POST /users/forgot-password`, `/users/reset-password` | Mot de passe oublié, 204 : même réponse pour une adresse inconnue ou une demande trop rapprochée (moins de 20 min), sans email. Un lien inconnu : 404, expiré : 400. Un changement de mot de passe (par le lien ou `PATCH`) ou d'email rend inutilisables tous les liens du compte (`UserProcessor`) ; un nouveau mot de passe coupe aussi toutes ses sessions |
| `/webtoons` | `GET` d'un webtoon : `WEBTOON_VIEW`. `POST` : `EMAIL_VALIDE`. `PATCH`, `DELETE` : `WEBTOON_EDIT`. `creator` (auteur du `POST`) et `image` (seulement via `/cover`) ne sont pas modifiables par le client ; `title` : un nouveau titre, ou un titre de ce webtoon (sinon 403) |
| `POST /webtoons/{id}/cover` | Opération de `Webtoon` : webtoon lu par API Platform (404), `WEBTOON_EDIT` (403). Multipart `file` (groupe `webtoon:cover`), JPEG ≤ 1 Mo (422), nom unique à chaque envoi. Réponse 200 : `image` seulement (groupe `webtoon:cover:read`, plus les clés JSON-LD) |
| `/webtoon_titles` | Liste : `MODO_EMAIL_VALIDE` (filtres `id`, `title`, `webtoon`). Le reste suit les droits du webtoon du titre |
| `/webtoon_users` (sans `PUT`) | Liste : `MODO_EMAIL_VALIDE` (filtres `reader`, `webtoon`). Détail : le lecteur ou `MODO_EMAIL_VALIDE`. `PATCH`, `DELETE` : le lecteur. `POST` : `WEBTOON_VIEW` sur le webtoon. `reader` et `webtoon` sont fixés à la création. Un suivi vide est refusé (422) : le front le supprime |

Filtres de relation de `/webtoon_users` et `/webtoon_titles` : `.claude/rules/filtres.md`.

## Listing `GET /webtoons`
Paramètres, filtres, tri, pagination et cache : `.claude/rules/listing.md`.

## Tests
PHPUnit, `composer test` : recrée la base `dramatoons_test`, applique les migrations, prépare les clés JWT de test, vide les couvertures et le cache Redis de test (ses clés contiennent des ids que la base recréée réutilise), puis lance PHPUnit.
- `tests/Api/` : vraies requêtes HTTP, un fichier par sujet des règles métier (`Webtoon/`, `Utilisateur/`) et `FiltresTest.php`, chaque test décrit en français par `#[TestDox]`. Ils héritent de `tests/Api/ApiTestCase.php` : `client($utilisateur)` (avec son JWT, `null` : non connecté), `post()`, `patch()`, `listing()`, `connexion()`, `jetonDuMail()`, `lienDeVerification()`, `verifier()`, `reponseComparable()`.
- `tests/Api/Utilisateur/SessionSiteTest.php` : la session du site, avec un client par navigateur (`createClient()` garde ses cookies). Les assertions de Symfony (`assertResponse…()`) lisent le dernier client créé : avec plusieurs clients, vérifier la réponse elle-même. Un client neuf garde en mémoire le compte lu par Foundry avant un changement fait par un autre client : `me()` arrête son noyau avant de lire `/me`.
- `tests/Factory/` : factories Foundry ; chaque test crée ses données (`WebtoonFactory::new()->publie()->create()`, `UserFactory::new()->moderateur()->create()`…), sans `app:test-data` ; `avecMotDePasse()` pour un compte qui se connecte par `/login`. La base est remise à vide après chaque test (DAMA).
- La base des fuites n'est jamais appelée : `tests/BaseDesFuitesSimulee.php` (`mock_response_factory` en test) répond qu'aucun mot de passe n'a fuité, sauf ceux de `fuite()`, et simule une panne (`panne()`) ; `ApiTestCase` la remet à zéro avant chaque test.
- Les mails envoyés se vérifient avec les assertions mailer de Symfony (`assertEmailCount()`, `getMailerMessage()`), `jetonDuMail()` pour le lien de mot de passe oublié, ou `lienDeVerification()` pour celui de vérification de l'email (que `verifier()` envoie à l'API comme le front).
- Un écart connu entre une règle et le code n'est pas supprimé : le test appelle `markTestIncomplete()` avec l'écart et son ticket.

## Git
Workflow : skill `workflow-github`. `.env.local` et `config/jwt/*.pem` ne sont pas versionnés.
