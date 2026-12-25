---
paths:
  - "src/Entity/User.php"
  - "src/Validator/**"
  - "src/Dto/ModificationCompteInput.php"
  - "src/Dto/ResetPasswordInput.php"
  - "src/Dto/MotDePasseFuiteInput.php"
  - "src/Dto/SuppressionCompteInput.php"
  - "src/EventListener/MotDePasseFuiteListener.php"
  - "config/packages/framework.yaml"
  - "tests/Api/Utilisateur/ReglesMotDePasseTest.php"
  - "tests/Api/Utilisateur/MotDePasseActuelTest.php"
  - "tests/Api/Utilisateur/MotDePasseAccentsTest.php"
  - "tests/Api/Utilisateur/MotDePasseOublieTest.php"
  - "tests/Api/Utilisateur/AdresseDejaUtiliseeTest.php"
  - "tests/Api/Utilisateur/NomUtilisateurTest.php"
---
# Validation d'un compte

- `src/Validator/` : `NouveauMotDePasse`, les règles d'un mot de passe choisi (règle « compte » 9), sur `plainPassword` de `User` et de `ModificationCompteInput`, `ResetPasswordInput` et `MotDePasseFuiteInput` : longueur, puis `MotDePasseNonFuite`, la contrainte `NotCompromisedPassword` de Symfony interrogée par le client HTTP `base_des_fuites.client` (délais dans `framework.yaml`), qui accepte sans vérifier quand la base ne répond pas et le note dans le canal `securite`. `MotDePasseActuel` : `UserPassword` de Symfony, dont chaque essai compte dans le limiteur de la connexion (`.claude/rules/sessions.md`) ; `MotDePasseActuelExige`, sur `ModificationCompteInput`, l'applique à `currentPassword` quand le propriétaire change son mot de passe, son email ou son login.
- `GroupesValidationCompte` (`GroupSequenceProvider` de `User`, pour l'inscription, et de `ModificationCompteInput`, pas le générateur de groupes d'API Platform, qui fait répondre 400 au lieu de 422 à un champ du mauvais type) : `UniqueEntity` sur `email` ne s'applique qu'à `ADMIN_EMAIL_VALIDE`.
- Avec cette séquence, le groupe en cours n'est plus `Default` mais le nom de la classe validée (`User`, `ModificationCompteInput`). Un validateur qui valide une contrainte dans son contexte (`inContext()`) précise le groupe `'Default'`, comme `MotDePasseActuelExigeValidator` : sans groupe, la contrainte, qui n'a que `Default`, n'est pas validée, sans erreur.
- Règle du login (`NomUtilisateur`, sur `User` et `ModificationCompteInput`) : `User::DELETED_USER_LOGIN` ne la suit pas. `app:create-deleted-user` l'enregistre sans validation ; un `PATCH` de ce compte est refusé (422 sur `login`), limite acceptée de workspace#214.
