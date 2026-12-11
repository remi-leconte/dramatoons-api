<?php

namespace App\EventListener;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * SameSite=Strict laisse passer les cookies du site depuis tout sous-domaine de dramatoons.ovh (la recette comprise),
 * et le CORS n'arrête pas un formulaire multipart, envoyé sans requête préalable. Le contrôle d'origine de Symfony
 * (SameOriginCsrfTokenManager) exige que la page soit sur l'origine même de l'API, ce qui n'est pas le cas du site.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 9)] // Avant le pare-feu (8), donc avant la connexion
final class OrigineListener
{
    public function __construct(
        private readonly Security $security,
        #[Autowire(env: 'CORS_ALLOW_ORIGIN')]
        private readonly string $originesAutorisees,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethodSafe() || 'main' !== $this->security->getFirewallConfig($request)?->getContext()) {
            return;
        }

        // Un navigateur envoie toujours Origin sur une requête qui modifie ; sans navigateur, pas de cookie à détourner
        $origine = $request->headers->get('Origin');
        if (null !== $origine && 1 !== preg_match('{'.$this->originesAutorisees.'}', $origine)) {
            throw new AccessDeniedHttpException('Origine non autorisée.');
        }
    }
}
