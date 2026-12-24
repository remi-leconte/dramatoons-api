<?php

namespace App\EventListener;

use App\Entity\User;
use App\Security\HacheurMotDePasse;
use App\Security\LimiteurConnexion;
use App\Security\MotDePasseFuiteException;
use App\Security\MotDePasseTapeBadge;
use App\Validator\MotDePasseNonFuite;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Un mot de passe fuité, tapé avec le bon login, arrête la connexion du site (/session/login) et de l'extension
 * (/login) : la norme impose son changement (fiche 0018 du workspace).
 */
final class MotDePasseFuiteListener
{
    public function __construct(
        private readonly ValidatorInterface $validator,
        #[Autowire(service: 'app.limiteur_connexion')]
        private readonly LimiteurConnexion $limiteurConnexion,
        private readonly RequestStack $requestStack,
    ) {}

    // Avant CheckCredentialsListener (priorité 0), qui efface le mot de passe tapé
    #[AsEventListener(priority: 1)]
    public function releverMotDePasse(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        $identifiants = $passport->getBadge(PasswordCredentials::class);
        if ($identifiants instanceof PasswordCredentials && !$identifiants->isResolved()) {
            $passport->addBadge(new MotDePasseTapeBadge($identifiants->getPassword()));
        }
    }

    // Après CheckCredentialsListener : la base des fuites n'est interrogée que pour des identifiants justes
    #[AsEventListener(priority: -1)]
    public function verifierFuite(CheckPassportEvent $event): void
    {
        $badge = $event->getPassport()->getBadge(MotDePasseTapeBadge::class);
        $motDePasse = $badge instanceof MotDePasseTapeBadge ? $badge->lireEtEffacer() : null;
        if (null === $motDePasse) {
            return;
        }

        // Le compte désactivé n'est refusé qu'après cet écouteur (UserChecker::checkPostAuth()) : refus habituel
        $utilisateur = $event->getPassport()->getUser();
        if ($utilisateur instanceof User && !$utilisateur->isPublish()) {
            return;
        }

        // Base indisponible : aucune violation (skipOnError), la connexion se fait
        if (0 === \count($this->validator->validate(HacheurMotDePasse::normaliser($motDePasse), new MotDePasseNonFuite()))) {
            return;
        }

        // Le bon mot de passe : remis à zéro comme après une connexion réussie, sinon le changement imposé qui suit
        // pourrait être bloqué par les fautes de frappe d'avant
        $requete = $this->requestStack->getMainRequest();
        if (null !== $requete) {
            $this->limiteurConnexion->reset($requete);
        }

        throw new MotDePasseFuiteException();
    }

    // 403 et non le 401 de Lexik, même corps {code, message} que les autres refus, plus le type que lit le site
    #[AsEventListener(event: Events::AUTHENTICATION_FAILURE)]
    public function repondre(AuthenticationFailureEvent $event): void
    {
        $exception = $event->getException();
        if (!$exception instanceof MotDePasseFuiteException) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'code' => Response::HTTP_FORBIDDEN,
            'message' => $exception->getMessageKey(),
            'type' => MotDePasseFuiteException::TYPE,
        ], Response::HTTP_FORBIDDEN));
    }
}
