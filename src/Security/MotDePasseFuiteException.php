<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

final class MotDePasseFuiteException extends CustomUserMessageAuthenticationException
{
    public function __construct()
    {
        parent::__construct('Votre mot de passe figure dans une fuite de données connue. Connectez-vous sur le site pour en choisir un nouveau.');
    }
}
