<?php

namespace App\EventListener;

use App\Repository\UserRepository;
use App\Service\PreparationErreur;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenReuseDetectedEvent;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Sentry\Event;
use Sentry\SentryBundle\Sentry;
use Sentry\Severity;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener(event: 'gesdinet.refresh_token_reuse_detected')]
#[WithMonologChannel('securite')]
final class CopieSessionListener
{
    public const string TITRE = 'Copie possible d’une session de l’extension';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Sentry $sentry,
        private readonly PreparationErreur $preparationErreur,
        private readonly UserRepository $userRepository,
    ) {}

    public function __invoke(RefreshTokenReuseDetectedEvent $event): void
    {
        $jeton = $event->getSpentToken();

        // Avec single_use, une session n'a qu'un refresh token valable : le nombre de jetons coupés est celui des
        // sessions coupées, 0 si celle-ci l'était déjà (clé copiée présentée une seconde fois)
        $this->logger->warning('Jeton de renouvellement de l’extension présenté de nouveau', [
            'login' => $jeton->username,
            'sessions_coupees' => $event->getRevokedTokens(),
        ]);

        $alerte = Event::createEvent()
            ->setLevel(Severity::warning())
            ->setMessage(self::TITRE)
            // Un seul problème, donc un seul mail, par session copiée
            ->setFingerprint(['copie-session', $jeton->family ?? (string) $jeton->username])
            ->setContext('session', [
                'explication' => 'Un jeton de renouvellement déjà utilisé a été présenté de nouveau, et la session a été coupée. '
                    .'Une coupure du réseau pendant un renouvellement peut produire la même alerte.',
            ]);
        // Le login a pu changer depuis la création du jeton : le compte n'est alors pas retrouvé
        $this->preparationErreur->ajouterCompte($alerte, $jeton->username, $this->userRepository->findOneBy(['login' => $jeton->username]));
        $this->sentry->captureEvent($alerte);
    }
}
