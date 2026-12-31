<?php

namespace App\Service;

use App\State\UserVerificationProcessor;
use App\Entity\User;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Psr\Clock\ClockInterface;

final class UserMailer
{
    // Écrit dans chaque mail, pas en en-tête par défaut de mailer.yaml, qui ne s'ajoute qu'à l'envoi : un mail en file
    // garde ainsi son expéditeur, même envoyé par le worker d'une version précédente
    private const EXPEDITEUR = 'Dramatoons <contact@dramatoons.ovh>';
    // Transport que le worker lit avant les autres mails : un lien expire en 1 h
    private const FILE_DES_LIENS = 'async_liens';

    public function __construct(
        private MailerInterface $mailer,
        private VerifyEmailHelperInterface $verifyEmailHelper,
        private ClockInterface $clock,
        private RateLimiterFactoryInterface $lienValidationLimiter,
        private RateLimiterFactoryInterface $liensValidationSiteLimiter,
        #[Autowire('%kernel.secret%')] #[\SensitiveParameter]
        private string $secret,
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl
    ) {}

    /**
     * Limité par adresse, tous comptes confondus, puis pour tout le site : au-delà d'une limite, rien ne part.
     *
     * @throws LienValidationRefuseException
     */
    public function sendVerificationEmail(User $user): void
    {
        $this->limiterLienValidation($user);

        // La signature porte sur l'URL de l'API : le lien mène au front, qui appelle l'API avec les mêmes paramètres.
        // Ils suivent un « # », que le navigateur n'envoie pas au serveur : une erreur ne peut pas les recopier dans un journal
        $signature = $this->verifyEmailHelper->generateSignature(UserVerificationProcessor::ROUTE, (string) $user->getId(), $this->adresseAValider($user), ['id' => $user->getId()]);

        $email = (new TemplatedEmail())
            ->from(self::EXPEDITEUR)
            ->to($this->adresseAValider($user))
            ->subject('Validez votre adresse email')
            ->htmlTemplate('mail/verification_email.html.twig')
            ->context([
                'login' => $user->getLogin(),
                'lien' => sprintf('%s/verify#%s', $this->frontendUrl, parse_url($signature->getSignedUrl(), \PHP_URL_QUERY)),
            ]);
        $email->getHeaders()->addTextHeader('X-Bus-Transport', self::FILE_DES_LIENS);

        $this->mailer->send($email);
    }

    /**
     * Consomme les limites du lien de l'adresse à valider, sans rien envoyer : une adresse déjà l'email d'un autre compte
     * passe par les mêmes limites qu'une adresse libre, sans quoi un refus révélerait laquelle a un compte.
     *
     * @throws LienValidationRefuseException
     */
    public function limiterLienValidation(User $user): void
    {
        // Empreinte avec le secret, comme les limiteurs de connexion : une adresse devinée ne se retrouve pas dans Redis
        $parAdresse = $this->lienValidationLimiter->create(hash_hmac('sha256', mb_strtolower($this->adresseAValider($user)), $this->secret))->consume();
        if (!$parAdresse->isAccepted()) {
            throw LienValidationRefuseException::parAdresse($parAdresse);
        }
        $surLeSite = $this->liensValidationSiteLimiter->create()->consume();
        if (!$surLeSite->isAccepted()) {
            throw LienValidationRefuseException::surLeSite($surLeSite);
        }
    }

    public function sendForgotPasswordEmail(User $user, ResetPasswordToken $jeton): void
    {
        $email = (new TemplatedEmail())
            ->from(self::EXPEDITEUR)
            ->to($this->adresse($user))
            ->subject('Réinitialisation de votre mot de passe')
            ->htmlTemplate('mail/mot_de_passe_oublie.html.twig')
            ->context([
                'login' => $user->getLogin(),
                'lien' => sprintf('%s/reset-password#token=%s', $this->frontendUrl, $jeton->getToken()),
            ]);
        $email->getHeaders()->addTextHeader('X-Bus-Transport', self::FILE_DES_LIENS);

        $this->mailer->send($email);
    }

    public function sendAvisChangementAdresse(User $user, string $ancienneAdresse): void
    {
        $this->envoyerAvis($user, $ancienneAdresse, 'Demande de changement de votre adresse email', 'mail/avis_changement_adresse.html.twig');
    }

    public function sendAvisRetraitAdresse(User $user, string $adresseRetiree): void
    {
        $this->envoyerAvis($user, $adresseRetiree, 'Votre adresse email a été retirée de votre compte', 'mail/avis_retrait_adresse.html.twig');
    }

    public function sendAvisTentativeAdresse(User $titulaire): void
    {
        $this->envoyerAvis($titulaire, $this->adresse($titulaire), 'Tentative d\'utilisation de votre adresse email', 'mail/avis_tentative_adresse.html.twig');
    }

    // La date est lue ici, au changement : le worker rend le modèle plus tard, après un nouvel essai
    public function sendAlerteMotDePasse(User $user): void
    {
        $this->envoyerAvis($user, $this->adresse($user), 'Votre mot de passe a été modifié', 'mail/alerte_mot_de_passe.html.twig', ['date' => $this->clock->now()]);
    }

    public function sendAlerteLogin(User $user, bool $parUnAdministrateur): void
    {
        $this->envoyerAvis($user, $this->adresse($user), 'Votre nom d\'utilisateur a été modifié', 'mail/alerte_login.html.twig', [
            'date' => $this->clock->now(),
            'parUnAdministrateur' => $parUnAdministrateur,
        ]);
    }

    /**
     * @param array<string, mixed> $contexte
     */
    private function envoyerAvis(User $user, string $adresse, string $sujet, string $modele, array $contexte = []): void
    {
        $email = (new TemplatedEmail())
            ->from(self::EXPEDITEUR)
            ->to($adresse)
            ->subject($sujet)
            ->htmlTemplate($modele)
            ->context(['login' => $user->getLogin()] + $contexte);

        $this->mailer->send($email);
    }

    /**
     * Adresse en attente si le compte en a une, sinon celle du compte.
     */
    public function adresseAValider(User $user): string
    {
        return $user->getPendingEmail() ?? $this->adresse($user);
    }

    private function adresse(User $user): string
    {
        return $user->getEmail() ?? throw new \LogicException('Aucun mail ne s\'envoie à un compte sans adresse.');
    }
}
