<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\UserMailer;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProcessorInterface<null, null>
 */
final class ResendVerificationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserMailer $userMailer,
        private readonly Security $security
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $utilisateur = $this->security->getUser();
        \assert($utilisateur instanceof User);
        $adresse = $utilisateur->getPendingEmail();

        if (null === $adresse) {
            return null;
        }

        // Une adresse déjà celle d'un autre compte ne reçoit jamais de lien pour celui-ci (fiche 0015)
        if (null !== $this->userRepository->findOneBy(['email' => $adresse])) {
            $this->userMailer->limiterLienValidation($utilisateur);
        } else {
            $this->userMailer->sendVerificationEmail($utilisateur);
        }

        return null;
    }
}
