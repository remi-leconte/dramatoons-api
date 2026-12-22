<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Dto\ResendVerificationInput;
use App\Repository\UserRepository;
use App\Service\UserMailer;

/**
 * @implements ProcessorInterface<ResendVerificationInput, null>
 */
final class ResendVerificationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserMailer $userMailer
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        // Même réponse dans tous les cas : elle ne doit pas révéler qu'une adresse a un compte. Une adresse déjà celle d'un
        // compte ne reçoit jamais de lien pour un autre compte (fiche 0015)
        if (null === $this->userRepository->findOneBy(['email' => $data->email])) {
            foreach ($this->userRepository->findBy(['pendingEmail' => $data->email]) as $enAttente) {
                $this->userMailer->sendVerificationEmail($enAttente);
            }
        }

        return null;
    }
}
