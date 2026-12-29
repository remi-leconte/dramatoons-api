<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Dto\MotDePasseFuiteInput;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Security\CoupureSessions;
use App\Security\LimiteurConnexion;
use App\Service\UserMailer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Nouveau mot de passe imposé à la connexion quand l'actuel a fuité (MotDePasseFuiteListener) : sans session, le login
 * et le mot de passe actuel sont vérifiés ici, avec le limiteur de la connexion.
 *
 * @implements ProcessorInterface<MotDePasseFuiteInput, null>
 */
final class MotDePasseFuiteProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EntityManagerInterface $entityManager,
        private readonly ResetPasswordRequestRepository $resetPasswordRequestRepository,
        private readonly CoupureSessions $coupureSessions,
        #[Autowire(service: 'app.limiteur_connexion')]
        private readonly LimiteurConnexion $limiteurConnexion,
        private readonly RateLimiterFactoryInterface $modificationsCompteLimiter,
        private readonly RequestStack $requestStack,
        private readonly UserMailer $userMailer,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $requete = $this->requestStack->getMainRequest()?->duplicate() ?? throw new \LogicException('Aucune requête en cours.');
        $requete->attributes->set(SecurityRequestAttributes::LAST_USERNAME, (string) $data->login);

        // Compté avant la vérification, comme à la connexion : des essais simultanés comptent tous
        $limite = $this->limiteurConnexion->consume($requete);
        if (!$limite->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limite->getRetryAfter()->getTimestamp() - time()), 'Trop de tentatives de connexion. Réessayez plus tard.');
        }

        $user = $this->userRepository->findOneBy(['login' => (string) $data->login]);
        if (null === $user || !$this->passwordHasher->isPasswordValid($user, (string) $data->currentPassword)) {
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Identifiants incorrects.');
        }
        if (!$user->isPublish()) {
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Votre compte a été désactivé.');
        }

        // Comparé au hash, pas à la base des fuites : refusé même quand celle-ci ne répond pas
        if ($this->passwordHasher->isPasswordValid($user, (string) $data->password)) {
            throw new ValidationException(new ConstraintViolationList([
                new ConstraintViolation('Choisissez un mot de passe différent de l\'actuel.', null, [], $data, 'password', $data->password),
            ]));
        }

        $modifications = $this->modificationsCompteLimiter->create((string) $user->getId())->consume();
        if (!$modifications->isAccepted()) {
            // Le mot de passe actuel est juste : insister après ce refus ne doit pas bloquer la connexion
            $this->limiteurConnexion->reset($requete);
            throw new TropDeModificationsException($modifications);
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, (string) $data->password));
        // Comme depuis le profil : une adresse demandée par quelqu'un qui aurait eu accès au compte ne doit plus se valider
        $user->setPendingEmail(null);
        $this->entityManager->flush();

        $this->resetPasswordRequestRepository->removeRequests($user);
        $this->coupureSessions->couperToutes($user);
        $this->limiteurConnexion->reset($requete);
        // UserMailer refuse un compte sans adresse, qui passe par ici mais jamais par le lien de mot de passe oublié
        if (null !== $user->getEmail()) {
            $this->userMailer->sendAlerteMotDePasse($user);
        }

        return null;
    }
}
