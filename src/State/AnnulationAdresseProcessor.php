<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @implements ProcessorInterface<User, null>
 */
final class AnnulationAdresseProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        // Le lien signé porte sur l'adresse en attente : la vider le rend inutilisable
        $data->setPendingEmail(null);
        $this->entityManager->flush();

        return null;
    }
}
