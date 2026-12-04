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

        // Même réponse pour un email inconnu ou déjà vérifié : elle ne doit pas révéler qu'une adresse a un compte
        if ($user && !$user->isVerified()) {
            $this->userMailer->sendVerificationEmail($user);
        }

        return null;
    }
}
