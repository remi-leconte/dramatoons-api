# Dramatoons : API

Symfony 8.2, API Platform (JSON-LD et JSON), Doctrine ORM 3, PHP 8.4, MariaDB, Redis.
Auth, deux pare-feux (`security.yaml`) :
- `main`, le site : session par cookie (`POST /session/login`, `json_login`) et « se souvenir de moi » signé (`remember_me`, 15 jours prolongés à chaque usage), cookies `httpOnly`, `SameSite=Strict`, `Secure` en prod. Protection CSRF : `SameSite=Strict` arrête les autres sites, et `OrigineListener` refuse une requête qui modifie (pare-feu `main`) si son `Origin` n'est pas dans `CORS_ALLOW_ORIGIN` : les autres sous-domaines de `dramatoons.ovh` (la recette) font partie du même site, et un formulaire multipart part sans requête préalable CORS. Session dans Redis : une session perdue n'est pas une déconnexion, le cookie « se souvenir de moi » la recrée. En dev, le front doit appeler l'API sur le même site que lui (même nom d'hôte, port indifférent), sinon le navigateur n'envoie pas les cookies.
- `jwt`, l'extension : JWT Lexik (15 min) et refresh token Gesdinet à usage unique (15 jours prolongés à chaque usage, au plus 60 jours après la connexion : `max_session_lifetime`, échéance de la famille fixée à la connexion), sans état. Un refresh token déjà utilisé et présenté de nouveau (`reuse_detection`, jetons consommés gardés 30 jours dans `cache.app`) coupe sa famille, c'est-à-dire cette session seulement ; `CopieSessionListener` l'écrit dans le journal `securite`. Les JWT déjà émis de la famille restent valables jusqu'à leur fin (15 min au plus). `JwtRequestMatcher` lui envoie `/login`, `/token/refresh` et toute requête avec `Authorization: Bearer`, sauf `/session/…`, qui reste au site.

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
- Recipes Symfony : `composer recipes`, puis `composer recipes:update <paquet>` (dépôt sans changement en cours), et chaque modification relue avant d'être gardée. Écartés exprès : `AGENTS.md` et `.symfony.local.yaml` (Symfony CLI, `symfony serve`, `php bin/phpunit` : le projet passe par Docker et `composer test`), et la recipe de `doctrine-migrations-bundle` pour Symfony 8.2, qui déplace les migrations sous `App\Migrations` : la base, qui enregistre chaque migration jouée sous son nom complet, les rejouerait toutes. De la recipe de `symfony/messenger`, seul `messenger.yaml` est gardé, réduit à `messenger: ~` : ni `MESSENGER_TRANSPORT_DSN` ni transports d'exemple, car il n'y a pas de transport asynchrone (voir Messenger plus bas). De la recipe de `symfony/monolog-bundle`, le gestionnaire `deprecation` de prod est écarté (une dépréciation par requête encombrerait les journaux ; elles se voient en dev et dans les tests), et la configuration de test est remplacée (ci-dessous, « Journaux »). La recipe de `symfony/security-csrf` est enregistrée dans `symfony.lock` sans son fichier `csrf_protection.yaml` : l'API n'a pas de formulaire, et les requêtes du site sont protégées par `SameSite=Strict` et `OrigineListener` (ci-dessus).
- `config/reference.php` et `config/schema.json` (options des bundles et leur schéma, lu par les éditeurs grâce à la première ligne des fichiers de `config/packages/`) sont régénérés en dev : les commiter avec la mise à jour qui les change.

## Configuration (dev)
- `.env`, versionné : valeurs par défaut du dev, sans secret. `.env.local`, non versionné : valeurs propres à la machine, lues par Symfony après `.env`. Dans les conteneurs, les vraies variables d'environnement l'emportent (`REDIS_URL` via `compose.yaml`).
- Compose ne lit que `.env` : MariaDB prend les valeurs par défaut de `compose.yaml`, auxquelles correspond le `DATABASE_URL` de `.env`. MariaDB ne lit ces variables qu'à la création de sa base : avec une base existante, `.env.local` définit le `DATABASE_URL` de ses vrais identifiants.
- En test, Symfony lit `.env.test` puis `.env.test.local` (pas `.env.local`) : en dev, `.env.test.local` donne un compte MariaDB qui peut créer la base de test.
- Une nouvelle variable d'environnement s'ajoute dans `.env` (valeur de dev) et dans l'`environment` de `compose.prod.yaml`.

