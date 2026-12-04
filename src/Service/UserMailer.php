<?php

namespace App\Service;

use App\State\UserVerificationProcessor;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class UserMailer
{
    public function __construct(
        private EntityManagerInterface $em,
        private MailerInterface $mailer,
        private VerifyEmailHelperInterface $verifyEmailHelper,
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl
    ) {}

    public function sendVerificationEmail(User $user): void
    {
        $user->setVerified(false);
        $this->em->flush();

        // La signature porte sur l'URL de l'API : le lien mène au front, qui appelle l'API avec les mêmes paramètres
        // Limite : verify-email-bundle 1.18 appelle UriSigner::sign() sans expiration, déprécié en Symfony 8.2 ; cela cassera
        // en Symfony 9 si le bundle n'est pas corrigé d'ici là
        $signature = $this->verifyEmailHelper->generateSignature(UserVerificationProcessor::ROUTE, (string) $user->getId(), $user->getEmail(), ['id' => $user->getId()]);

        $email = (new TemplatedEmail())
            ->from(new Address('noreply@dramatoons.ovh', 'Dramatoons'))
            ->to($user->getEmail())
            ->subject('Validez votre adresse email')
            ->htmlTemplate('mail/verification_email.html.twig')
            ->context([
                'utilisateur' => $user,
                'lien' => sprintf('%s/verify?%s', $this->frontendUrl, parse_url($signature->getSignedUrl(), \PHP_URL_QUERY)),
            ]);

        $this->mailer->send($email);
    }

    public function sendForgotPasswordEmail(User $user, ResetPasswordToken $jeton): void
    {
        $email = (new TemplatedEmail())
            ->from(new Address('noreply@dramatoons.ovh', 'Dramatoons'))
            ->to($user->getEmail())
            ->subject('Réinitialisation de votre mot de passe')
            ->htmlTemplate('mail/mot_de_passe_oublie.html.twig')
            ->context([
                'utilisateur' => $user,
                'lien' => sprintf('%s/reset-password?token=%s', $this->frontendUrl, $jeton->getToken()),
            ]);

        $this->mailer->send($email);
    }
}