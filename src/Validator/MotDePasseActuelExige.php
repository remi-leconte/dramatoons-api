<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Sur un compte : le mot de passe actuel est exigé du propriétaire qui change son mot de passe ou son email.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class MotDePasseActuelExige extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