## Journaux
MonologBundle (`config/packages/monolog.yaml`). En prod, tout va sur stderr en JSON, que php-fpm renvoie dans les journaux du conteneur `php` : les erreurs (`main`, `fingers_crossed`, avec les 50 messages qui les précèdent) et le canal `securite` dès le niveau warning (copie de session de l'extension repérée). En test, seuls les messages `critical` (erreurs 500) s'affichent ; le canal `securite` va dans un `TestHandler` (`monolog.handler.securite`), lu par les tests.

## Organisation
- `src/Entity/` : entités ; leurs `#[ApiResource]` définissent opérations, `security`, groupes et filtres des listes (`parameters`).
- `src/ApiResource/` : ressources qui ne sont pas des entités, sans traitement : `Me` (`/me`), dont le provider est dans `src/State/`.
- `src/Controller/SessionController.php` : réponse de `POST /session/login` (`user {id, login, roles}`). `POST /session/logout` y est déclarée en `POST` seulement ; le `logout` du pare-feu `main` l'intercepte, et `LogoutListener` répond 204. Sa méthode n'est jamais exécutée (elle lève une exception si le pare-feu ne l'intercepte pas), et un `GET` reçoit 405 sans déconnecter.
- `src/Dto/` : données reçues par les actions sur un compte (mot de passe oublié, nouveau mot de passe, renvoi du lien de vérification). Ces actions sont des opérations de `User` (`input:` ce DTO, `output: false` : 204 sans contenu), traitées par un processor de `src/State/`.
- `src/State/` :
  - `WebtoonProvider` : listing de `GET /webtoons`, ses valeurs permises (`MODES`, `SORTS`) et son cache Redis (voir plus bas) ;
  - `WebtoonProcessor` : affecte le créateur et le titre ;
  - `WebtoonUserCreateProvider` : suivi à créer par `POST /webtoon_users` (`read: true`), dont `reader` est déjà l'utilisateur courant quand API Platform le remplit et le valide ;
  - `WebtoonCoverProcessor` : enregistre la couverture par `UploadHandler` de VichUploader, puis passe la main au processor de Doctrine ;
  - `UserProcessor` : hache le mot de passe, envoie le mail de vérification, coupe les sessions (ci-dessous) ;
  - `ForgotPasswordProcessor`, `ResetPasswordProcessor`, `ResendVerificationProcessor`, `UserVerificationProcessor` (nom de la route signée dans le lien du mail : `ROUTE`) : actions sur un compte ;
  - `MeProvider` : `/me` ;
  - `UserDeleteProcessor` : à la suppression d'un compte, supprime ses webtoons dépubliés que personne d'autre ne suit et donne les autres au compte « Utilisateur supprimé » (`User::DELETED_USER_LOGIN`, lui-même non supprimable).
- `src/Repository/WebtoonRepository.php` : requêtes du listing.
- `src/Encoder/MultipartDecoder.php` : lecture du format `multipart`, reprise de la documentation d'API Platform (« Handling File Upload ») ; une opération l'accepte par `inputFormats`.
- `src/Serializer/` :
  - `UploadedFileDenormalizer` : laisse passer tel quel un fichier envoyé en `multipart`, repris de la même documentation ;
  - `WebtoonNormalizer` : ajoute `canEdit` à chaque webtoon lu : vrai pour le créateur d'un webtoon dépublié que personne d'autre ne suit (`Webtoon::isEditableByCreator()`), quel que soit son rôle ; les seuls droits de modérateur ou d'administrateur ne le rendent jamais vrai, car hors administration ils n'ont que les droits d'un utilisateur ;
  - `UserContextBuilder` : groupes selon le rôle : `webtoon:write:modo` (`publish`) à partir de MODO, seulement en complément de `webtoon:write` (pas sur la couverture) ; `user:read:owner` en lecture au propriétaire et à l'admin ; `user:patch:owner` (login, email, mot de passe) au propriétaire ; `user:patch:admin` (login, email, un seul rôle, `publish`) à l'admin, sur un compte existant seulement : jamais le mot de passe d'un autre compte.
- `src/EventListener/` : recalcul des stats d'un webtoon (`averageRating`, `readersCount`) à chaque écriture d'un suivi, invalidation du cache du listing (`WebtoonCacheInvalidatorListener`, seul endroit qui le vide), `lastLogin` à chaque connexion (mot de passe, reconnexion par « se souvenir de moi », renouvellement de jeton de l'extension ; pas à chaque requête de l'extension) et `user` dans la réponse de `/login`, réponse 204 de la déconnexion du site, contrôle de l'origine des requêtes du site (`OrigineListener`), trace d'une copie de session de l'extension (`CopieSessionListener`, canal `securite` : login et nombre de sessions coupées, 0 si la session l'était déjà, sans IP).
- `src/Service/UserMailer.php` : mails de vérification et de mot de passe oublié, modèles dans `templates/mail/`, lien vers `FRONTEND_URL` valable 1 h.
  - Vérification : `symfonycasts/verify-email-bundle`, lien signé, sans rien en base. La signature porte sur l'URL de l'API (`/users/verify?expires&id&signature&token`) : le lien du mail mène au front, qui appelle l'API avec les mêmes paramètres.
  - Mot de passe oublié : `symfonycasts/reset-password-bundle` (entité `ResetPasswordRequest`, `config/packages/reset_password.yaml` : une demande toutes les 20 min par compte).
- `src/Scheduler/DefaultScheduleProvider.php` : tâches planifiées (Symfony Scheduler), exécutées par le service `worker` : chaque jour à 4 h (UTC), `gesdinet:jwt:clear --direct` supprime les jetons de renouvellement expirés. `config/packages/scheduler.yaml` garde l'état du planning dans le cache Redis (un worker redémarré reprend où il en était) et ne rattrape qu'une fois les passages manqués. Les tests font tourner le planning sur une horloge simulée (`MockClock`) et lancent sa tâche par le bus de Messenger.
- Messenger n'a aucun transport (`messenger.yaml`) : tout message est traité sur-le-champ. Le Mailer (mails de vérification et de mot de passe oublié) et API Platform passent eux aussi par son bus. Un transport ou un routage ajouté (`*`, `SendEmailMessage`, `RunCommandMessage`) doit tenir compte de ces messages : le worker ne consomme que `scheduler_default`, un mail routé ailleurs ne partirait jamais.
- Coupure des sessions du site : Symfony ferme une session dont le compte a changé (`User::isEqualTo()` : mot de passe, login, rôles, `rememberToken` ; un compte désactivé est refusé par `UserChecker`, relancé à chaque relecture du compte, `user_checker_on_refresh`), et efface alors le cookie « se souvenir de moi » de ce navigateur. Les cookies des autres navigateurs sont signés sur le mot de passe, le rôle et `User::rememberToken`, que `CoupureSessions` change (`couperToutes()`, ou `couperSite()` pour un changement de rôle, qui laisse l'extension connectée) : ils ne reconnectent plus après un nouveau mot de passe, un changement de login ou de rôle, ou une désactivation (même suivie d'une réactivation), ni pour un compte supprimé. La session de la requête qui fait le changement enregistre le compte modifié et ne se verrait pas changer : `CoupureSessions::couperSessionCourante()` la ferme à la fin de la requête (`Security::logout()`), après un nouveau mot de passe, un changement de login ou de rôle, ou la suppression de son compte (avant la suppression, qui efface l'id). `User::__serialize()` ne met en session que l'id, le login, les rôles et les empreintes du mot de passe et de `rememberToken`.
- Coupure des sessions de l'extension : `CoupureSessions::couperToutes()` appelle `revokeAllForUser()` de Gesdinet après un nouveau mot de passe (`UserProcessor`, `ResetPasswordProcessor`), un changement de login ou une désactivation (`UserProcessor`). Il supprime les refresh tokens du compte et, avec `block_jwts_on_revocation`, pose une marque (pool `cache.revocation_sessions`, 1 h, au moins la durée d'un JWT) en base, table `revocation_sessions` (`cache.adapter.doctrine_dbal`), une par compte, réécrite à chaque coupure, qui fait refuser les JWT émis jusqu'à cette seconde comprise : un test qui se reconnecte après une coupure attend une seconde.
- `src/Security/` : `JwtRequestMatcher`, `CoupureSessions` (ci-dessus) ; `UserChecker` refuse un compte désactivé (`publish` faux) à la connexion, à chaque requête de l'extension (JWT et renouvellement) et du site (session relue, reconnexion par « se souvenir de moi ») ; `WebtoonVoter` (webtoon, titres, couverture) :
  - `WEBTOON_VIEW` : connecté, et webtoon publié, créé ou suivi, ou MODO ;
  - `WEBTOON_EDIT` : MODO, ou créateur d'un webtoon dépublié que personne d'autre ne suit (`Webtoon::isEditableByCreator()`, « Pas intéressé » compris).

## Endpoints
| Endpoint | Droits et particularités |
| --- | --- |
| `POST /session/login` `{login, password}` (JSON) | Site : pose les cookies de session et « se souvenir de moi », renvoie `user {id, login, roles}`, sans jeton. Refus : 401 `{code, message}`, comme `/login` |
| `POST /session/logout` | Site : détruit la session, efface les cookies, 204 |
| `POST /login` `{login, password}` | Extension : renvoie `token`, `refresh_token`, `user {id, login, roles}` |
| `POST /token/refresh` `{refresh_token}` | Nouveau `token` et nouveau `refresh_token` ; l'ancien n'est plus valable |
| `GET /me` | Connecté : `id`, `email`, `username`, `roles`, `total` (taille de la bibliothèque) |
| `/users` | Liste : admin (filtres `id`, `login`, `email`, `roles`, tri `order[…]`). Détail : connecté (`login`, `role`, `created` ; le reste au propriétaire et à l'admin). `POST` = inscription. `PATCH`, `DELETE` : admin ou soi-même. Le client écrit le mot de passe dans `plainPassword` (non enregistré, haché dans `password` par `UserProcessor`), jamais dans `password` |
| `POST /users/verify`, `/users/resend-verification` | Validation de l'email : `verify` reçoit les paramètres du lien dans l'URL, sans corps, et répond 204 sans contenu (lien invalide ou d'une ancienne adresse : 404, expiré : 400 ; réutilisable jusqu'à son échéance). `resend-verification` répond pareil (204 sans contenu) pour toute adresse, mais n'envoie un lien qu'à un compte non vérifié |
| `POST /users/forgot-password`, `/users/reset-password` | Mot de passe oublié, 204 sans contenu : même réponse pour une adresse inconnue ou une demande trop rapprochée (moins de 20 min), sans email. Un lien inconnu : 404, expiré : 400. Un changement de mot de passe (par le lien ou `PATCH`) ou d'email rend inutilisables tous les liens du compte (`UserProcessor`) ; un nouveau mot de passe coupe aussi toutes ses sessions |
| `/webtoons` | `GET` d'un webtoon : `WEBTOON_VIEW`. `POST` : connecté. `PATCH`, `DELETE` : `WEBTOON_EDIT`. `creator` (auteur du `POST`) et `image` (seulement via `/cover`) ne sont pas modifiables par le client ; `title` : un nouveau titre, ou un titre de ce webtoon (sinon 403) |
| `POST /webtoons/{id}/cover` | Opération de `Webtoon` : webtoon lu par API Platform (404), `WEBTOON_EDIT` (403). Multipart `file` (groupe `webtoon:cover`), JPEG ≤ 1 Mo (422), nom unique à chaque envoi. Réponse 200 : `image` seulement (groupe `webtoon:cover:read`, plus les clés JSON-LD) |
| `/webtoon_titles` | Liste : MODO (filtres `id`, `title`, `webtoon`). Le reste suit les droits du webtoon du titre |
| `/webtoon_users` (sans `PUT`) | Liste : MODO (filtres `reader`, `webtoon`). Détail : le lecteur ou MODO. `PATCH`, `DELETE` : le lecteur. `POST` : `WEBTOON_VIEW` sur le webtoon. `reader` et `webtoon` sont fixés à la création. Un suivi vide est refusé (422) : le front le supprime |

Filtres de relation (`reader`, `webtoon` de `/webtoon_users` et `/webtoon_titles`, `IriFilter`) : seule une IRI est acceptée (`/users/12`) ; un id seul, une valeur vide ou un texte ne trouvent rien, alors que les autres filtres ignorent une valeur vide.

## Listing `GET /webtoons`
Lu par `WebtoonProvider`, et non par les filtres d'API Platform (`order[…]` y est ignoré). Les paramètres sont déclarés sur l'opération `GetCollection` de `Webtoon` (`parameters`, avec leurs valeurs permises, par défaut et leur description OpenAPI) : une valeur invalide donne 422, et le provider lit les valeurs validées.
- **`mode`** (obligatoire) : `bibliotheque` (suivis avec un état, un chapitre non nul ou une note, et dépubliés créés par l'utilisateur), `catalogue` et `search` (publiés), `ext` (comme `bibliotheque`, pour l'extension), `admin` (tous, MODO seulement : 403 sinon). Un visiteur non connecté reçoit une liste vide (403 pour `admin`).
- **Filtres** : `title` (titre principal ou secondaire), `status[]` et `exclude_status[]` (état du suivi), `statusWebtoon` (`completed` ou `ongoing`), `id`, et en mode admin `publish=false`. Un `id` ou un `title` vide est ignoré.
- **Tri** : `sortBy` = `added` (défaut), `title`, `rating`, `user_rating`, `user_updated` (bibliothèque et extension : dernière modification du suivi, ou du webtoon sans date de suivi ; ailleurs, comme `added`), `id`, `status`, `publish`, `updated` ; `sortOrder` = `asc`, `desc`, `ASC` ou `DESC` (`desc` par défaut). Ex aequo rangés par `id`, pour une pagination stable.
- **Pagination** : par API Platform (service `Pagination`) : `page` (400 si inférieure à 1 ou non numérique), `itemsPerPage` (20 par défaut, 30 au plus ; 400 si négatif), `pagination=false` (l'extension lit toute la bibliothèque d'un coup ; accepté dans tous les modes, il lève le plafond de 30). Chaque webtoon porte `userProgress`, le suivi de l'utilisateur courant.
- **Cache Redis à tags** : ids et total seulement, 10 jours ; `webtoons_list` (écriture sur un webtoon ou un titre, ou d'un suivi qui change la note) et `user_{id}` (écriture d'un suivi), vidés après le flush.

## Tests
PHPUnit, `composer test` : recrée la base `dramatoons_test`, applique les migrations, prépare les clés JWT de test, vide les couvertures et le cache Redis de test (ses clés contiennent des ids que la base recréée réutilise), puis lance PHPUnit.
- `tests/Api/` : vraies requêtes HTTP, un fichier par sujet des règles métier (`Webtoon/`, `Utilisateur/`) et `FiltresTest.php`, chaque test décrit en français par `#[TestDox]`. Ils héritent de `tests/Api/ApiTestCase.php` : `client($utilisateur)` (avec son JWT, `null` : non connecté), `post()`, `patch()`, `listing()`, `connexion()`, `jetonDuMail()`, `lienDeVerification()`, `verifier()`, `reponseComparable()`.
- `tests/Api/Utilisateur/SessionSiteTest.php` : la session du site, avec un client par navigateur (`createClient()` garde ses cookies). Les assertions de Symfony (`assertResponse…()`) lisent le dernier client créé : avec plusieurs clients, vérifier la réponse elle-même. Un client neuf garde en mémoire le compte lu par Foundry avant un changement fait par un autre client : `me()` arrête son noyau avant de lire `/me`.
- `tests/Factory/` : factories Foundry ; chaque test crée ses données (`WebtoonFactory::new()->publie()->create()`, `UserFactory::new()->moderateur()->create()`…), sans `app:test-data` ; `avecMotDePasse()` pour un compte qui se connecte par `/login`. La base est remise à vide après chaque test (DAMA).
- Les mails envoyés se vérifient avec les assertions mailer de Symfony (`assertEmailCount()`, `getMailerMessage()`), `jetonDuMail()` pour le lien de mot de passe oublié, ou `lienDeVerification()` pour celui de vérification de l'email (que `verifier()` envoie à l'API comme le front).
- Un écart connu entre une règle et le code n'est pas supprimé : le test appelle `markTestIncomplete()` avec l'écart et son ticket.

## Git
Workflow : skill `workflow-github`. `.env.local` et `config/jwt/*.pem` ne sont pas versionnés.
