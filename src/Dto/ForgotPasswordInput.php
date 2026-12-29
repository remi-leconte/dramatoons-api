<?php

namespace App\Dto;

use App\Validator\AdresseEmail;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class ForgotPasswordInput
{
    #[Groups(['user:forgot'])]
    #[Assert\NotBlank(message: 'L\'adresse email est obligatoire.')]
    #[AdresseEmail]
    public ?string $email = null;
}
