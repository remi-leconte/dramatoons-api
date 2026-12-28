---
paths:
  - "tests/**"
  - "phpunit.dist.xml"
---
# Tests

- `tests/Api/` : vraies requêtes HTTP, un fichier par sujet, dans le dossier des règles métier dont il relève (`Webtoon/`, `Utilisateur/`), ou à la racine quand il en concerne plusieurs ou aucun (par exemple `FiltresTest.php`), chaque test décrit en français par `#[TestDox]`. Ils héritent de `tests/Api/ApiTestCase.php` : `client($utilisateur)` (avec son JWT, `null` : non connecté), `post()`, `patch()`, `listing()`, `connexion()`, `reponseComparable()` ; mails : `.claude/rules/mails-taches.md`.
- `tests/Factory/` : factories Foundry ; chaque test crée ses données (`WebtoonFactory::new()->publie()->create()`, `UserFactory::new()->moderateur()->create()`…), sans `app:test-data` ; `avecMotDePasse()` pour un compte qui se connecte par `/login`. La base est remise à vide après chaque test (DAMA).
- La base des fuites n'est jamais appelée : `tests/BaseDesFuitesSimulee.php` (`mock_response_factory` en test) répond qu'aucun mot de passe n'a fuité, sauf ceux de `fuite()`, et simule une panne (`panne()`) ; `ApiTestCase` la remet à zéro avant chaque test.
- Un écart connu entre une règle et le code n'est pas supprimé : le test appelle `markTestIncomplete()` avec l'écart et son ticket.
