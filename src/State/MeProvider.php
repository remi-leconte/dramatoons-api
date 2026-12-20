<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Me;
use App\Entity\User;
use App\Repository\WebtoonRepository;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<Me>
 */
final class MeProvider implements ProviderInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly WebtoonRepository $webtoonRepository
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?Me
    {
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            return null;
        }

        return new Me(
            id: (int) $user->getId(),
            email: (string) $user->getEmail(),
            total: $this->webtoonRepository->countLibrary($user),
            username: $user->getUserIdentifier(),
            roles: array_values($user->getRoles()),
            verified: true === $user->isVerified(),
        );
    }
}
