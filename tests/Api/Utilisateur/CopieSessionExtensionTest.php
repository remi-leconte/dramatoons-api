<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\RefreshToken;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestDox;

#[TestDox('Session de l’extension : un jeton de renouvellement déjà utilisé et présenté de nouveau coupe sa session')]
final class CopieSessionExtensionTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
    }

    /** @return array{token: string, refresh_token: string} */
    private function connexionExtension(): array
    {
        $connexion = $this->connexion('lecteur', 'secret')->toArray();

        return ['token' => $connexion['token'], 'refresh_token' => $connexion['refresh_token']];
    }

    /** @return array{int, array<string, mixed>} */
    private function renouveler(string $jeton): array
    {
        $reponse = $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]]);

        return [$reponse->getStatusCode(), $reponse->toArray(false)];
    }

    /**
     * Traces écrites par la dernière requête dans le journal de sécurité.
     *
     * @return list<LogRecord>
     */
    private function journal(): array
    {
        $journal = static::getContainer()->get('monolog.handler.securite');
        $this->assertInstanceOf(TestHandler::class, $journal);

        return $journal->getRecords();
    }

    private function assertCopieNotee(int $sessionsCoupees): void
    {
        $traces = $this->journal();
        $this->assertCount(1, $traces);
        $this->assertSame(Level::Warning, $traces[0]->level);
        $this->assertSame(['login' => 'lecteur', 'sessions_coupees' => $sessionsCoupees], $traces[0]->context);
        // Rien d'autre dans la ligne écrite au journal, adresse IP comprise
        $this->assertSame([], $traces[0]->extra);
        $this->assertStringNotContainsString('127.0.0.1', $traces[0]->message);
    }

    #[TestDox('Un jeton déjà utilisé et présenté de nouveau est refusé, coupe la session et laisse une trace (login, nombre de sessions coupées) ; le jeton issu du premier renouvellement est refusé à son tour. L’API ne sait pas qui a renouvelé le premier : l’extension (puis une copie présentée) ou une copie (puis l’extension) sont coupées de la même façon')]
    public function testReutilisation(): void
    {
        $initial = $this->connexionExtension()['refresh_token'];
        [$code, $premier] = $this->renouveler($initial);
        $this->assertSame(200, $code);
        $this->assertSame([], $this->journal());

        [$code] = $this->renouveler($initial);
        $this->assertSame(401, $code);
        $this->assertCopieNotee(1);

        [$code] = $this->renouveler($premier['refresh_token']);
        $this->assertSame(401, $code);
    }

    #[TestDox('Une session coupée pour réutilisation laisse connectées les autres sessions du compte : l’extension d’un autre navigateur et le site')]
    public function testAutresSessionsIntactes(): void
    {
        $autreNavigateur = $this->connexionExtension();
        $site = static::createClient([], ['headers' => ['Accept' => 'application/ld+json']]);
        $this->assertSame(200, $site->request('POST', '/session/login', ['json' => ['login' => 'lecteur', 'password' => 'secret']])->getStatusCode());

        $initial = $this->connexionExtension()['refresh_token'];
        $this->renouveler($initial);
        [$code] = $this->renouveler($initial);
        $this->assertSame(401, $code);

        [$code, $renouvellement] = $this->renouveler($autreNavigateur['refresh_token']);
        $this->assertSame(200, $code);
        $this->assertSame(200, $this->client()->request('GET', '/me', ['auth_bearer' => $renouvellement['token']])->getStatusCode());

        $site->getKernelBrowser()->getKernel()->shutdown();
        $this->assertSame(200, $site->request('GET', '/me')->getStatusCode());
    }

    #[TestDox('Des renouvellements successifs normaux ne coupent rien et ne laissent aucune trace')]
    public function testRenouvellementsNormaux(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];
        for ($i = 0; $i < 3; ++$i) {
            [$code, $renouvellement] = $this->renouveler($jeton);
            $this->assertSame(200, $code);
            $this->assertSame([], $this->journal());
            $jeton = $renouvellement['refresh_token'];
        }
        $this->assertSame(200, $this->client()->request('GET', '/me', ['auth_bearer' => $renouvellement['token']])->getStatusCode());
    }

    #[TestDox('Un jeton inconnu est refusé sans couper la session ni laisser de trace')]
    public function testJetonInconnu(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];

        [$code] = $this->renouveler(bin2hex(random_bytes(64)));
        $this->assertSame(401, $code);
        $this->assertSame([], $this->journal());

        [$code] = $this->renouveler($jeton);
        $this->assertSame(200, $code);
    }

    #[TestDox('Un jeton expiré (15 jours sans usage, ou session arrivée à ses 60 jours) est refusé sans laisser de trace')]
    public function testJetonExpire(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];
        $doctrine = static::getContainer()->get('doctrine');
        $doctrine->getRepository(RefreshToken::class)->findOneBy(['refreshToken' => $jeton])
            ->setValid(new \DateTimeImmutable('-1 minute'))->setFamilyValid(new \DateTimeImmutable('-1 minute'));
        $doctrine->getManager()->flush();

        [$code] = $this->renouveler($jeton);
        $this->assertSame(401, $code);
        $this->assertSame([], $this->journal());
    }
}
