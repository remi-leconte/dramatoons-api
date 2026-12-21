<?php

namespace App\Dto;

use App\Security\HacheurMotDePasse;
use App\Validator\NouveauMotDePasse;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class ResetPasswordInput
{
    #[Groups(['user:reset_password'])]
    #[Assert\NotBlank(message: 'Le token est obligatoire.')]
    public ?string $token = null;

    #[Groups(['user:reset_password'])]
    #[Assert\NotBlank(message: 'Le mot de passe est obligatoire.')]
    #[NouveauMotDePasse]
    public ?string $password = null {
        set(#[\SensitiveParameter] ?string $value) => null === $value ? null : HacheurMotDePasse::normaliser($value);
    }
}
