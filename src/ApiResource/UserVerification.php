<?php

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\ExpiredSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

#[ApiResource]
#[Post(
    uriTemplate: '/users/verify',
    name: self::ROUTE,
    processor: UserVerification::class,
    input: false,
    // Appel anonyme avec un lien réutilisable : la réponse ne dit rien du compte
    output: false,
    openapi: new \ApiPlatform\OpenApi\Model\Operation(
        tags: ['User'],
        summary: 'Valide l\'email d\'un utilisateur via le lien signé reçu par mail',
        description: 'Reçoit, en paramètres de l\'URL, ceux du lien du mail (expires, id, signature, token), sans corps. Réponse : 204, sans contenu. Erreurs : 404 si le lien est invalide ou ne correspond plus à l\'email du compte, 400 s\'il a expiré.'
    )
)]
final class UserVerification implements ProcessorInterface
{
    public const ROUTE = 'verification_email';

    public function __construct(
        private ?RequestStack $requestStack = null,
        private ?UserRepository $userRepository = null,
        private ?VerifyEmailHelperInterface $verifyEmailHelper = null,
        private ?EntityManagerInterface $entityManager = null
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $request = $this->requestStack->getCurrentRequest();
        // Limite acceptée : un id qui n'est pas un entier (lien modifié à la main) est refusé en 400 par getInt(), et non
        // en 404 comme un autre lien invalide
        $user = $this->userRepository->find($request->query->getInt('id'));

        if (!$user) {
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
