<?php

namespace App\Dto;

use App\Security\HacheurMotDePasse;
use App\Validator\NouveauMotDePasse;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class MotDePasseFuiteInput
{
    #[Groups(['user:mot_de_passe_fuite'])]
    #[Assert\NotBlank(message: 'Le login est obligatoire.')]
    public ?string $login = null;

    #[Groups(['user:mot_de_passe_fuite'])]
    #[Assert\NotBlank(message: 'Le mot de passe actuel est obligatoire.')]
    public ?string $currentPassword = null;

    #[Groups(['user:mot_de_passe_fuite'])]
    #[Assert\NotBlank(message: 'Le mot de passe est obligatoire.')]
    #[NouveauMotDePasse]
    public ?string $password = null {
        set(#[\SensitiveParameter] ?string $value) => null === $value ? null : HacheurMotDePasse::normaliser($value);
    }
}
