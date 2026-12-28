<?php

namespace App\EventListener;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionMechanism;
use Sentry\SentryBundle\Sentry;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Envoie au suivi des erreurs celle d'une requête dont la réponse est une erreur du serveur.
 */
final class ErreurServeurListener
{
    /** @var \WeakMap<Request, \Throwable> */
    private \WeakMap $erreurs;

    public function __construct(private readonly Sentry $sentry)
    {
        $this->erreurs = new \WeakMap();
    }

    // Avant le pare-feu et API Platform, qui peuvent la remplacer
    #[AsEventListener(priority: 128)]
    public function noter(ExceptionEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->erreurs[$event->getRequest()] = $event->getThrowable();
        }
    }

    #[AsEventListener]
    public function envoyer(ResponseEvent $event): void
    {
        $erreur = $this->erreurs[$event->getRequest()] ?? null;
        if (null === $erreur || !$event->isMainRequest() || $event->getResponse()->getStatusCode() < 500) {
            return;
        }

        $this->sentry->captureEvent(Event::createEvent(), EventHint::fromArray([
            'exception' => $erreur,
            'mechanism' => new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, false),
        ]));
    }
}
