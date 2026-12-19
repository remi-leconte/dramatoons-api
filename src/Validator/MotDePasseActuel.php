<?php

namespace App\Validator;

use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;

/**
 * UserPassword de Symfony, dont chaque essai compte dans la limite des tentatives de connexion.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class MotDePasseActuel extends UserPassword
{
    public function __construct()
    {
        parent::__construct(message: 'Le mot de passe actuel est incorrect.');
    }

    public function validatedBy(): string
    {
        return MotDePasseActuelValidator::class;
    }
}
