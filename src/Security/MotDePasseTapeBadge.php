<?php

namespace App\Security;

use Symfony\Component\Security\Http\Authenticator\Passport\Badge\BadgeInterface;

/**
 * Le mot de passe tapé à la connexion, gardé jusqu'à la vérification des fuites : PasswordCredentials l'efface dès que
 * les identifiants sont vérifiés.
 */
final class MotDePasseTapeBadge implements BadgeInterface
{
    public function __construct(
        #[\SensitiveParameter] private ?string $motDePasse,
    ) {}

    public function lireEtEffacer(): ?string
    {
        $motDePasse = $this->motDePasse;
        $this->motDePasse = null;

        return $motDePasse;
    }

    public function isResolved(): bool
    {
        return true;
    }
}
