<?php

namespace App\Dto;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class ResetPasswordInput
{
    #[Groups(['user:reset_password'])]
    #[Assert\NotBlank(message: 'Le token est obligatoire.')]
    public ?string $token = null;

    #[Groups(['user:reset_password'])]
    #[Assert\NotBlank(message: 'Le mot de passe est obligatoire.')]
    #[Assert\Length(min: 6, minMessage: 'Le mot de passe doit faire au moins {{ limit }} caractères.')]
    public ?string $password = null;
}
