<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\RefreshToken;
use App\Entity\User;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Déconnexion de l’extension : son jeton de renouvellement est révoqué')]
final class DeconnexionExtensionTest extends ApiTestCase
{
    private const DEJA_INVALIDE = [200, ['code' => 200, 'message' => 'The supplied refresh_token is already invalid.']];

    private User $lecteur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lecteur = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
    }

    /** @return array{token: string, refresh_token: string} */
    private function connexionExtension(): array
    {
        $connexion = $this->connexion('lecteur', 'secret')->toArray();

        return ['token' => $connexion['token'], 'refresh_token' => $connexion['refresh_token']];
    }

    private function renouveler(string $jeton): ResponseInterface
    {
        return $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]]);
    }

    private function invalider(string $jeton, ?string $jetonDAcces = null): ResponseInterface
    {
        return $this->client()->request('POST', '/token/invalidate', ['json' => ['refresh_token' => $jeton], 'auth_bearer' => $jetonDAcces]);
    }

    private function nombreDeSessions(): int
    {
        return static::getContainer()->get('doctrine')->getRepository(RefreshToken::class)->count([]);
    }

    #[TestDox('Le jeton révoqué est supprimé, puis refusé au renouvellement')]
    public function testJetonRevoque(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];

        $this->assertSame(
            [200, ['code' => 200, 'message' => 'The supplied refresh_token has been invalidated.']],
            $this->reponseComparable($this->invalider($jeton)),
        );

        $this->assertSame(0, $this->nombreDeSessions());
        $this->assertSame(401, $this->renouveler($jeton)->getStatusCode());
    }

    #[TestDox('Avec le jeton d’accès de la session : révoquée de la même façon')]
    public function testAvecSonJetonDAcces(): void
    {
        $session = $this->connexionExtension();

        $this->assertSame(200, $this->invalider($session['refresh_token'], $session['token'])->getStatusCode());

        $this->assertSame(0, $this->nombreDeSessions());
        $this->assertSame(401, $this->renouveler($session['refresh_token'])->getStatusCode());
    }

    #[TestDox('Avec le jeton d’accès d’un autre compte : répond « déjà invalide », sans rien révoquer')]
    public function testAvecLeJetonDAccesDUnAutreCompte(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'autre']);
        $autre = $this->connexion('autre', 'secret')->toArray();

        $this->assertSame(self::DEJA_INVALIDE, $this->reponseComparable($this->invalider($jeton, $autre['token'])));

        $this->assertSame(200, $this->renouveler($jeton)->getStatusCode());
    }

    #[TestDox('Avec un jeton d’accès expiré : 401, sans rien révoquer')]
    public function testAvecUnJetonDAccesExpire(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];
        $expire = static::getContainer()->get(JWTEncoderInterface::class)->encode(['username' => 'lecteur', 'exp' => time() - 3600]);

        $this->assertSame(
            [401, ['code' => 401, 'message' => 'Expired JWT Token']],
            $this->reponseComparable($this->invalider($jeton, $expire)),
        );
        $this->assertSame(1, $this->nombreDeSessions());
    }

    #[TestDox('Déconnexion de l’extension (renouveler puis révoquer) : une copie jamais utilisée est refusée ensuite')]
    public function testCopieJamaisUtilisee(): void
    {
        $copie = $this->connexionExtension()['refresh_token'];

        $nouveau = $this->renouveler($copie)->toArray()['refresh_token'];
        $this->assertSame(200, $this->invalider($nouveau)->getStatusCode());

        $this->assertSame(401, $this->renouveler($copie)->getStatusCode());
        $this->assertSame(401, $this->renouveler($nouveau)->getStatusCode());
        $this->assertSame(0, $this->nombreDeSessions());
    }

    #[TestDox('Déconnexion de l’extension : une copie qui a déjà renouvelé la session est coupée par le renouvellement, ce que la révocation seule ne fait pas')]
    public function testCopieDejaUtilisee(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];
        $intrus = $this->renouveler($jeton)->toArray()['refresh_token'];

        $this->assertSame(200, $this->invalider($jeton)->getStatusCode());
        $this->assertSame(1, $this->nombreDeSessions());

        $this->assertSame(401, $this->renouveler($jeton)->getStatusCode());
        $this->assertSame(401, $this->renouveler($intrus)->getStatusCode());
        $this->assertSame(0, $this->nombreDeSessions());
    }

    #[TestDox('Les autres sessions du compte restent ouvertes : l’extension d’un autre navigateur et le site')]
    public function testAutresSessionsIntactes(): void
    {
        $autreNavigateur = $this->connexionExtension();
        $site = static::createClient([], ['headers' => ['Accept' => 'application/ld+json']]);
        $this->assertSame(200, $site->request('POST', '/session/login', ['json' => ['login' => 'lecteur', 'password' => 'secret']])->getStatusCode());

        $this->assertSame(200, $this->invalider($this->connexionExtension()['refresh_token'])->getStatusCode());

        $this->assertSame(200, $this->client()->request('GET', '/me', ['auth_bearer' => $autreNavigateur['token']])->getStatusCode());
        $this->assertSame(200, $this->renouveler($autreNavigateur['refresh_token'])->getStatusCode());
        $site->getKernelBrowser()->getKernel()->shutdown();
        $this->assertSame(200, $site->request('GET', '/me')->getStatusCode());
    }

    #[TestDox('Un jeton inconnu reçoit la même réponse 200 qu’un jeton déjà révoqué, sans trace dans le journal de sécurité')]
    public function testJetonInconnu(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];
        $this->invalider($jeton);

        $this->assertSame(self::DEJA_INVALIDE, $this->reponseComparable($this->invalider($jeton)));
        $this->assertSame(self::DEJA_INVALIDE, $this->reponseComparable($this->invalider(bin2hex(random_bytes(64)))));
        $journal = static::getContainer()->get('monolog.handler.securite');
        $this->assertInstanceOf(TestHandler::class, $journal);
        $this->assertSame([], $journal->getRecords());
    }

    #[TestDox('Sans jeton de renouvellement : 400 ; en GET : 405, sans rien révoquer')]
    public function testRequetesInvalides(): void
    {
        $jeton = $this->connexionExtension()['refresh_token'];

        $this->assertSame(
            [400, ['code' => 400, 'message' => 'No refresh_token found.']],
            $this->reponseComparable($this->client()->request('POST', '/token/invalidate', ['json' => new \stdClass()])),
        );
        $this->assertSame(405, $this->client()->request('GET', '/token/invalidate?refresh_token='.$jeton)->getStatusCode());

        $this->assertSame(1, $this->nombreDeSessions());
    }

    /** @param array<string, mixed> $modification */
    #[TestDox('Un changement du compte envoyé avec un jeton répond comme avant et coupe l’extension')]
    #[TestWith([['plainPassword' => 'nouveau mot de passe']], 'mot de passe')]
    #[TestWith([['login' => 'nouveau-login']], 'login')]
    public function testChangementDuCompteAvecUnJeton(array $modification): void
    {
        $session = $this->connexionExtension();

        $reponse = $this->client()->request('PATCH', '/users/'.$this->lecteur->getId(), [
            'auth_bearer' => $session['token'],
            'json' => $modification + ['currentPassword' => 'secret'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame($this->lecteur->getId(), $reponse->toArray()['id']);
        $this->assertSame(401, $this->renouveler($session['refresh_token'])->getStatusCode());
    }

    #[TestDox('La suppression de son compte envoyée avec un jeton répond comme avant et coupe l’extension')]
    public function testSuppressionDuCompteAvecUnJeton(): void
    {
        $session = $this->connexionExtension();

        $reponse = $this->client()->request('POST', '/users/'.$this->lecteur->getId().'/suppression', [
            'auth_bearer' => $session['token'],
            'json' => ['currentPassword' => 'secret'],
        ]);

        $this->assertSame(204, $reponse->getStatusCode());
        $this->assertSame(401, $this->renouveler($session['refresh_token'])->getStatusCode());
    }
}
