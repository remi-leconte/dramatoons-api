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
        $user = $this->userRepository->findOneBy(['email' => $data->email]);

        // Même réponse pour un email inconnu ou déjà vérifié : elle ne doit pas révéler qu'une adresse a un compte.
        // Un compte qui attend une autre adresse ne reçoit son lien qu'à celle-ci
        if ($user && !$user->isVerified() && null === $user->getPendingEmail()) {
            $this->userMailer->sendVerificationEmail($user);
        }

        // Une adresse déjà celle d'un autre compte ne reçoit jamais de lien pour un compte qui n'est pas le sien (fiche 0015)
        if (null === $user) {
            foreach ($this->userRepository->findBy(['pendingEmail' => $data->email]) as $enAttente) {
                $this->userMailer->sendVerificationEmail($enAttente);
            }
        }

        return null;
    }
}
