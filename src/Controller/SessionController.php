<?php

namespace App\Controller;

use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class SessionController
{
    #[Route('/session/login', name: 'session_login', methods: ['POST'])]
    public function login(#[CurrentUser] ?User $user): JsonResponse
    {
        // Corps qui n'est pas du JSON : json_login ne l'a pas lu
        if (null === $user) {
            return new JsonResponse(['code' => 401, 'message' => 'Invalid credentials.'], 401);
        }

        return new JsonResponse(['user' => [
            'id' => $user->getId(),
            'login' => $user->getUserIdentifier(),
            'roles' => $user->getRoles(),
            'verified' => true === $user->isVerified(),
        ]]);
    }

    #[Route('/session/logout', name: 'session_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Intercepté par le logout du pare-feu main.');
    }
}
