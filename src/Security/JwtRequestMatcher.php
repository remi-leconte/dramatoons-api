<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

final class JwtRequestMatcher implements RequestMatcherInterface
{
    public function matches(Request $request): bool
    {
        if (\in_array($request->getPathInfo(), ['/login', '/token/refresh'], true)) {
            return true;
        }

        // Connexion et déconnexion du site, même envoyées avec un jeton : le pare-feu de l'extension n'a pas de déconnexion
        if (str_starts_with($request->getPathInfo(), '/session/')) {
            return false;
        }

        return str_starts_with((string) $request->headers->get('Authorization'), 'Bearer ');
    }
}
