<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\UserMailer;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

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

        // Une adresse déjà celle d'un autre compte ne reçoit jamais de lien pour celui-ci (fiche 0015)
        if (null === $adresse || null !== $this->userRepository->findOneBy(['email' => $adresse])) {
            return null;
        }

        $limite = $this->userMailer->sendVerificationEmail($utilisateur);
        if (!$limite->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limite->getRetryAfter()->getTimestamp() - time()), 'Un lien a déjà été envoyé récemment à cette adresse.');
        }

        return null;
    }
}
