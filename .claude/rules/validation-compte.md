---
paths:
  - "src/Entity/User.php"
  - "src/Validator/**"
  - "tests/Api/Utilisateur/AdresseDejaUtiliseeTest.php"
---
# Validation d'un compte

- `GroupesValidationCompte` (`GroupSequenceProvider` de `User`, pas le générateur de groupes d'API Platform, qui fait répondre 400 au lieu de 422 à un champ du mauvais type) : `UniqueEntity` sur `email` ne s'applique qu'à `ADMIN_EMAIL_VALIDE` ; sur son propre compte, l'email validé se lit dans les données enregistrées (`getOriginalEntityData()`), car le voter verrait déjà l'adresse saisie.
- Avec cette séquence, le groupe en cours pendant la validation d'un `User` n'est plus `Default` mais `User`. Un validateur qui valide une contrainte dans son contexte (`inContext()`) précise le groupe `'Default'`, comme `MotDePasseActuelExigeValidator` : sans groupe, la contrainte, qui n'a que `Default`, n'est pas validée, sans erreur.
