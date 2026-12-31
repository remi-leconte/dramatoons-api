<?php

namespace App\Dto;

use App\Entity\User;
use App\Security\HacheurMotDePasse;
use App\Validator\AdresseEmail;
use App\Validator\GroupesValidationCompte;
use App\Validator\InchangeableSurSonCompte;
use App\Validator\MotDePasseActuelExige;
use App\Validator\NomUtilisateur;
use App\Validator\NouveauMotDePasse;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Le compte modifié est souvent celui de la session, que Symfony y enregistre même après un refus : la requête s'écrit
 * ici, et le compte ne change qu'une fois la modification acceptée.
 */
#[Assert\GroupSequenceProvider(provider: GroupesValidationCompte::class)]
#[MotDePasseActuelExige]
#[UniqueEntity(fields: ['email'], message: 'Cette adresse email est déjà utilisée.', entityClass: User::class, identifierFieldNames: ['id'], groups: [GroupesValidationCompte::ADRESSE_UNIQUE])]
#[UniqueEntity(fields: ['login'], message: 'Ce nom d\'utilisateur est déjà utilisé.', entityClass: User::class, identifierFieldNames: ['id'])]
final class ModificationCompteInput
{
    public readonly int $id;

    #[Groups(['user:patch:owner', 'user:patch:admin'])]
    #[NomUtilisateur]
    public ?string $login;

    #[Groups(['user:patch:owner', 'user:patch:admin'])]
    #[AdresseEmail]
    public ?string $email {
        set => User::adresseOuNull($value);
    }

    // mixed : une valeur qui n'est pas une liste reçoit le message des contraintes, pas une erreur de type
    #[Groups(['user:patch:admin'])]
    #[Assert\Sequentially([
        new Assert\NotNull(message: 'Les rôles doivent être une liste.'),
        new Assert\Type(type: 'list', message: 'Les rôles doivent être une liste.'),
        new Assert\Count(exactly: 1, exactMessage: 'Un utilisateur a un seul rôle.'),
        new Assert\All([new Assert\NotNull(message: "Ce rôle n'existe pas."), new Assert\Choice(choices: ['ROLE_USER', 'ROLE_MODO', 'ROLE_ADMIN'], message: "Ce rôle n'existe pas.")]),
        new InchangeableSurSonCompte('roles', 'Vous ne pouvez pas changer votre propre rôle.'),
    ])]
    public mixed $roles;

    #[Groups(['user:patch:admin'])]
    #[InchangeableSurSonCompte('publish', 'Vous ne pouvez pas désactiver votre propre compte.')]
    public bool $publish;

    #[Groups(['user:patch:owner'])]
    #[Assert\NotBlank(message: 'Le mot de passe est obligatoire.', allowNull: true)]
    #[NouveauMotDePasse]
    public ?string $plainPassword = null {
        set(#[\SensitiveParameter] ?string $value) => null === $value ? null : HacheurMotDePasse::normaliser($value);
    }

    /** Exigé pour changer de mot de passe, d'email ou de login (MotDePasseActuelExige). */
    #[Groups(['user:patch:owner'])]
    public ?string $currentPassword = null;

    /** Rempli avec les valeurs du compte : un champ absent de la requête garde la sienne. */
    public function __construct(User $compte)
    {
        $this->id = (int) $compte->getId();
        $this->login = $compte->getLogin();
        $this->email = $compte->getEmail();
        $this->roles = [$compte->getRole()];
        $this->publish = (bool) $compte->isPublish();
    }
}
