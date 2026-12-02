<?php

namespace App\Service;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class UserMailer
{
    public function __construct(
        private EntityManagerInterface $em,
        private MailerInterface $mailer,
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl
    ) {}

    /**
     * Génère le token de validation et envoie l'e-mail à l'utilisateur.
     */
    public function sendVerificationEmail(User $user): void
    {
        $user->setVerified(false);
        $user->setResetToken(bin2hex(random_bytes(32)));
        $user->setResetTokenExpiration((new \DateTimeImmutable())->modify('+1 hour'));
        $this->em->flush();

        $email = (new Email())
            ->from(new Address('noreply@dramatoons.ovh', 'Dramatoons'))
            ->to($user->getEmail())
            ->subject('Validez votre adresse email')
            ->html(sprintf('Cliquez ici : %s/verify?token=%s', $this->frontendUrl, $user->getResetToken()));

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