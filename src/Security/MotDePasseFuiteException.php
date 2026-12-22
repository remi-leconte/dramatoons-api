<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

final class MotDePasseFuiteException extends CustomUserMessageAuthenticationException
{
    /** Identifiant du refus (champ `type` de la RFC 9457) : le site ne peut pas se fier au seul 403, que renvoie aussi OrigineListener. */
    public const TYPE = 'mot-de-passe-fuite';

    public function __construct()
    {
        parent::__construct('Votre mot de passe figure dans une fuite de données connue. Connectez-vous sur le site pour en choisir un nouveau.');
    }
}
