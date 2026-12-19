<?php

namespace App\Validator;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RateLimiter\RequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Validator\Constraints\UserPasswordValidator;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Validator\Constraint;

/**
 * Sans limite, le profil permettrait d'essayer des mots de passe sans fin depuis une session ouverte : même compteur
 * que la connexion, sous le même login.
 */
final class MotDePasseActuelValidator extends UserPasswordValidator
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        PasswordHasherFactoryInterface $hasherFactory,
        #[Autowire(service: 'app.limiteur_connexion')]
        private readonly RequestRateLimiterInterface $limiteur,
        private readonly RequestStack $requestStack,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct($tokenStorage, $hasherFactory);
    }

    public function validate(mixed $password, Constraint $constraint): void
    {
        $utilisateur = $this->tokenStorage->getToken()?->getUser();
        $requete = $this->requestStack->getMainRequest()?->duplicate();
        // Sans mot de passe, rien n'est essayé : le refus ne compte pas (l'administration n'en envoie jamais)
        if (null === $utilisateur || null === $requete || null === $password || '' === $password) {
            parent::validate($password, $constraint);

            return;
        }

        // Le login enregistré, pas celui que la même requête est peut-être en train de changer
        $login = $this->entityManager->getUnitOfWork()->getOriginalEntityData($utilisateur)['login'] ?? $utilisateur->getUserIdentifier();
        $requete->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $login);

        // Compté avant la vérification, comme à la connexion : des essais simultanés comptent tous
        $limite = $this->limiteur->consume($requete);
        if (!$limite->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limite->getRetryAfter()->getTimestamp() - time()), 'Trop de tentatives. Réessayez dans une minute.');
        }

        $violations = \count($this->context->getViolations());
        parent::validate($password, $constraint);
        if (\count($this->context->getViolations()) === $violations) {
            $this->limiteur->reset($requete);
        }
    }
}
