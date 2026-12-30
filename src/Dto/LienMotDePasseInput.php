<?php

namespace App\Dto;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class LienMotDePasseInput
{
    #[Groups(['user:lien_mot_de_passe'])]
    #[Assert\NotBlank(message: 'Le token est obligatoire.')]
    public ?string $token = null;
}
