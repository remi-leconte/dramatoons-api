<?php

namespace App\Tests\Api\Utilisateur;

use App\Repository\UserRepository;
use App\Service\LienValidationRefuseException;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Limites des emails : 3 liens de vérification par adresse puis un toutes les 20 minutes, 5 liens pour tout le site puis un toutes les 12 minutes, 5 inscriptions par heure et par adresse internet, plafond d’envoi par jour')]
final class LimitesEmailsTest extends ApiTestCase
{
    private const IP = '203.0.113.10';
    private const AUTRE_IP = '198.51.100.20';
    private const MOT_DE_PASSE = 'mon secret de lecture';
    private const LIEN_DEJA_ENVOYE = 'Un lien a déjà été envoyé récemment à cette adresse.';
    private const TROP_DE_LIENS = 'Trop de demandes de liens en ce moment.';

    /**
     * @param array<string, mixed> $donnees
     */
    private function inscription(array $donnees, string $ip = self::IP): ResponseInterface
    {
        return static::createClient([], ['headers' => ['Accept' => 'application/ld+json', 'REMOTE_ADDR' => $ip]])
            ->request('POST', '/users', ['json' => $donnees + ['plainPassword' => self::MOT_DE_PASSE], 'headers' => ['Content-Type' => 'application/ld+json']]);
    }

