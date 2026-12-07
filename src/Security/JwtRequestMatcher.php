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

        return str_starts_with((string) $request->headers->get('Authorization'), 'Bearer ');
    }
}
