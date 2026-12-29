<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\State\TropDeModificationsException;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Limites des autres emails : file des liens, un lien de mot de passe oublié pour tout le site puis un toutes les 15 minutes, 3 emails de tentative pour tout le site puis un toutes les 20 minutes, 5 changements du compte par heure')]
final class LimitesAutresEmailsTest extends ApiTestCase
{
    private const MOT_DE_PASSE = 'mon secret de lecture';
    private const IMPOSE = 'une phrase imposée à la connexion';
    private const TROP_DE_DEMANDES = 'Trop de demandes en ce moment. Réessayez plus tard.';
    private const TROP_DE_MODIFICATIONS = 'Trop de modifications de votre compte. Réessayez plus tard.';

    private function compte(string $login = 'lecteur', ?string $email = 'lecteur@dramatoons.test'): User
    {
        return UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => $login, 'email' => $email]);
    }

    private function motDePasseOublie(string $adresse, ?User $auteur = null): ResponseInterface
    {
        return $this->post($auteur, '/users/forgot-password', ['email' => $adresse]);
    }

    /**
     * @param array<string, mixed> $donnees
     */
    private function modifierSonCompte(User $compte, array $donnees): ResponseInterface
    {
        return $this->patch($compte, '/users/'.$compte->getId(), $donnees + ['currentPassword' => self::MOT_DE_PASSE]);
    }

    private function changementImpose(string $login, string $actuel, string $nouveau): ResponseInterface
    {
        return $this->post(null, '/users/mot-de-passe-fuite', ['login' => $login, 'currentPassword' => $actuel, 'password' => $nouveau]);
    }

    private function activer(User $compte, bool $actif): void
    {
        static::getContainer()->get('doctrine')->getConnection()->update('user', ['publish' => $actif], ['id' => $compte->getId()], ['publish' => 'boolean']);
    }

    private function cinqChangementsImposes(string $login): void
    {
        $phrases = [self::MOT_DE_PASSE, self::IMPOSE];
        for ($i = 0; $i < 5; ++$i) {
            $this->assertSame(204, $this->changementImpose($login, $phrases[$i % 2], $phrases[($i + 1) % 2])->getStatusCode(), 'Changement n° '.($i + 1));
        }
    }

    /**
     * @return list<string>
     */
    private function sujetsEnvoyes(): array
    {
        return array_map(fn (Email $mail) => (string) $mail->getSubject(), $this->mailsEnvoyes());
    }

    private function assertAttente(ResponseInterface $reponse, int $maximum, string $message, ?string $type = null): void
    {
        $this->assertSame(429, $reponse->getStatusCode());
        $this->assertSame($message, $reponse->toArray(false)['detail']);
        if (null !== $type) {
            $this->assertSame($type, $reponse->toArray(false)['type']);
        }
        $attente = (int) $reponse->getHeaders(false)['retry-after'][0];
        $this->assertGreaterThanOrEqual(1, $attente);
        // L'échéance tombe en cours de seconde : time() la fait paraître jusqu'à une seconde plus loin
        $this->assertLessThanOrEqual($maximum + 1, $attente);
    }

    private function assertTentativesEnvoyees(int $nombre): void
    {
        $this->assertCount($nombre, array_filter($this->sujetsEnvoyes(), fn (string $sujet) => str_starts_with($sujet, 'Tentative')));
    }

    #[TestDox('Les liens de vérification et de mot de passe oublié vont dans la file des liens, les alertes, les avis et les emails de tentative dans l’autre file')]
    public function testFileDesLiens(): void
    {
        $compte = $this->compte();
        $this->modifierSonCompte($compte, ['email' => 'nouvelle@dramatoons.test', 'login' => 'nouveau-login']);
        $this->assertQueuedMessageCount(1, 'async_liens', SendEmailMessage::class);
        $this->assertQueuedMessageCount(2, 'async', SendEmailMessage::class);

        $this->motDePasseOublie('lecteur@dramatoons.test');
        $this->assertQueuedMessageCount(1, 'async_liens', SendEmailMessage::class);
        $this->assertQueuedMessageCount(0, 'async', SendEmailMessage::class);

        $this->compte('titulaire', 'titulaire@dramatoons.test');
        $this->modifierSonCompte($compte, ['email' => 'titulaire@dramatoons.test']);
        $this->assertQueuedMessageCount(0, 'async_liens', SendEmailMessage::class);
        $this->assertQueuedMessageCount(2, 'async', SendEmailMessage::class);
    }

    #[TestDox('Le worker lit la file des liens avant l’autre : des alertes et des avis en attente ne retardent pas un lien')]
    public function testWorkerLitLaFileDesLiensDAbord(): void
    {
        $compose = Yaml::parseFile(\dirname(__DIR__, 3).'/compose.yaml');
        $commande = $compose['services']['worker']['command'];

        $this->assertSame(['async_liens', 'async'], \array_slice($commande, array_search('messenger:consume', $commande, true) + 1, 2));
    }

    #[TestDox('Les deux files partagent le même plafond d’envoi : un lien consomme la réserve des autres emails')]
    public function testPlafondCommunAuxDeuxFiles(): void
    {
        $plafonds = static::getContainer()->get('messenger.rate_limiter_locator');
        $liens = $plafonds->get('async_liens');
        $autres = $plafonds->get('async');
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $liens);
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $autres);

        for ($i = 1; $i <= 5; ++$i) {
            $this->assertTrue($liens->create()->consume()->isAccepted(), 'Lien n° '.$i);
        }
        $this->assertFalse($autres->create()->consume()->isAccepted());
    }

    #[TestDox('Le site envoie au plus un lien de mot de passe oublié d’un coup, toutes adresses confondues : la demande suivante est refusée, 429 avec l’attente (au plus 15 minutes), sans email')]
    public function testUnLienDeMotDePasseOubliePourToutLeSite(): void
    {
        $this->compte('lecteur-1', 'lecteur-1@dramatoons.test');
        $this->compte('lecteur-2', 'lecteur-2@dramatoons.test');
        $this->assertSame(204, $this->motDePasseOublie('lecteur-1@dramatoons.test')->getStatusCode());
        $this->assertCount(1, $this->mailsEnvoyes());

        $this->assertAttente($this->motDePasseOublie('lecteur-2@dramatoons.test'), 15 * 60, self::TROP_DE_DEMANDES);
        $this->assertSame([], $this->mailsEnvoyes());
    }

    #[TestDox('Une adresse sans compte compte dans la limite du site comme une autre, et reçoit le même refus : le site ne révèle pas si une adresse a un compte')]
    public function testAdresseSansCompteCompteDansLaLimite(): void
    {
        $this->compte();
        $this->assertSame(204, $this->motDePasseOublie('inconnu-1@dramatoons.test')->getStatusCode());

        $this->assertAttente($this->motDePasseOublie('lecteur@dramatoons.test'), 15 * 60, self::TROP_DE_DEMANDES);
        $this->assertSame([], $this->mailsEnvoyes());
        $this->assertAttente($this->motDePasseOublie('inconnu-2@dramatoons.test'), 15 * 60, self::TROP_DE_DEMANDES);
    }

    #[TestDox('Au-delà de la limite du site, un administrateur qui envoie l’email de mot de passe oublié reçoit le même refus, sans email')]
    public function testAdministrateurAuDelaDeLaLimite(): void
    {
        $administrateur = UserFactory::new()->administrateur()->create(['email' => 'admin@dramatoons.test']);
        $this->compte();
        $this->motDePasseOublie('inconnu@dramatoons.test');

        $this->assertAttente($this->motDePasseOublie('lecteur@dramatoons.test', $administrateur), 15 * 60, self::TROP_DE_DEMANDES);
        $this->assertSame([], $this->mailsEnvoyes());
    }

    #[Group('time-sensitive')]
    #[TestDox('Une demande pour un compte qui a reçu un lien il y a moins de 20 minutes reçoit toujours la même réponse, sans email, même quand la limite du site la laisse passer')]
    public function testLimiteParCompteInchangee(): void
    {
        $this->compte();
        $this->motDePasseOublie('lecteur@dramatoons.test');
        $this->assertCount(1, $this->mailsEnvoyes());

        ClockMock::sleep(15 * 60);
        $this->assertSame(204, $this->motDePasseOublie('lecteur@dramatoons.test')->getStatusCode());
        $this->assertSame([], $this->mailsEnvoyes());
    }

    #[Group('time-sensitive')]
    #[TestDox('15 minutes après le lien de mot de passe oublié du site, un nouveau lien peut partir, et un seul')]
    public function testNouveauLienDeMotDePasseOublieApresQuinzeMinutes(): void
    {
        $this->compte('lecteur-1', 'lecteur-1@dramatoons.test');
        $this->compte('lecteur-2', 'lecteur-2@dramatoons.test');
        $this->motDePasseOublie('inconnu@dramatoons.test');
        $this->assertSame(429, $this->motDePasseOublie('lecteur-1@dramatoons.test')->getStatusCode());

        ClockMock::sleep(15 * 60);
        $this->assertSame(204, $this->motDePasseOublie('lecteur-1@dramatoons.test')->getStatusCode());
        $this->assertCount(1, $this->mailsEnvoyes());
        $this->assertSame(429, $this->motDePasseOublie('lecteur-2@dramatoons.test')->getStatusCode());
    }

    #[TestDox('Le site envoie au plus 3 emails de tentative d’un coup, tous titulaires confondus : au-delà, la saisie de l’adresse d’un autre titulaire, à l’inscription comme dans le profil, reçoit la même réponse, sans email de tentative')]
    public function testTroisEmailsDeTentativePourToutLeSite(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->compte('titulaire-'.$i, 'titulaire-'.$i.'@dramatoons.test');
        }
        $compte = $this->compte();
        for ($i = 1; $i <= 3; ++$i) {
            $this->assertSame(201, $this->post(null, '/users', ['login' => 'essai-'.$i, 'email' => 'titulaire-'.$i.'@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE])->getStatusCode());
            $this->assertTentativesEnvoyees(1);
        }

        $this->assertSame(201, $this->post(null, '/users', ['login' => 'essai-4', 'email' => 'titulaire-4@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE])->getStatusCode());
        $this->assertTentativesEnvoyees(0);
        $this->assertSame(200, $this->modifierSonCompte($compte, ['email' => 'titulaire-5@dramatoons.test'])->getStatusCode());
        $this->assertTentativesEnvoyees(0);
    }

    #[TestDox('Une tentative refusée par la limite de son titulaire ne compte pas dans celle du site')]
    public function testTentativeRefuseeParLeTitulaireNeComptePas(): void
    {
        for ($i = 1; $i <= 4; ++$i) {
            $this->compte('titulaire-'.$i, 'titulaire-'.$i.'@dramatoons.test');
        }
        $inscrire = fn (string $login, int $titulaire) => $this->post(null, '/users', ['login' => $login, 'email' => 'titulaire-'.$titulaire.'@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE]);

        $inscrire('essai-1', 1);
        $this->assertTentativesEnvoyees(1);
        $inscrire('essai-2', 1);
        $this->assertTentativesEnvoyees(0);
        $inscrire('essai-3', 2);
        $this->assertTentativesEnvoyees(1);
        $inscrire('essai-4', 3);
        $this->assertTentativesEnvoyees(1);
        $inscrire('essai-5', 4);
        $this->assertTentativesEnvoyees(0);
    }

    #[Group('time-sensitive')]
    #[TestDox('20 minutes après les 3 emails de tentative du site, un nouvel email de tentative peut partir')]
    public function testNouvelleTentativeApresVingtMinutes(): void
    {
        for ($i = 1; $i <= 4; ++$i) {
            $this->compte('titulaire-'.$i, 'titulaire-'.$i.'@dramatoons.test');
        }
        for ($i = 1; $i <= 3; ++$i) {
            $this->post(null, '/users', ['login' => 'essai-'.$i, 'email' => 'titulaire-'.$i.'@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE]);
        }

        ClockMock::sleep(20 * 60);
        $this->post(null, '/users', ['login' => 'essai-4', 'email' => 'titulaire-4@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE]);
        $this->assertTentativesEnvoyees(1);
    }

    #[TestDox('Un lecteur enregistre au plus 5 changements de son login ou de son adresse (ajout, changement, retrait) par heure : le sixième est refusé, 429 de type « trop-de-modifications » avec l’attente (au plus 1 h), rien n’est enregistré et aucun email ne part')]
    public function testCinqChangementsParHeure(): void
    {
        $compte = $this->compte();
        foreach ([['login' => 'lecteur-1'], ['email' => 'premiere@dramatoons.test'], ['login' => 'lecteur-2'], ['email' => null], ['login' => 'lecteur-3']] as $i => $changement) {
            $this->assertSame(200, $this->modifierSonCompte($compte, $changement)->getStatusCode(), 'Changement n° '.($i + 1));
        }
        $this->mailsEnvoyes();

        $this->assertAttente($this->modifierSonCompte($compte, ['login' => 'lecteur-4', 'email' => 'seconde@dramatoons.test']), 3600, self::TROP_DE_MODIFICATIONS, TropDeModificationsException::TYPE);
        $this->assertSame([], $this->mailsEnvoyes());
        $this->assertNotNull(static::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['login' => 'lecteur-3']));
        $this->assertNull(static::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['login' => 'lecteur-4']));
    }

    #[TestDox('Un changement du mot de passe seul compte dans la limite des changements')]
    public function testMotDePasseSeulCompte(): void
    {
        $compte = $this->compte();
        for ($i = 1; $i <= 4; ++$i) {
            $this->assertSame(200, $this->modifierSonCompte($compte, ['login' => 'lecteur-'.$i])->getStatusCode());
        }
        $this->assertSame(200, $this->modifierSonCompte($compte, ['plainPassword' => 'une autre phrase de lecture'])->getStatusCode());
        // Le nouveau mot de passe refuse les jetons émis jusqu'à cette seconde comprise
        sleep(1);

        $refus = $this->patch($compte, '/users/'.$compte->getId(), ['login' => 'lecteur-6', 'currentPassword' => 'une autre phrase de lecture']);
        $this->assertAttente($refus, 3600, self::TROP_DE_MODIFICATIONS, TropDeModificationsException::TYPE);
    }

    #[TestDox('Un enregistrement qui change le mot de passe et le login compte pour un seul changement, et envoie ses deux alertes')]
    public function testEnregistrementDeDeuxChangementsCompteUneFois(): void
    {
        $compte = $this->compte();
        for ($i = 1; $i <= 4; ++$i) {
            $this->assertSame(200, $this->modifierSonCompte($compte, ['login' => 'lecteur-'.$i])->getStatusCode());
        }
        $this->mailsEnvoyes();

        $this->assertSame(200, $this->modifierSonCompte($compte, ['login' => 'lecteur-5', 'plainPassword' => 'une autre phrase de lecture'])->getStatusCode());
        $this->assertEqualsCanonicalizing(['Votre mot de passe a été modifié', 'Votre nom d\'utilisateur a été modifié'], $this->sujetsEnvoyes());
    }

    #[TestDox('Un changement refusé pour une autre raison ne compte pas dans la limite des changements')]
    public function testChangementRefuseNeComptePas(): void
    {
        $compte = $this->compte();
        $this->compte('pris', 'pris@dramatoons.test');
        for ($i = 1; $i <= 2; ++$i) {
            $this->assertSame(422, $this->modifierSonCompte($compte, ['login' => 'autre', 'currentPassword' => 'faux mot de passe'])->getStatusCode());
            $this->assertSame(422, $this->modifierSonCompte($compte, ['login' => 'pris'])->getStatusCode());
            $this->assertSame(422, $this->modifierSonCompte($compte, ['email' => 'a..b@exemple.fr'])->getStatusCode());
            $this->assertSame(422, $this->modifierSonCompte($compte, ['plainPassword' => 'court'])->getStatusCode());
        }

        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(200, $this->modifierSonCompte($compte, ['login' => 'lecteur-'.$i])->getStatusCode(), 'Changement n° '.$i);
        }
    }

    #[TestDox('Un administrateur qui change plus de 5 fois dans l’heure le login et l’adresse d’un autre utilisateur n’est pas limité, chaque changement envoie son alerte ou son avis, et aucun ne compte dans la limite de cet utilisateur')]
    public function testAdministrateurSurLeCompteDUnAutre(): void
    {
        $administrateur = UserFactory::new()->administrateur()->create(['email' => 'admin@dramatoons.test']);
        $compte = $this->compte();
        for ($i = 1; $i <= 3; ++$i) {
            $this->assertSame(200, $this->patch($administrateur, '/users/'.$compte->getId(), ['login' => 'lecteur-'.$i])->getStatusCode(), 'Login n° '.$i);
            $this->assertSame(['Votre nom d\'utilisateur a été modifié'], $this->sujetsEnvoyes());
        }
        $this->assertSame(200, $this->patch($administrateur, '/users/'.$compte->getId(), ['email' => 'nouvelle@dramatoons.test'])->getStatusCode());
        $this->assertEqualsCanonicalizing(['Validez votre adresse email', 'Demande de changement de votre adresse email'], $this->sujetsEnvoyes());
        $this->assertSame(200, $this->patch($administrateur, '/users/'.$compte->getId(), ['email' => null])->getStatusCode());
        $this->assertSame(['Votre adresse email a été retirée de votre compte'], $this->sujetsEnvoyes());
        $this->assertSame(200, $this->patch($administrateur, '/users/'.$compte->getId(), ['email' => 'retour@dramatoons.test'])->getStatusCode());
        $this->assertSame(['Validez votre adresse email'], $this->sujetsEnvoyes());

        $this->assertSame(200, $this->modifierSonCompte($compte, ['login' => 'par-lui-meme'])->getStatusCode());
    }

    #[TestDox('Après 5 changements dans l’heure, un nouveau mot de passe choisi par le lien de mot de passe oublié est accepté, avec son alerte')]
    public function testLienDeMotDePasseOublieNonLimite(): void
    {
        $compte = $this->compte();
        for ($i = 1; $i <= 5; ++$i) {
            $this->modifierSonCompte($compte, ['login' => 'lecteur-'.$i]);
        }
        $this->assertSame(429, $this->modifierSonCompte($compte, ['login' => 'lecteur-6'])->getStatusCode());

        $this->motDePasseOublie('lecteur@dramatoons.test');
        $jeton = $this->jetonDuMail('/reset-password', 'lecteur@dramatoons.test');
        $this->assertSame(204, $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'une phrase choisie par le lien'])->getStatusCode());
        $this->assertSame(['Votre mot de passe a été modifié'], $this->sujetsEnvoyes());
    }

    #[TestDox('Un nouveau mot de passe choisi par le lien de mot de passe oublié ne compte pas dans la limite des changements')]
    public function testLienDeMotDePasseOublieNeComptePas(): void
    {
        $this->compte();
        $this->motDePasseOublie('lecteur@dramatoons.test');
        $jeton = $this->jetonDuMail('/reset-password', 'lecteur@dramatoons.test');
        $this->assertSame(204, $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => self::IMPOSE])->getStatusCode());
        $this->assertSame(204, $this->changementImpose('lecteur', self::IMPOSE, 'une phrase choisie ensuite')->getStatusCode());
        $this->assertSame(204, $this->changementImpose('lecteur', 'une phrase choisie ensuite', self::MOT_DE_PASSE)->getStatusCode());
        $this->assertSame(204, $this->changementImpose('lecteur', self::MOT_DE_PASSE, self::IMPOSE)->getStatusCode());
        $this->assertSame(204, $this->changementImpose('lecteur', self::IMPOSE, self::MOT_DE_PASSE)->getStatusCode());
        $this->assertSame(204, $this->changementImpose('lecteur', self::MOT_DE_PASSE, self::IMPOSE)->getStatusCode());
        $this->assertSame(429, $this->changementImpose('lecteur', self::IMPOSE, self::MOT_DE_PASSE)->getStatusCode());
    }

    #[TestDox('Le changement imposé d’un mot de passe fuité compte avec les changements du profil : après 5 changements dans l’heure, il est refusé, 429 de type « trop-de-modifications » avec l’attente (au plus 1 h), rien n’est enregistré et aucun email ne part')]
    public function testChangementImposeLimite(): void
    {
        $compte = $this->compte();
        for ($i = 1; $i <= 4; ++$i) {
            $this->assertSame(200, $this->modifierSonCompte($compte, ['login' => 'lecteur-'.$i])->getStatusCode());
        }
        $this->mailsEnvoyes();
        $this->assertSame(204, $this->changementImpose('lecteur-4', self::MOT_DE_PASSE, self::IMPOSE)->getStatusCode());
        $this->assertSame(['Votre mot de passe a été modifié'], $this->sujetsEnvoyes());

        $this->assertAttente($this->changementImpose('lecteur-4', self::IMPOSE, self::MOT_DE_PASSE), 3600, self::TROP_DE_MODIFICATIONS, TropDeModificationsException::TYPE);
        $this->assertSame([], $this->mailsEnvoyes());
        $this->assertSame(200, $this->connexion('lecteur-4', self::IMPOSE)->getStatusCode(), 'Le mot de passe n’a pas changé');
    }

    #[TestDox('Après 5 changements imposés dans l’heure, un changement depuis le profil est refusé avec le même message')]
    public function testChangementsImposesComptentPourLeProfil(): void
    {
        $compte = $this->compte();
        $this->cinqChangementsImposes('lecteur');
        // Le nouveau mot de passe refuse les jetons émis jusqu'à cette seconde comprise
        sleep(1);

        $refus = $this->patch($compte, '/users/'.$compte->getId(), ['login' => 'autre', 'currentPassword' => self::IMPOSE]);
        $this->assertAttente($refus, 3600, self::TROP_DE_MODIFICATIONS, TropDeModificationsException::TYPE);
    }

    #[TestDox('Un changement imposé refusé pour une autre raison (mot de passe actuel faux, compte désactivé, nouveau mot de passe refusé ou identique à l’actuel) ne compte pas dans la limite des changements')]
    public function testChangementImposeRefuseNeComptePas(): void
    {
        $compte = $this->compte();
        $this->assertSame(401, $this->changementImpose('lecteur', 'faux mot de passe', self::IMPOSE)->getStatusCode());
        $this->assertSame(422, $this->changementImpose('lecteur', self::MOT_DE_PASSE, 'court')->getStatusCode());
        $this->assertSame(422, $this->changementImpose('lecteur', self::MOT_DE_PASSE, self::MOT_DE_PASSE)->getStatusCode());
        $this->activer($compte, false);
        $this->assertSame(401, $this->changementImpose('lecteur', self::MOT_DE_PASSE, self::IMPOSE)->getStatusCode());
        $this->activer($compte, true);

        $this->cinqChangementsImposes('lecteur');
    }

    #[TestDox('Un lecteur qui insiste après le refus des changements garde le même message et peut toujours se connecter : ces refus ne comptent pas comme des échecs de connexion')]
    public function testInsisterApresLeRefusNeBloquePasLaConnexion(): void
    {
        $this->compte();
        $this->cinqChangementsImposes('lecteur');

        for ($i = 1; $i <= 6; ++$i) {
            $this->assertAttente($this->changementImpose('lecteur', self::IMPOSE, self::MOT_DE_PASSE), 3600, self::TROP_DE_MODIFICATIONS, TropDeModificationsException::TYPE);
        }
        $this->assertSame(200, $this->connexion('lecteur', self::IMPOSE)->getStatusCode());
    }

    #[Group('time-sensitive')]
    #[TestDox('Le refus du changement imposé se lève seul à la fin de l’attente annoncée')]
    public function testRefusDuChangementImposeLeveALaFinDeLAttente(): void
    {
        $this->compte();
        $this->cinqChangementsImposes('lecteur');
        $refus = $this->changementImpose('lecteur', self::IMPOSE, self::MOT_DE_PASSE);
        $this->assertSame(429, $refus->getStatusCode());

        ClockMock::sleep((int) $refus->getHeaders(false)['retry-after'][0] + 1);
        $this->assertSame(204, $this->changementImpose('lecteur', self::IMPOSE, self::MOT_DE_PASSE)->getStatusCode());
    }

    #[Group('time-sensitive')]
    #[TestDox('Le refus des changements se lève seul : à la fin de l’attente annoncée, le lecteur enregistre de nouveau un changement')]
    public function testRefusDesChangementsLeveALaFinDeLAttente(): void
    {
        $compte = $this->compte();
        for ($i = 1; $i <= 5; ++$i) {
            $this->modifierSonCompte($compte, ['login' => 'lecteur-'.$i]);
        }
        $refus = $this->modifierSonCompte($compte, ['login' => 'lecteur-6']);
        $this->assertSame(429, $refus->getStatusCode());

        ClockMock::sleep((int) $refus->getHeaders(false)['retry-after'][0] + 1);
        $this->assertSame(200, $this->modifierSonCompte($compte, ['login' => 'lecteur-6'])->getStatusCode());
    }
}
