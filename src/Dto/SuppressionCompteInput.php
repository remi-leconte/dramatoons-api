<?php

namespace App\Dto;

use App\Validator\MotDePasseActuel;
use Symfony\Component\Serializer\Attribute\Groups;

final class SuppressionCompteInput
{
    #[Groups(['user:suppression'])]
    #[MotDePasseActuel]
    public ?string $currentPassword = null;
}