    private function nombreDeLiens(string $adresse): int
    {
        return \count(array_filter($this->mailsEnvoyes(), fn ($mail) => str_contains((string) $mail->getSubject(), 'Validez') && $mail->getTo()[0]->getAddress() === $adresse));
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

    #[TestDox('Une adresse reçoit au plus 3 liens de vérification, tous comptes confondus : les inscriptions suivantes avec elle reçoivent la même réponse, sans email')]
    public function testTroisLiensParAdresseALInscription(): void
    {
        for ($i = 1; $i <= 4; ++$i) {
            $this->assertSame(201, $this->inscription(['login' => 'compte-'.$i, 'email' => 'victime@dramatoons.test'])->getStatusCode());
            $this->assertSame($i <= 3 ? 1 : 0, $this->nombreDeLiens('victime@dramatoons.test'), 'Inscription n° '.$i);
        }
    }

    #[TestDox('La limite d’une adresse vaut pour l’inscription, le profil, l’administration et le lien redemandé, quelles que soient ses majuscules')]
    public function testLimiteCommuneAToutesLesOrigines(): void
    {
        $this->assertSame(201, $this->inscription(['login' => 'inscrit', 'email' => 'Victime@dramatoons.test'])->getStatusCode());
        $compte = UserFactory::new()->avecMotDePasse('secret')->create();
        $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'VICTIME@dramatoons.test', 'currentPassword' => 'secret']);
        $this->assertResponseIsSuccessful();
        $autre = UserFactory::createOne();
        $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$autre->getId(), ['email' => 'victime@dramatoons.test']);
        $this->assertResponseIsSuccessful();
        $this->mailsEnvoyes();

        $this->assertAttente($this->renvoyerLien($compte), 1200, self::LIEN_DEJA_ENVOYE, LienValidationRefuseException::TYPE_ADRESSE);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Au-delà de 3 liens, redemander le lien depuis le profil est refusé : 429 avec l’attente (au plus 20 minutes), sans email')]
    public function testRenvoiAuDelaDeLaLimite(): void
    {
        $compte = UserFactory::new()->emailAValider()->create();

        for ($i = 1; $i <= 3; ++$i) {
            $this->assertSame(204, $this->renvoyerLien($compte)->getStatusCode());
            $this->assertCount(1, $this->mailsEnvoyes());
        }
        $this->assertAttente($this->renvoyerLien($compte), 1200, self::LIEN_DEJA_ENVOYE, LienValidationRefuseException::TYPE_ADRESSE);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Au-delà de la limite, une adresse saisie dans le profil ou donnée par un administrateur est mise en attente comme d’habitude, sans email')]
    public function testProfilEtAdministrationAuDelaDeLaLimite(): void
    {
        $attente = UserFactory::new()->emailAValider()->create(['pendingEmail' => 'victime@dramatoons.test']);
        for ($i = 1; $i <= 3; ++$i) {
            $this->renvoyerLien($attente);
        }
        $this->mailsEnvoyes();
        $compte = UserFactory::new()->avecMotDePasse('secret')->create();
        $autre = UserFactory::createOne();

        $parLeCompte = $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'victime@dramatoons.test', 'currentPassword' => 'secret']);
        $this->assertSame(200, $parLeCompte->getStatusCode());
        $this->assertSame('victime@dramatoons.test', $parLeCompte->toArray()['pendingEmail']);
        $this->assertSame(0, $this->nombreDeLiens('victime@dramatoons.test'));

        $parUnAdministrateur = $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$autre->getId(), ['email' => 'victime@dramatoons.test']);
        $this->assertSame(200, $parUnAdministrateur->getStatusCode());
        $this->assertSame('victime@dramatoons.test', $parUnAdministrateur->toArray()['pendingEmail']);
        $this->assertSame(0, $this->nombreDeLiens('victime@dramatoons.test'));
    }

    #[Group('time-sensitive')]
    #[TestDox('20 minutes après le premier des 3 liens, un nouveau lien peut partir à l’adresse')]
    public function testNouveauLienApresVingtMinutes(): void
    {
        $compte = UserFactory::new()->emailAValider()->create();
        for ($i = 1; $i <= 3; ++$i) {
            $this->renvoyerLien($compte);
        }
        $this->assertSame(429, $this->renvoyerLien($compte)->getStatusCode());

        ClockMock::sleep(20 * 60);

        $this->assertSame(204, $this->renvoyerLien($compte)->getStatusCode());
        $this->assertSame(429, $this->renvoyerLien($compte)->getStatusCode());
    }

    #[TestDox('Plusieurs comptes qui attendent la même adresse et redemandent chacun le lien : l’adresse ne reçoit pas plus de 3 liens')]
    public function testComptesQuiAttendentLaMemeAdresse(): void
    {
        $comptes = UserFactory::createMany(4, ['email' => null, 'pendingEmail' => 'victime@dramatoons.test']);

        $envoyes = 0;
        foreach ($comptes as $compte) {
            $this->renvoyerLien($compte);
            $envoyes += $this->nombreDeLiens('victime@dramatoons.test');
        }

        $this->assertSame(3, $envoyes);
        $this->assertResponseStatusCodeSame(429);
    }

    #[TestDox('La limite d’une adresse ne gêne pas une autre adresse')]
    public function testAutreAdresse(): void
    {
        UserFactory::createMany(3, ['email' => null, 'pendingEmail' => 'victime@dramatoons.test']);
        foreach (static::getContainer()->get(UserRepository::class)->findBy(['pendingEmail' => 'victime@dramatoons.test']) as $compte) {
            $this->renvoyerLien($compte);
        }

        $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'autre@dramatoons.test']));

        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(1, $this->nombreDeLiens('autre@dramatoons.test'));
    }

    #[TestDox('Le site envoie au plus 5 liens de vérification d’un coup, toutes adresses confondues : le lien redemandé au-delà est refusé, 429 de type « trop-de-liens » avec l’attente (au plus 12 minutes), sans email')]
    public function testCinqLiensPourToutLeSite(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(204, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-'.$i.'@dramatoons.test']))->getStatusCode());
            $this->assertCount(1, $this->mailsEnvoyes());
        }

        $this->assertAttente($this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-6@dramatoons.test'])), 720, self::TROP_DE_LIENS, LienValidationRefuseException::TYPE_SITE);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Une adresse déjà l’email d’un autre compte passe par la limite de son adresse comme une adresse libre : même réponse aux mêmes demandes, sans jamais de lien')]
    public function testAdresseDejaUtiliseeLimiteeParAdresse(): void
    {
        UserFactory::createOne(['email' => 'titulaire@dramatoons.test']);
        $prise = UserFactory::createOne(['email' => null, 'pendingEmail' => 'titulaire@dramatoons.test']);

        // Mêmes réponses que testRenvoiAuDelaDeLaLimite, pour une adresse libre
        for ($i = 1; $i <= 3; ++$i) {
            $this->assertSame(204, $this->renvoyerLien($prise)->getStatusCode());
            $this->assertSame(0, $this->nombreDeLiens('titulaire@dramatoons.test'));
        }
        $this->assertAttente($this->renvoyerLien($prise), 1200, self::LIEN_DEJA_ENVOYE, LienValidationRefuseException::TYPE_ADRESSE);
    }

    #[TestDox('Une adresse déjà l’email d’un autre compte, saisie à l’inscription ou dans le profil, compte dans la limite de son adresse et dans celle du site, sans jamais de lien (un administrateur à l’email validé reçoit un refus)')]
    public function testAdresseDejaUtiliseeSaisieCompteDansLesLimites(): void
    {
        UserFactory::createOne(['email' => 'prise@dramatoons.test']);
        $this->assertSame(201, $this->inscription(['login' => 'inscrit', 'email' => 'prise@dramatoons.test'])->getStatusCode());
        $compte = UserFactory::new()->avecMotDePasse('secret')->create();
        $this->assertSame(200, $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'prise@dramatoons.test', 'currentPassword' => 'secret'])->getStatusCode());
        $this->assertSame(201, $this->inscription(['login' => 'second-inscrit', 'email' => 'prise@dramatoons.test'])->getStatusCode());
        $this->assertSame(0, $this->nombreDeLiens('prise@dramatoons.test'));

        $this->assertAttente($this->renvoyerLien($compte), 1200, self::LIEN_DEJA_ENVOYE, LienValidationRefuseException::TYPE_ADRESSE);

        // Les 3 saisies ont pris 3 des 5 liens du site
        $this->assertSame(204, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-1@dramatoons.test']))->getStatusCode());
        $this->assertSame(204, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-2@dramatoons.test']))->getStatusCode());
        $this->assertAttente($this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-3@dramatoons.test'])), 720, self::TROP_DE_LIENS, LienValidationRefuseException::TYPE_SITE);
    }

    #[TestDox('Une fois les 5 liens du site envoyés, une adresse déjà l’email d’un autre compte reçoit le même refus qu’une adresse libre, et une telle adresse compte dans les 5 liens du site')]
    public function testAdresseDejaUtiliseeLimiteeParLeSite(): void
    {
        UserFactory::createOne(['email' => 'titulaire@dramatoons.test']);
        $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'titulaire@dramatoons.test']));
        for ($i = 1; $i <= 4; ++$i) {
            $this->assertSame(204, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-'.$i.'@dramatoons.test']))->getStatusCode());
        }

        $this->assertAttente($this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'titulaire@dramatoons.test'])), 720, self::TROP_DE_LIENS, LienValidationRefuseException::TYPE_SITE);
        $this->assertAttente($this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'libre@dramatoons.test'])), 720, self::TROP_DE_LIENS, LienValidationRefuseException::TYPE_SITE);
    }

    #[TestDox('Au-delà des 5 liens du site, une inscription depuis une autre adresse internet crée le compte comme d’habitude, sans email')]
    public function testInscriptionAuDelaDuPlafondDuSite(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-'.$i.'@dramatoons.test']));
        }
        $this->mailsEnvoyes();

        $reponse = $this->inscription(['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test'], self::AUTRE_IP);

        $this->assertSame(201, $reponse->getStatusCode());
        $this->assertSame(0, $this->nombreDeLiens('nouveau@dramatoons.test'));
        $this->assertSame('nouveau@dramatoons.test', static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau'])?->getPendingEmail());
    }

    #[TestDox('Un lien refusé par la limite de son adresse ne compte pas dans celle du site')]
    public function testRefusParAdresseNeComptePasPourLeSite(): void
    {
        $compte = UserFactory::createOne(['email' => null, 'pendingEmail' => 'victime@dramatoons.test']);
        for ($i = 1; $i <= 10; ++$i) {
            $this->renvoyerLien($compte);
        }
        $this->assertResponseStatusCodeSame(429);

        $this->assertSame(204, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'autre-1@dramatoons.test']))->getStatusCode());
        $this->assertSame(204, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'autre-2@dramatoons.test']))->getStatusCode());
        $this->assertSame(429, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'autre-3@dramatoons.test']))->getStatusCode());
    }

    #[Group('time-sensitive')]
    #[TestDox('12 minutes après les 5 liens du site, un nouveau lien peut partir, et un seul')]
    public function testNouveauLienDuSiteApresDouzeMinutes(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-'.$i.'@dramatoons.test']));
        }
        $this->assertSame(429, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-6@dramatoons.test']))->getStatusCode());

        ClockMock::sleep(12 * 60);

        $this->assertSame(204, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-7@dramatoons.test']))->getStatusCode());
        $this->assertSame(429, $this->renvoyerLien(UserFactory::createOne(['email' => null, 'pendingEmail' => 'lecteur-8@dramatoons.test']))->getStatusCode());
    }

    #[TestDox('Une adresse internet crée au plus 5 comptes par heure : la sixième inscription est refusée, 429 avec l’attente (au plus 1 h), et aucun compte n’est créé')]
    public function testCinqInscriptionsParAdresseInternet(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(201, $this->inscription(['login' => 'compte-'.$i])->getStatusCode(), 'Inscription n° '.$i);
        }

        $this->assertAttente($this->inscription(['login' => 'sixieme', 'email' => 'sixieme@dramatoons.test']), 3600, 'Trop d’inscriptions depuis votre connexion. Réessayez plus tard.');
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'sixieme']));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(201, $this->inscription(['login' => 'ailleurs'], self::AUTRE_IP)->getStatusCode());
    }

    #[Group('time-sensitive')]
    #[TestDox('Le refus des inscriptions se lève seul : à la fin de l’attente annoncée, la même adresse internet crée de nouveau un compte')]
    public function testRefusDesInscriptionsLeveALaFinDeLAttente(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->inscription(['login' => 'compte-'.$i]);
        }
        $refus = $this->inscription(['login' => 'sixieme']);
        $this->assertSame(429, $refus->getStatusCode());

        // L'horloge simulée ne bouge pas d'elle-même : sans la seconde de plus, on serait pile sur l'échéance, encore refusée
        ClockMock::sleep((int) $refus->getHeaders(false)['retry-after'][0] + 1);

        $this->assertSame(201, $this->inscription(['login' => 'sixieme'])->getStatusCode());
    }

    #[TestDox('En IPv6, les adresses d’un même réseau /64 partagent la limite des inscriptions')]
    public function testReseauIpv6(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(201, $this->inscription(['login' => 'compte-'.$i], '2001:db8:1:2::'.$i)->getStatusCode());
        }

        $this->assertSame(429, $this->inscription(['login' => 'sixieme'], '2001:db8:1:2:ffff::1')->getStatusCode());
        $this->assertSame(201, $this->inscription(['login' => 'autre-reseau'], '2001:db8:1:3::1')->getStatusCode());
    }

    #[TestDox('Une inscription refusée pour une autre raison (login pris, login hors règle, mot de passe trop court) ne compte pas dans la limite des inscriptions')]
    public function testInscriptionRefuseeNeComptePas(): void
    {
        UserFactory::createOne(['login' => 'pris']);
        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(422, $this->inscription(['login' => 'pris'])->getStatusCode());
            $this->assertSame(422, $this->inscription(['login' => 'abc'])->getStatusCode());
            $this->assertSame(422, $this->inscription(['login' => 'mal-ecrite', 'email' => 'a..b@exemple.fr'])->getStatusCode());
            $this->assertSame(422, $this->inscription(['login' => 'court-'.$i, 'plainPassword' => 'court'])->getStatusCode());
        }

        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(201, $this->inscription(['login' => 'compte-'.$i])->getStatusCode(), 'Inscription n° '.$i);
        }
    }

    #[TestDox('Le worker envoie au plus 5 mails d’un coup, puis un par intervalle : au plus 245 mails par 24 h avec l’intervalle de 6 minutes')]
    public function testPlafondDuWorker(): void
    {
        $plafond = static::getContainer()->get('messenger.rate_limiter_locator')->get('async');
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $plafond);
        $limiteur = $plafond->create();

        for ($i = 1; $i <= 5; ++$i) {
            $this->assertTrue($limiteur->consume()->isAccepted(), 'Mail n° '.$i);
        }
        $refus = $limiteur->consume();
        $this->assertFalse($refus->isAccepted());
        $this->assertEqualsWithDelta(time() + 360, $refus->getRetryAfter()->getTimestamp(), 2);
    }
}
