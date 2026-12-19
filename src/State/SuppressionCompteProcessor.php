<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Repository\UserRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Suppression de son propre compte, une fois le mot de passe actuel vérifié : la même que celle de DELETE.
 */
final class SuppressionCompteProcessor implements ProcessorInterface
{
    public function __construct(
        private UserDeleteProcessor $userDeleteProcessor,
        private UserRepository $userRepository
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        // $data est le SuppressionCompteInput reçu, mot de passe déjà vérifié : le compte se relit, géré par Doctrine, pour être supprimé
        $compte = $this->userRepository->find($uriVariables['id']) ?? throw new NotFoundHttpException();

        return $this->userDeleteProcessor->process($compte, $operation, $uriVariables, $context);
    }
}
