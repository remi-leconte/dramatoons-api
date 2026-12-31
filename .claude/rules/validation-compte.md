---
paths:
  - "src/Entity/User.php"
  - "src/Validator/**"
  - "src/Dto/ModificationCompteInput.php"
  - "src/Dto/ForgotPasswordInput.php"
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
  - "tests/Api/Utilisateur/AdresseMalEcriteTest.php"
  - "tests/Api/Utilisateur/AdministrationTest.php"
---
# Validation d'un compte

- `src/Validator/` : `NouveauMotDePasse`, les règles d'un mot de passe choisi (règle « compte » 9), sur `plainPassword` de `User` et de `ModificationCompteInput`, `ResetPasswordInput` et `MotDePasseFuiteInput` : longueur, puis `MotDePasseNonFuite`, la contrainte `NotCompromisedPassword` de Symfony interrogée par le client HTTP `base_des_fuites.client` (délais dans `framework.yaml`), qui accepte sans vérifier quand la base ne répond pas et le note dans le canal `securite`. `MotDePasseActuel` : `UserPassword` de Symfony, dont chaque essai compte dans le limiteur de la connexion (`.claude/rules/sessions.md`) ; `MotDePasseActuelExige`, sur `ModificationCompteInput`, l'applique à `currentPassword` quand le propriétaire change son mot de passe, son email ou son login. `InchangeableSurSonCompte`, sur un champ de `ModificationCompteInput`, refuse que le propriétaire le change (`roles`, `publish`) ; sur `roles`, elle est la dernière du `Sequentially` : une valeur invalide garde son seul message.
- `GroupesValidationCompte` (`GroupSequenceProvider` de `User`, pour l'inscription, et de `ModificationCompteInput`) : `UniqueEntity` sur `email` ne s'applique qu'à `ADMIN_EMAIL_VALIDE`.
- Avec cette séquence, le groupe en cours n'est plus `Default` mais le nom de la classe validée (`User`, `ModificationCompteInput`). Un validateur qui valide une contrainte dans son contexte (`inContext()`) précise le groupe `'Default'`, comme `MotDePasseActuelExigeValidator` : sans groupe, la contrainte, qui n'a que `Default`, n'est pas validée, sans erreur.
- Règle du login (`NomUtilisateur`, sur `User` et `ModificationCompteInput`) : `User::DELETED_USER_LOGIN` ne la suit pas. `app:create-deleted-user` l'enregistre sans validation ; un `PATCH` de ce compte est refusé (422 sur `login`), limite acceptée de workspace#214.
- Règle de l'adresse email (`AdresseEmail`) : sur chaque adresse reçue par l'API, jamais la contrainte `Email` de Symfony seule (raison dans `AdresseEmail`). `app:create-admin` enregistre la sienne sans validation. Une adresse en attente posée par cette commande, ou enregistrée avant workspace#281, peut donc ne pas suivre la règle : redemander son lien répond 500, et le compte en sort en enregistrant une autre adresse ou en annulant celle en attente.
