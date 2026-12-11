<?php

namespace App\EventListener;

use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenReuseDetectedEvent;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: 'gesdinet.refresh_token_reuse_detected')]
#[WithMonologChannel('securite')]
final class CopieSessionListener
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function __invoke(RefreshTokenReuseDetectedEvent $event): void
    {
        // Avec single_use, une session n'a qu'un refresh token valable : le nombre de jetons coupés est celui des
        // sessions coupées, 0 si celle-ci l'était déjà (clé copiée présentée une seconde fois)
        $this->logger->warning('Jeton de renouvellement de l’extension présenté de nouveau', [
            'login' => $event->getSpentToken()->username,
            'sessions_coupees' => $event->getRevokedTokens(),
        ]);
    }
}
