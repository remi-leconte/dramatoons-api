<?php

namespace App\Tests\Api\Utilisateur;

use App\Tests\Api\ApiTestCase;
use App\Repository\UserRepository;
use App\Tests\Factory\UserFactory;
use App\Tests\MiseEnFileSimulee;
use App\Tests\ServeurMailsSimule;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Mime\RawMessage;

#[TestDox('Envoi des mails en arrière-plan : réponse sans attendre l’envoi, nouveaux essais pendant une panne, mails gardés de côté')]
final class EnvoiDesMailsTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    #[TestDox('Pendant une panne de l’envoi, l’inscription est confirmée, sans erreur, et le compte est créé')]
    public function testInscriptionPendantUnePanne(): void
    {
        ServeurMailsSimule::panne();

        $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'mon secret de lecture']);

        $this->assertResponseStatusCodeSame(201);
        $this->assertMailsGardesDeCote(1);
        $this->assertSame(200, $this->connexion('nouveau', 'mon secret de lecture')->getStatusCode());
    }

    #[TestDox('Pendant une panne de l’envoi, la demande de mot de passe oublié répond comme d’habitude')]
    public function testMotDePasseOubliePendantUnePanne(): void
    {
        $email = UserFactory::createOne()->getEmail();
        $habituelle = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => UserFactory::createOne()->getEmail()]));
        $this->assertCount(1, $this->mailsEnvoyes());
        ServeurMailsSimule::panne();
        $this->rechargerLimiteDuMotDePasseOublie();

        $pendantLaPanne = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => $email]));

        $this->assertSame($habituelle, $pendantLaPanne);
        $this->assertMailsGardesDeCote(1);
    }

    #[TestDox('Quand l’envoi remarche pendant les nouveaux essais, le lien de vérification arrive sans rien refaire, et il vérifie l’email')]
    public function testLienDeVerificationApresUnePanneCourte(): void
    {
        ServeurMailsSimule::panne(3);

        $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'mon secret de lecture']);

        $this->assertSame(204, $this->verifier($this->lienDeVerification('nouveau@dramatoons.test'))->getStatusCode());
    }

    #[TestDox('Quand l’envoi remarche pendant les nouveaux essais, le lien de mot de passe oublié arrive sans rien refaire, et il sert')]
    public function testLienDeMotDePasseOublieApresUnePanneCourte(): void
    {
        $utilisateur = UserFactory::createOne();
        ServeurMailsSimule::panne(3);

        $this->post(null, '/users/forgot-password', ['email' => $utilisateur->getEmail()]);
        $jeton = $this->jetonDuMail('/reset-password', $utilisateur->getEmail());

        $this->assertSame(204, $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe'])->getStatusCode());
    }

    #[TestDox('Après une panne plus longue que les nouveaux essais, le mail est gardé de côté, et le lecteur peut redemander le lien, qui vérifie l’email')]
    public function testPanneLongue(): void
    {
        ServeurMailsSimule::panne();
        $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'mon secret de lecture']);
        $this->assertMailsGardesDeCote(1);

        ServeurMailsSimule::reinitialiser();
        $this->renvoyerLien(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']));

        $this->assertSame(204, $this->verifier($this->lienDeVerification('nouveau@dramatoons.test'))->getStatusCode());
    }

    #[TestDox('Après une panne plus longue que les nouveaux essais, une nouvelle demande de mot de passe oublié n’envoie un lien qu’à partir de 20 minutes après la première (limite acceptée)')]
    public function testMotDePasseOublieApresUnePanneLongue(): void
    {
        $email = UserFactory::createOne()->getEmail();
        $horloge = self::mockTime();
        ServeurMailsSimule::panne();
        $this->post(null, '/users/forgot-password', ['email' => $email]);
        $this->assertMailsGardesDeCote(1);
        ServeurMailsSimule::reinitialiser();

        $horloge->modify('+16 minutes');
        $this->rechargerLimiteDuMotDePasseOublie();
        $this->post(null, '/users/forgot-password', ['email' => $email]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->mailsEnvoyes());

        $horloge->modify('+4 minutes');
        $this->rechargerLimiteDuMotDePasseOublie();
        $this->post(null, '/users/forgot-password', ['email' => $email]);
        $jeton = $this->jetonDuMail('/reset-password', $email);

        $this->assertSame(204, $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe'])->getStatusCode());
    }

    #[TestDox('Même si la mise en file du lien de vérification échoue, les liens de mot de passe oublié sont déjà inutilisables et les sessions déjà coupées')]
    public function testErreurDeMiseEnFile(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $session = $this->connexion($utilisateur->getLogin(), 'secret')->toArray()['token'];
        $this->post(null, '/users/forgot-password', ['email' => $utilisateur->getEmail()]);
        $jeton = $this->jetonDuMail('/reset-password', $utilisateur->getEmail());
        MiseEnFileSimulee::panne();

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['email' => 'nouvelle@dramatoons.test', 'plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'secret']);
        $this->assertResponseStatusCodeSame(500);

        $this->client()->request('GET', '/me', ['auth_bearer' => $session]);
        $this->assertResponseStatusCodeSame(401);
        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'autre mot de passe']);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Les nouveaux essais attendent 1, 3 puis 9 minutes (à 10 % près) et s’arrêtent avant 15 minutes, bien avant l’expiration des liens (1 h)')]
    public function testDureeDesNouveauxEssais(): void
    {
        $strategie = static::getContainer()->get('messenger.retry_strategy_locator')->get('async');
        $mail = new Envelope(new SendEmailMessage(new RawMessage('')));

        $attentes = [];
        for ($essai = 0; $strategie->isRetryable($mail->with(new RedeliveryStamp($essai))); ++$essai) {
            $attentes[] = $strategie->getWaitingTime($mail->with(new RedeliveryStamp($essai)));
        }

        $this->assertCount(3, $attentes);
        foreach ([1, 3, 9] as $i => $minutes) {
            $this->assertEqualsWithDelta($minutes * 60_000, $attentes[$i], $minutes * 6_000);
        }
        $this->assertLessThan(15 * 60_000, array_sum($attentes));
    }
}
