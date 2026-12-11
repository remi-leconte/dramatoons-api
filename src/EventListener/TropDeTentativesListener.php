<?php

namespace App\EventListener;

use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Response\JWTAuthenticationFailureResponse;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

/**
 * Le gestionnaire d'échec de Lexik (/login et /session/login) répond 401 à un blocage de login_throttling, dont
 * l'exception n'a pas de code : le site et l'extension le prendraient pour un mauvais mot de passe.
 */
#[AsEventListener(event: Events::AUTHENTICATION_FAILURE)]
final class TropDeTentativesListener
{
    public function __invoke(AuthenticationFailureEvent $event): void
    {
        $exception = $event->getException();
        if (!$exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return;
        }

        // Même corps {code, message} que les autres refus de connexion, code compris
        $reponse = new JWTAuthenticationFailureResponse(strtr($exception->getMessageKey(), $exception->getMessageData()), Response::HTTP_TOO_MANY_REQUESTS);
        $reponse->headers->remove('WWW-Authenticate');
        // Minutes arrondies au-dessus par Symfony : une borne haute de l'attente
        $reponse->headers->set('Retry-After', (string) (60 * ($exception->getMessageData()['%count%'] ?: 1)));
        $event->setResponse($reponse);
    }
}
