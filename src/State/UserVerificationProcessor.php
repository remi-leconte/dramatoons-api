<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Service\UserMailer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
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

    private const ADRESSE_PRISE = 'Cette adresse email est déjà utilisée par un autre compte.';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly UserRepository $userRepository,
        private readonly VerifyEmailHelperInterface $verifyEmailHelper,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserMailer $userMailer,
        private readonly ResetPasswordRequestRepository $resetPasswordRequestRepository
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $request = $this->requeteSignee($this->requestStack->getCurrentRequest());
        // Limite acceptée : un id qui n'est pas un entier (lien modifié à la main) est refusé en 400 par getInt(), et non
        // en 404 comme un autre lien invalide
        $user = $this->userRepository->find($request->query->getInt('id'));

        // Sans adresse, aucun lien n'est valable : celui envoyé à l'adresse retirée non plus
        if (!$user || (null === $user->getEmail() && null === $user->getPendingEmail())) {
            throw new NotFoundHttpException('Ce lien de vérification est invalide.');
        }

        // Limite acceptée : rien n'est enregistré, donc un lien envoyé à une ancienne adresse redevient valable, jusqu'à
        // son échéance, si le compte reprend cette adresse
        try {
            $this->verifyEmailHelper->validateEmailConfirmationFromRequest($request, (string) $user->getId(), $this->userMailer->adresseAValider($user));
        } catch (ExpiredSignatureException) {
            throw new BadRequestHttpException('Ce lien de vérification a expiré.');
        } catch (VerifyEmailExceptionInterface) {
            throw new NotFoundHttpException('Ce lien de vérification est invalide.');
        }

        $enAttente = $user->getPendingEmail();
        if (null !== $enAttente) {
            $titulaire = $this->userRepository->findOneBy(['email' => $enAttente]);
            if (null !== $titulaire && $titulaire !== $user) {
                throw new ConflictHttpException(self::ADRESSE_PRISE);
            }

            $user->setEmail($enAttente);
            $user->setPendingEmail(null);
        }

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            // Un autre compte a validé la même adresse au même instant
            throw new ConflictHttpException(self::ADRESSE_PRISE, $exception);
        }

        // Comme pour un retrait de l'email : un lien envoyé à l'ancienne adresse ne doit plus permettre de prendre le compte
        if (null !== $enAttente) {
            $this->resetPasswordRequestRepository->removeRequests($user);
        }

        return null;
    }

    /**
     * La signature porte sur l'URL : des paramètres reçus dans le corps y sont remis.
     */
    private function requeteSignee(Request $request): Request
    {
        if ('' === $request->getContent()) {
            return $request;
        }

        return Request::create($request->getUriForPath($request->getPathInfo()), parameters: $request->getPayload()->all());
    }
}
