---
paths:
  - "src/Service/**"
  - "templates/mail/**"
  - "src/Scheduler/**"
  - "src/Entity/ResetPasswordRequest.php"
  - "src/State/ForgotPasswordProcessor.php"
  - "src/State/ResetPasswordProcessor.php"
  - "src/State/ResendVerificationProcessor.php"
  - "src/State/UserVerificationProcessor.php"
  - "src/State/UserProcessor.php"
  - "config/packages/mailer.yaml"
  - "config/packages/messenger.yaml"
  - "config/packages/scheduler.yaml"
  - "config/packages/reset_password.yaml"
  - "config/packages/verify_email.yaml"
  - "tests/Api/Utilisateur/MotDePasseOublieTest.php"
  - "tests/Api/Utilisateur/VerificationEmailTest.php"
  - "tests/Api/Utilisateur/AdresseEnAttenteTest.php"
  - "tests/Api/Utilisateur/NettoyageSessionsTest.php"
---
# Mails, tâches planifiées et Messenger

- `src/Service/UserMailer.php` : mails de vérification et de mot de passe oublié, modèles dans `templates/mail/`, lien vers `FRONTEND_URL` valable 1 h.
  - Vérification : `symfonycasts/verify-email-bundle`, lien signé, sans rien en base. La signature porte sur l'URL de l'API (`/users/verify?expires&id&signature&token`) : le lien du mail mène au front, qui appelle l'API avec les mêmes paramètres.
  - Adresse en attente (`User::pendingEmail`, non unique, lue par le propriétaire et `ADMIN_EMAIL_VALIDE`) : le lien porte sur elle quand le compte en a une, sinon sur `email` (`UserMailer::adresseAValider()`). Validée, elle devient `email` (409 si un autre compte l'a déjà, au même instant compris) et rend inutilisables les liens de mot de passe oublié. Une écriture de `email` la vide (`UserProcessor`). Le renvoi du lien l'envoie à chaque compte qui attend l'adresse demandée, sauf si elle est déjà l'`email` d'un autre compte (fiche 0015 du workspace), et rien à l'email non validé d'un compte qui en attend une autre. Préparation : rien n'écrit encore `pendingEmail`, que la version suivante remplira ; un retour arrière ne perd donc pas ces adresses.
  - Mot de passe oublié : `symfonycasts/reset-password-bundle` (entité `ResetPasswordRequest`, `config/packages/reset_password.yaml` : une demande toutes les 20 min par compte).
- `src/Scheduler/DefaultScheduleProvider.php` : tâches planifiées (Symfony Scheduler), exécutées par le service `worker` : chaque jour à 4 h (UTC), `gesdinet:jwt:clear --direct` supprime les jetons de renouvellement expirés. `config/packages/scheduler.yaml` garde l'état du planning dans le cache Redis (un worker redémarré reprend où il en était) et ne rattrape qu'une fois les passages manqués. Les tests font tourner le planning sur une horloge simulée (`MockClock`) et lancent sa tâche par le bus de Messenger.
- Messenger n'a aucun transport (`messenger.yaml`) : tout message est traité sur-le-champ. Le Mailer (mails de vérification et de mot de passe oublié) et API Platform passent eux aussi par son bus. Un transport ou un routage ajouté (`*`, `SendEmailMessage`, `RunCommandMessage`) doit tenir compte de ces messages : le worker ne consomme que `scheduler_default`, un mail routé ailleurs ne partirait jamais.
