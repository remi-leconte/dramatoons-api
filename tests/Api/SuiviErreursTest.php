<?php

namespace App\Tests\Api;

use App\Entity\User;
use App\EventListener\CopieSessionListener;
use App\Service\PreparationErreur;
use App\Tests\BaseDesFuitesSimulee;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\Factory\WebtoonUserFactory;
use App\Tests\MiseEnFileSimulee;
use App\Tests\ServeurMailsSimule;
use App\Tests\SuiviErreursSimule;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Integration\IntegrationRegistry;
use Sentry\SentrySdk;
use Sentry\SentryBundle\Sentry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

#[TestDox('Suivi des erreurs : ce qui est signalé, ce qui ne l’est pas, et ce que contient un événement')]
final class SuiviErreursTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    private const MOT_DE_PASSE = 'mon secret de lecture';

    private function evenement(): Event
    {
        $evenements = SuiviErreursSimule::evenements();
        $this->assertCount(1, $evenements);

        return $evenements[0];
    }

    private function assertRienDeSignale(): void
    {
        $this->assertSame([], SuiviErreursSimule::evenements());
    }

    /** Une inscription avec une adresse, dont la mise en file du mail échoue. */
    private function provoquerUneErreur(string $url = '/users'): void
    {
        MiseEnFileSimulee::panne();
        $this->assertSame(500, $this->post(null, $url, ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE])->getStatusCode());
    }

    private function assertCompte(User $compte, Event $evenement): void
    {
        $this->assertSame((string) $compte->getId(), $evenement->getUser()?->getId());
        $this->assertSame(
            ['login' => $compte->getLogin(), 'fiche' => ($_SERVER['FRONTEND_URL'] ?? $_ENV['FRONTEND_URL']).'/admin/users/'.$compte->getId()],
            $evenement->getContexts()['compte'],
        );
    }

    /** Aucune donnée d'un lecteur en dehors de son id, de son login et du lien vers sa fiche. */
    private function assertSansDonneeExclue(Event $evenement): void
    {
        $utilisateur = $evenement->getUser();
        $this->assertNull($utilisateur?->getEmail());
        $this->assertNull($utilisateur?->getIpAddress());
        $this->assertNull($utilisateur?->getUsername());
        $this->assertSame([], array_diff(array_keys($evenement->getRequest()), ['url', 'method']));
        $this->assertStringNotContainsString('?', $evenement->getRequest()['url'] ?? '');
        $this->assertSame([], $evenement->getExtra());
        $this->assertSame([], $evenement->getBreadcrumbs());
        foreach ($evenement->getExceptions() as $exception) {
            $this->assertContains($exception->getValue(), ['', PreparationErreur::ENVOI_ABANDONNE]);
            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $appel) {
                $this->assertSame([], $appel->getVars());
            }
        }
    }

    #[TestDox('Une erreur 500 d’un visiteur est signalée une fois, avec la version, l’environnement et l’adresse de la page sans ses paramètres')]
    public function testErreurDUnVisiteur(): void
    {
        // La bibliothèque ne branche la lecture de la requête qu'une fois par processus : sur le noyau du premier test lancé
        new \ReflectionClass(IntegrationRegistry::class)->setStaticPropertyValue('instance', null);
        new \ReflectionClass(SentrySdk::class)->setStaticPropertyValue('globalScope', null);
        $this->provoquerUneErreur('/users?code=secret');

        $evenement = $this->evenement();
        $this->assertStringContainsString('File des mails injoignable', $evenement->getContexts()['erreur']['message']);
        $this->assertSame('recette', $evenement->getEnvironment());
        $this->assertSame('v0.0.0', $evenement->getRelease());
        $this->assertSame('POST', $evenement->getRequest()['method']);
        $this->assertStringEndsWith('/users', $evenement->getRequest()['url']);
        $this->assertNull($evenement->getUser());
        $this->assertArrayNotHasKey('compte', $evenement->getContexts());
        $this->assertSansDonneeExclue($evenement);
    }

    #[TestDox('Une erreur 500 d’un lecteur connecté par l’extension donne son id, son login et le lien vers sa fiche')]
    public function testErreurDUnLecteurDeLExtension(): void
    {
        $compte = UserFactory::createOne(['pendingEmail' => 'attente@dramatoons.test']);
        MiseEnFileSimulee::panne();
        $this->assertSame(500, $this->renvoyerLien($compte)->getStatusCode());

        $this->assertCompte($compte, $this->evenement());
        $this->assertSansDonneeExclue($this->evenement());
    }

    #[TestDox('Une erreur 500 d’un lecteur connecté au site donne son id, son login et le lien vers sa fiche')]
    public function testErreurDUnLecteurDuSite(): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['pendingEmail' => 'attente@dramatoons.test']);
        $site = static::createClient([], ['headers' => ['Accept' => 'application/ld+json']]);
        $this->assertSame(200, $site->request('POST', '/session/login', ['json' => ['login' => $compte->getLogin(), 'password' => self::MOT_DE_PASSE]])->getStatusCode());
        MiseEnFileSimulee::panne();
        $reponse = $site->request('POST', '/users/resend-verification', ['json' => [], 'headers' => ['Content-Type' => 'application/ld+json']]);
        $this->assertSame(500, $reponse->getStatusCode());

        $this->assertCompte($compte, $this->evenement());
        $this->assertSansDonneeExclue($this->evenement());
    }

    /**
     * @return iterable<string, array{\Closure(self): int, int}>
     */
    public static function refus(): iterable
    {
        yield 'corps JSON mal formé' => [static fn (self $test): int => $test->client()->request('POST', '/users', ['body' => '{', 'headers' => ['Content-Type' => 'application/ld+json']])->getStatusCode(), 400];
        yield 'connexion au corps mal formé' => [static fn (self $test): int => $test->client()->request('POST', '/login', ['body' => '{', 'headers' => ['Content-Type' => 'application/json']])->getStatusCode(), 400];
        yield 'mauvais mot de passe' => [static fn (self $test): int => $test->connexion('inconnu', 'faux')->getStatusCode(), 401];
        yield 'sans session' => [static fn (self $test): int => $test->client()->request('GET', '/me')->getStatusCode(), 401];
        yield 'droit insuffisant' => [static fn (self $test): int => $test->client(UserFactory::createOne())->request('GET', '/users')->getStatusCode(), 403];
        yield 'adresse inconnue' => [static fn (self $test): int => $test->client()->request('GET', '/nulle-part')->getStatusCode(), 404];
        yield 'méthode refusée' => [static fn (self $test): int => $test->client()->request('PUT', '/login')->getStatusCode(), 405];
        yield 'saisie invalide' => [static fn (self $test): int => $test->post(null, '/users', ['login' => 'a', 'plainPassword' => 'court'])->getStatusCode(), 422];
        yield 'chapitre à virgule, premier suivi' => [static fn (self $test): int => $test->post(UserFactory::createOne(), '/webtoon_users', ['webtoon' => '/webtoons/'.WebtoonFactory::createOne(['publish' => true])->getId(), 'bookmark' => 12.5])->getStatusCode(), 422];
        yield 'chapitre à virgule, suivi existant' => [static function (self $test): int {
            $suivi = WebtoonUserFactory::createOne();

            return $test->patch($suivi->getReader(), '/webtoon_users/'.$suivi->getId(), ['bookmark' => 12.5])->getStatusCode();
        }, 422];
        yield 'trop de demandes' => [static function (self $test): int {
            $test->post(null, '/users/forgot-password', ['email' => 'inconnu@dramatoons.test']);

            return $test->post(null, '/users/forgot-password', ['email' => 'inconnu@dramatoons.test'])->getStatusCode();
        }, 429];
        yield 'lien de validation de l’adresse expiré' => [static function (self $test): int {
            $compte = UserFactory::createOne(['pendingEmail' => 'attente@dramatoons.test']);
            $echeance = time() - 60;
            $jeton = static::getContainer()->get('symfonycasts.verify_email.token_generator')->createToken((string) $compte->getId(), 'attente@dramatoons.test');
            $lien = static::getContainer()->get('symfonycasts.verify_email.uri_signer')
                ->sign('http://localhost/users/verify?'.http_build_query(['expires' => $echeance, 'id' => $compte->getId(), 'token' => $jeton]), $echeance);
            parse_str((string) parse_url($lien, \PHP_URL_QUERY), $parametres);

            return $test->post(null, '/users/verify', $parametres)->getStatusCode();
        }, 400];
        yield 'lien de mot de passe oublié expiré' => [static function (self $test): int {
            $compte = UserFactory::createOne();
            $horloge = self::mockTime();
            $test->post(null, '/users/forgot-password', ['email' => $compte->getEmail()]);
            $jeton = $test->jetonDuMail('/reset-password', $compte->getEmail());
            $horloge->modify('+61 minutes');

            return $test->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe'])->getStatusCode();
        }, 400];
        yield 'lien de mot de passe oublié inconnu' => [static fn (self $test): int => $test->post(null, '/users/reset-password', ['token' => 'inconnu', 'password' => 'nouveau mot de passe'])->getStatusCode(), 404];
    }

    /**
     * @param \Closure(self): int $demande
     */
    #[DataProvider('refus')]
    #[TestDox('Un refus normal n’est pas signalé : $_dataName')]
    public function testRefusNormal(\Closure $demande, int $code): void
    {
        $this->assertSame($code, $demande($this));
        $this->assertRienDeSignale();
    }

    #[TestDox('Un login pris au même instant par un autre compte (409) n’est pas signalé')]
    public function testDoublonEnBase(): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create();
        $autre = UserFactory::createOne();
        $client = $this->client($compte);
        $client->getKernelBrowser()->disableReboot();
        $doctrine = static::getContainer()->get('doctrine');
        $doctrine->getManager()->getEventManager()->addEventListener('preUpdate', new class($doctrine->getConnection(), (int) $autre->getId()) {
            public function __construct(private readonly Connection $connexion, private readonly int $autre) {}

            public function preUpdate(): void
            {
                $this->connexion->update('user', ['login' => 'nouveau-login'], ['id' => $this->autre]);
            }
        });

        $reponse = $client->request('PATCH', '/users/'.$compte->getId(), [
            'json' => ['login' => 'nouveau-login', 'currentPassword' => self::MOT_DE_PASSE],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        $this->assertSame(409, $reponse->getStatusCode());
        $this->assertRienDeSignale();
    }

    #[TestDox('Une base des fuites en panne, sans effet pour le lecteur, est notée dans le journal de sécurité mais pas signalée')]
    public function testBaseDesFuitesEnPanne(): void
    {
        BaseDesFuitesSimulee::panne('erreur');
        $this->assertSame(201, $this->post(null, '/users', ['login' => 'nouveau', 'plainPassword' => self::MOT_DE_PASSE])->getStatusCode());

        $journal = static::getContainer()->get('monolog.handler.securite');
        $this->assertInstanceOf(TestHandler::class, $journal);
        $this->assertTrue($journal->hasRecordThatContains('sans vérification des fuites', Level::Warning));
        $this->assertRienDeSignale();
    }

    #[TestDox('Le titre d’une erreur, recopié dans le mail d’alerte, n’a que son type ; les messages, causes comprises, sont dans le détail')]
    public function testMessageHorsDuTitre(): void
    {
        $preparer = static function (string $message): Event {
            $evenement = Event::createEvent();
            $evenement->setExceptions([
                new ExceptionDataBag(new \RuntimeException($message)),
                new ExceptionDataBag(new \LogicException('Cause')),
            ]);

            return new PreparationErreur(new TokenStorage(), 'http://front.test')($evenement) ?? self::fail('Erreur non envoyée');
        };
        $evenement = $preparer('Duplicate entry lecteur@dramatoons.test');

        $this->assertSame(['RuntimeException', 'LogicException'], array_map(static fn (ExceptionDataBag $exception): string => $exception->getType(), $evenement->getExceptions()));
        $this->assertSame(['', ''], array_map(static fn (ExceptionDataBag $exception): string => $exception->getValue(), $evenement->getExceptions()));
        $this->assertSame("RuntimeException : Duplicate entry lecteur@dramatoons.test\nLogicException : Cause", $evenement->getContexts()['erreur']['message']);
        $this->assertSame($evenement->getFingerprint(), $preparer('Duplicate entry lecteur@dramatoons.test')->getFingerprint());
        $this->assertNotSame($evenement->getFingerprint(), $preparer('Autre panne')->getFingerprint());
    }

    #[TestDox('Un compte connecté illisible n’empêche pas de signaler l’erreur, alors envoyée sans lui')]
    public function testCompteIllisible(): void
    {
        $session = new TokenStorage();
        $session->setInitializer(static fn () => throw new \RuntimeException('Base injoignable'));

        $evenement = new PreparationErreur($session, 'http://front.test')(Event::createEvent());

        $this->assertNotNull($evenement);
        $this->assertNull($evenement->getUser());
        $this->assertArrayNotHasKey('compte', $evenement->getContexts());
    }

    #[TestDox('Une base de données injoignable est signalée une fois, sans le compte connecté')]
    public function testBaseInjoignable(): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create();
        $site = static::createClient([], ['headers' => ['Accept' => 'application/ld+json']]);
        $this->assertSame(200, $site->request('POST', '/session/login', ['json' => ['login' => $compte->getLogin(), 'password' => self::MOT_DE_PASSE]])->getStatusCode());

        $reglages = [$_ENV['DATABASE_URL'] ?? null, $_SERVER['DATABASE_URL'] ?? null];
        // Sinon DAMA rendrait la connexion déjà ouverte, et la base ne serait jamais injoignable
        StaticDriver::setKeepStaticConnections(false);
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'mysql://essai:essai@127.0.0.1:1/essai?serverVersion=12.3.4-MariaDB';
        try {
            $code = $site->request('GET', '/me')->getStatusCode();
        } finally {
            [$_ENV['DATABASE_URL'], $_SERVER['DATABASE_URL']] = $reglages;
            StaticDriver::setKeepStaticConnections(true);
            static::ensureKernelShutdown();
        }

        $this->assertSame(500, $code);
        $evenement = $this->evenement();
        $this->assertNull($evenement->getUser());
        $this->assertArrayNotHasKey('compte', $evenement->getContexts());
        $this->assertSansDonneeExclue($evenement);
    }

    #[TestDox('Une erreur qui arrête PHP (mémoire épuisée) est signalée une seule fois')]
    public function testErreurFatale(): void
    {
        exec(escapeshellarg(\PHP_BINARY).' '.escapeshellarg(\dirname(__DIR__).'/erreur-fatale.php').' 2>/dev/null', $sortie);

        $evenements = json_decode((string) end($sortie), true);
        $this->assertIsArray($evenements, implode("\n", $sortie));
        $this->assertCount(1, $evenements);
        $this->assertStringContainsString('Allowed memory size', $evenements[0]);
    }

    #[TestDox('Une commande qui échoue est signalée, sans la ligne tapée')]
    public function testCommande(): void
    {
        $application = new Application(static::bootKernel());
        $application->setAutoExit(false);
        (new ApplicationTester($application))->run(['command' => 'messenger:consume', 'receivers' => ['file-inconnue-secrete']]);

        $evenement = $this->evenement();
        $this->assertSame('messenger:consume', $evenement->getTags()['console.command']);
        $this->assertSansDonneeExclue($evenement);
    }

    #[TestDox('Une tâche planifiée qui échoue n’est signalée qu’une fois')]
    public function testTachePlanifiee(): void
    {
        $message = new RunCommandMessage('messenger:consume file-inconnue');
        try {
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope($message, [new ReceivedStamp('scheduler_default')]));
            $this->fail('La commande aurait dû échouer');
        } catch (\Throwable $erreur) {
            static::getContainer()->get('event_dispatcher')->dispatch(new WorkerMessageFailedEvent(new Envelope($message), 'scheduler_default', $erreur));
        }

        $this->assertCount(1, SuiviErreursSimule::evenements());
    }

    #[TestDox('Une tâche planifiée qui finit sur un code d’échec, sans erreur, est signalée une fois')]
    public function testTachePlanifieeEnEchecSansErreur(): void
    {
        // Refusée hors de l'environnement dev, par un code d'échec
        $message = new RunCommandMessage('app:test-data');
        try {
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope($message, [new ReceivedStamp('scheduler_default')]));
            $this->fail('La commande aurait dû échouer');
        } catch (\Throwable $erreur) {
            static::getContainer()->get('event_dispatcher')->dispatch(new WorkerMessageFailedEvent(new Envelope($message), 'scheduler_default', $erreur));
        }

        $evenement = $this->evenement();
        $this->assertStringContainsString('exited with code "1"', $evenement->getContexts()['erreur']['message']);
        $this->assertSansDonneeExclue($evenement);
    }

    #[TestDox('Un mail qui ne part à aucun de ses essais est signalé une fois, au dernier, sans le message du serveur de mails')]
    public function testMailAbandonne(): void
    {
        $compte = UserFactory::createOne(['pendingEmail' => 'attente@dramatoons.test']);
        $this->assertSame(204, $this->renvoyerLien($compte)->getStatusCode());
        ServeurMailsSimule::panne();
        $this->assertMailsGardesDeCote(1);

        $evenement = $this->evenement();
        $this->assertNotEmpty($evenement->getExceptions());
        foreach ($evenement->getExceptions() as $exception) {
            $this->assertSame(PreparationErreur::ENVOI_ABANDONNE, $exception->getValue());
        }
        $this->assertSansDonneeExclue($evenement);
    }

    #[TestDox('Un mail parti après un premier échec n’est pas signalé')]
    public function testMailPartiAuSecondEssai(): void
    {
        $compte = UserFactory::createOne(['pendingEmail' => 'attente@dramatoons.test']);
        $this->renvoyerLien($compte);
        ServeurMailsSimule::panne(1);
        $this->assertCount(1, $this->mailsEnvoyes());
        $this->assertRienDeSignale();
    }

    /** Présente $fois fois de plus un jeton de renouvellement déjà utilisé. */
    private function copierUneSession(int $fois = 1, ?\Closure $avantLaCopie = null): void
    {
        $jeton = $this->connexion('lecteur', self::MOT_DE_PASSE)->toArray()['refresh_token'];
        $renouveler = fn (): int => $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]])->getStatusCode();
        $this->assertSame(200, $renouveler());
        null === $avantLaCopie || $avantLaCopie();
        for ($i = 0; $i < $fois; ++$i) {
            $this->assertSame(401, $renouveler());
        }
    }

    #[TestDox('Une copie de session de l’extension est signalée, avec son compte et ce qui peut la causer sans vol')]
    public function testCopieDeSession(): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => 'lecteur']);
        $this->copierUneSession();

        $evenement = $this->evenement();
        $this->assertSame(CopieSessionListener::TITRE, $evenement->getMessage());
        $this->assertCompte($compte, $evenement);
        $this->assertStringContainsString('coupure du réseau', $evenement->getContexts()['session']['explication']);
        $this->assertSansDonneeExclue($evenement);
    }

    #[TestDox('Les alertes d’une même session copiée sont regroupées, celles de deux sessions ne le sont pas')]
    public function testCopiesRegroupeesParSession(): void
    {
        UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => 'lecteur']);
        $this->copierUneSession(2);
        $this->copierUneSession();

        $regroupements = array_map(static fn (Event $evenement): array => $evenement->getFingerprint(), SuiviErreursSimule::evenements());
        $this->assertCount(3, $regroupements);
        $this->assertSame($regroupements[0], $regroupements[1]);
        $this->assertNotSame($regroupements[0], $regroupements[2]);
    }

    #[TestDox('Une copie de session dont le compte n’est plus trouvé est signalée avec le login seul')]
    public function testCopieDeSessionSansCompte(): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => 'lecteur']);
        $this->copierUneSession(1, fn () => static::getContainer()->get('doctrine')->getConnection()->update('user', ['login' => 'renomme'], ['id' => $compte->getId()]));

        $evenement = $this->evenement();
        $this->assertNull($evenement->getUser());
        $this->assertSame(['login' => 'lecteur'], $evenement->getContexts()['compte']);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function reglagesSansSuivi(): iterable
    {
        yield 'outil non réglé' => [null];
        yield 'outil injoignable' => ['http://cle@127.0.0.1:1/1'];
    }

    #[DataProvider('reglagesSansSuivi')]
    #[TestDox('La réponse d’une erreur 500 ne change pas : $_dataName')]
    public function testReponseInchangee(?string $dsn): void
    {
        $inscrire = function (?string $dsn, bool $remplacer): array {
            MiseEnFileSimulee::reinitialiser();
            $client = $this->client();
            $client->getKernelBrowser()->disableReboot();
            if ($remplacer) {
                static::getContainer()->get(Sentry::class)->bindClient(ClientBuilder::create(['dsn' => $dsn, 'default_integrations' => false, 'http_connect_timeout' => 1, 'http_timeout' => 2])->getClient());
            }
            MiseEnFileSimulee::panne();
            $reponse = $client->request('POST', '/users', [
                'json' => ['login' => $remplacer ? 'second' : 'premier', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE],
                'headers' => ['Content-Type' => 'application/ld+json'],
            ]);
            $corps = $reponse->toArray(false);
            unset($corps['@id'], $corps['trace']);

            return [$reponse->getStatusCode(), $corps];
        };

        $temoin = $inscrire(null, false);
        $this->assertCount(1, SuiviErreursSimule::evenements());
        $this->assertSame($temoin, $inscrire($dsn, true));
        $this->assertSame(500, $temoin[0]);
        $this->assertCount(1, SuiviErreursSimule::evenements());
    }
}
