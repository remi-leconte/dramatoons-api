<?php

namespace App\EventListener;

use App\Security\CompteDesactiveException;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Response\JWTAuthenticationFailureResponse;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Refus d'un compte désactivé à la connexion (/login et /session/login) : le 401 {code, message} de Lexik, plus le
 * type que lisent le site et l'extension.
 */
#[AsEventListener(event: Events::AUTHENTICATION_FAILURE)]
final class CompteDesactiveListener
{
    public function __invoke(AuthenticationFailureEvent $event): void
    {
        $exception = $event->getException();
        if (!$exception instanceof CompteDesactiveException) {
            return;
        }

        $event->setResponse((new JWTAuthenticationFailureResponse($exception->getMessageKey()))->setData(['type' => CompteDesactiveException::TYPE]));
    }
}
