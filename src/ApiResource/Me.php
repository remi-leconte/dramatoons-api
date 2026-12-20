<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\State\MeProvider;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource]
#[Get(
    uriTemplate: '/me',
    // Sans « object », API Platform évalue l'expression avant le provider (étape pre_read) : un visiteur reçoit 401,
    // et non le 404 d'un provider qui ne trouve personne
    security: "is_granted('ROLE_USER')",
    provider: MeProvider::class,
    normalizationContext: ['groups' => ['user:read']],
    openapi: new \ApiPlatform\OpenApi\Model\Operation(
        tags: ['User'],
        summary: 'Récupère les informations de l\'utilisateur connecté.',
        description: 'Renvoie le profil de l\'utilisateur connecté (cookie de session du site ou JWT de l\'extension). Sans adresse, email est absent de la réponse.'
    )
)]
final class Me
{
    public function __construct(
        #[Groups(['user:read'])]
        public readonly int $id,
        #[Groups(['user:read'])]
        public readonly ?string $email,
        #[Groups(['user:read'])]
        public readonly int $total,
        #[Groups(['user:read'])]
        public readonly string $username,
        /** @var list<string> */
        #[Groups(['user:read'])]
        public readonly array $roles,
        #[Groups(['user:read'])]
        public readonly bool $verified,
    ) {}
}
