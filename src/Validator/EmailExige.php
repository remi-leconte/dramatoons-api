<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Sur un compte : l'email est exigé, sauf s'il est déjà absent.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class EmailExige extends Constraint
{
    public string $message = "L'email est obligatoire.";

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
