<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\ExpiredSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * @implements ProcessorInterface<null, null>
 */
final class UserVerificationProcessor implements ProcessorInterface
{
    /** Nom de la route de POST /users/verify, sur laquelle porte la signature du lien du mail */
    public const ROUTE = 'verification_email';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly UserRepository $userRepository,
        private readonly VerifyEmailHelperInterface $verifyEmailHelper,
        private readonly EntityManagerInterface $entityManager
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $request = $this->requestStack->getCurrentRequest();
        // Limite acceptée : un id qui n'est pas un entier (lien modifié à la main) est refusé en 400 par getInt(), et non
        // en 404 comme un autre lien invalide
        $user = $this->userRepository->find($request->query->getInt('id'));

        // Sans adresse, aucun lien n'est valable : celui envoyé à l'adresse retirée non plus
        if (!$user || null === $user->getEmail()) {
            throw new NotFoundHttpException('Ce lien de vérification est invalide.');
        }

        // Limite acceptée : rien n'est enregistré, donc un lien envoyé à une ancienne adresse redevient valable, jusqu'à
        // son échéance, si le compte reprend cette adresse
        try {
            $this->verifyEmailHelper->validateEmailConfirmationFromRequest($request, (string) $user->getId(), $user->getEmail());
        } catch (ExpiredSignatureException) {
            throw new BadRequestHttpException('Ce lien de vérification a expiré.');
        } catch (VerifyEmailExceptionInterface) {
            throw new NotFoundHttpException('Ce lien de vérification est invalide.');
        }

        $user->setVerified(true);
        $this->entityManager->flush();

        return null;
    }
}
