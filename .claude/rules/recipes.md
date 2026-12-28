---
paths:
  - "composer.json"
  - "composer.lock"
  - "symfony.lock"
  - "config/bundles.php"
  - "config/packages/**"
  - "config/routes/**"
  - "phpunit.dist.xml"
  - "config/reference.php"
  - "config/schema.json"
---
# Recipes Symfony

- Recipes Symfony : `composer recipes`, puis `composer recipes:update <paquet>` (dépôt sans changement en cours), et chaque modification relue avant d'être gardée. Écartés exprès : `AGENTS.md` et `.symfony.local.yaml` (Symfony CLI, `symfony serve`, `php bin/phpunit` : le projet passe par Docker et `composer test`), et la recipe de `doctrine-migrations-bundle` pour Symfony 8.2, qui déplace les migrations sous `App\Migrations` : la base, qui enregistre chaque migration jouée sous son nom complet, les rejouerait toutes. De la recipe de `symfony/messenger`, seul `messenger.yaml` est gardé, sans `MESSENGER_TRANSPORT_DSN` ni transports d'exemple : ses transports sont écrits dans le fichier : la base de l'API, `in-memory://` en test (voir Messenger, `.claude/rules/mails-taches.md`). De la recipe de `symfony/monolog-bundle`, le gestionnaire `deprecation` de prod est écarté (une dépréciation par requête encombrerait les journaux ; elles se voient en dev et dans les tests), et la configuration de test est remplacée (`CLAUDE.md`, « Journaux »). La recipe de `symfony/security-csrf` est enregistrée dans `symfony.lock` sans son fichier `csrf_protection.yaml` : l'API n'a pas de formulaire, et les requêtes du site sont protégées par `SameSite=Strict` et `OrigineListener` (`CLAUDE.md`). De la recipe de `sentry/sentry-symfony`, `sentry.yaml` est remplacé et le bundle est chargé dans tous les environnements, car `ErreurServeurListener` et `CopieSessionListener` en dépendent ; la variante Monolog qu'elle propose est écartée (elle enverrait aussi les journaux). La recipe de `symfony/phpunit-bridge` est gardée (workspace#200) ; `clock-mock-namespaces` (`phpunit.dist.xml`) y ajoute les espaces de noms du composant RateLimiter, dont les limiteurs lisent `microtime()` sans horloge injectable.
- `config/reference.php` et `config/schema.json` (options des bundles et leur schéma, lu par les éditeurs grâce à la première ligne des fichiers de `config/packages/`) sont régénérés en dev : les commiter avec la mise à jour qui les change.
