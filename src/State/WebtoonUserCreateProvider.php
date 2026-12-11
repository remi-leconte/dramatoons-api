<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\User;
use App\Entity\WebtoonUser;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Suivi à créer, que API Platform remplit avec le corps de la requête puis valide : le lecteur doit y être avant la
 * validation, pour que la contrainte d'unicité (lecteur, webtoon) le voie.
 *
 * @implements ProviderInterface<WebtoonUser>
 */
final class WebtoonUserCreateProvider implements ProviderInterface
{
    public function __construct(
        private readonly Security $security
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): WebtoonUser
    {
        $suivi = new WebtoonUser();
        $user = $this->security->getUser();

        if ($user instanceof User) {
            $suivi->setReader($user);
        }

        return $suivi;
    }
}
