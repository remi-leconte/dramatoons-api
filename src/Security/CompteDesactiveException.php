<?php

namespace App\Security;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

final class CompteDesactiveException extends CustomUserMessageAccountStatusException
{
    /** Identifiant du refus (champ `type` de la RFC 9457) : le site et l'extension le reconnaissent sans lire le message. */
    public const TYPE = 'compte-desactive';

    public function __construct()
    {
        parent::__construct('Votre compte a été désactivé.');
    }
}
