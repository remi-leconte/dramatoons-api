<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraints\NotCompromisedPassword;

/**
 * NotCompromisedPassword de Symfony, avec son client HTTP à délai court et une trace quand la base ne répond pas.
 */
final class MotDePasseNonFuite extends NotCompromisedPassword
{
    public function __construct()
    {
        parent::__construct(
            message: 'Ce mot de passe figure dans une fuite de données connue : choisissez-en un autre.',
            skipOnError: true,
        );
    }

    public function validatedBy(): string
    {
        return MotDePasseNonFuiteValidator::class;
    }
}
