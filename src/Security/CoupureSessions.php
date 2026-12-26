<?php

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RevokeRefreshTokenManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Symfony ferme une session dont le compte a changé (User::isEqualTo()), sauf celle qui fait le changement : elle
 * enregistre le compte déjà modifié. Elle est fermée en fin de requête, pour que la réponse garde ses droits.
 */
final class CoupureSessions
{
    private const ATTRIBUT = '_couper_session';

    public function __construct(
        private readonly RevokeRefreshTokenManagerInterface $refreshTokenManager,
        private readonly RequestStack $requestStack,
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function couperToutes(User $user): void
    {
        $this->couperExtension($user);
        $this->couperSite($user);
    }

    // Les sessions de l'extension sont enregistrées sous le login (getUserIdentifier()), pas sous l'id du compte
    public function couperExtension(User $user): void
    {
        $this->refreshTokenManager->revokeAllForUser($user);
    }

    public function couperSite(User $user): void
    {
        $user->setRememberToken(bin2hex(random_bytes(32)));
        $this->entityManager->flush();
        $this->couperSessionCourante($user);
    }

    public function couperSessionCourante(User $user): void
    {
        $courant = $this->security->getUser();
        if ($courant instanceof User && $courant->getId() === $user->getId()) {
            $this->requestStack->getMainRequest()?->attributes->set(self::ATTRIBUT, true);
        }
    }

    // Avant l'enregistrement de la session et l'écriture du cookie « se souvenir de moi » (priorité 0)
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: 10)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        // Un refus n'a rien changé, la suppression du compte comprise ; panne après l'enregistrement : limite acceptée
        if (!$event->isMainRequest() || !$event->getRequest()->attributes->getBoolean(self::ATTRIBUT) || !$event->getResponse()->isSuccessful()) {
            return;
        }

        // Pare-feu de l'extension, sans session
        if (false !== $this->security->getFirewallConfig($event->getRequest())?->isStateless()) {
            return;
        }

        $this->security->logout(false);
    }
}
