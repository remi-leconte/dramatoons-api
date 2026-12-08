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
        $this->logger->warning('Jeton de renouvellement de l’extension présenté de nouveau : session coupée', [
            'login' => $event->getSpentToken()->username,
            'jetons_coupes' => $event->getRevokedTokens(),
        ]);
    }
}
