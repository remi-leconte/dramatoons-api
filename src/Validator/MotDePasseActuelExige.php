<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Sur la modification d'un compte : le mot de passe actuel est exigé du propriétaire qui change son mot de passe, son email ou son login.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class MotDePasseActuelExige extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
