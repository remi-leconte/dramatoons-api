---
paths:
  - "tests/**"
  - "phpunit.dist.xml"
  - "src/Command/TestDataCommand.php"
---
# Tests

- `tests/Api/` : vraies requêtes HTTP, sauf pour ce qu'une requête ne permet pas de provoquer ou de vérifier (par exemple la pose d'un verrou) : le test appelle alors directement le service ou la commande ; un fichier par sujet, dans le dossier des règles métier dont il relève (`Webtoon/`, `Utilisateur/`), ou à la racine quand il en concerne plusieurs ou aucun (par exemple `FiltresTest.php`), chaque test décrit en français par `#[TestDox]`. Ils héritent de `tests/Api/ApiTestCase.php` : `client($utilisateur)` (avec son JWT, `null` : non connecté), `post()`, `patch()`, `listing()`, `connexion()`, `reponseComparable()` ; mails : `.claude/rules/mails-taches.md`.
- `tests/Factory/` : factories Foundry ; chaque test crée ses données (`WebtoonFactory::new()->publie()->create()`, `UserFactory::new()->moderateur()->create()`…), sans `app:test-data` ; `avecMotDePasse()` pour un compte qui se connecte par `/login`. La base est remise à vide après chaque test (DAMA).
- La base des fuites n'est jamais appelée : `tests/BaseDesFuitesSimulee.php` (`mock_response_factory` en test) répond qu'aucun mot de passe n'a fuité, sauf ceux de `fuite()`, et simule une panne (`panne()`) ; `ApiTestCase` la remet à zéro avant chaque test.
- Un écart connu entre une règle et le code n'est pas supprimé : le test appelle `markTestIncomplete()` avec l'écart et son ticket.
- Données de test (`app:test-data`, dev uniquement) : comptes `test-…` (admin, modo, créateur, lecteur, inconnu, désactivé, non vérifié, avec une adresse en attente ; mot de passe `test-password`, gardé bien qu'il figure dans la base des fuites, pour tester le changement imposé : la connexion d'un compte `test-…` impose d'en choisir un nouveau sur le site, l'extension la refuse jusque-là, et `app:test-data` lui rend `test-password`) et webtoons `[TEST] …` couvrant chaque cas de publication et de suivi. Elles servent à essayer l'application à la main sur le poste de développement.
