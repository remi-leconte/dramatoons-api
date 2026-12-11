<?php

namespace App\Tests\Api\Utilisateur;

use ApiPlatform\Test\Client;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Tentatives de connexion : 5 échecs par minute pour un login depuis une IP, 25 pour une IP, comptés ensemble sur le site et l’extension')]
final class TentativesConnexionTest extends ApiTestCase
{
    private const IP = '203.0.113.10';
    private const AUTRE_IP = '198.51.100.20';

    /** Un navigateur ou une extension à cette IP : un client qui garde ses cookies d'une requête à l'autre. */
    private function poste(string $ip = self::IP): Client
    {
        return static::createClient([], ['headers' => ['Accept' => 'application/json', 'REMOTE_ADDR' => $ip]]);
    }

    private function site(string $login, string $motDePasse, string $ip = self::IP, ?Client $poste = null): ResponseInterface
    {
        return ($poste ?? $this->poste($ip))->request('POST', '/session/login', ['json' => ['login' => $login, 'password' => $motDePasse]]);
    }

    private function extension(string $login, string $motDePasse, string $ip = self::IP): ResponseInterface
    {
        return $this->poste($ip)->request('POST', '/login', ['json' => ['login' => $login, 'password' => $motDePasse]]);
    }

    private function echecs(int $nombre, string $login, string $ip = self::IP): void
    {
        for ($i = 0; $i < $nombre; ++$i) {
            $this->assertSame(401, $this->site($login, 'faux', $ip)->getStatusCode(), 'Échec n° '.($i + 1));
        }
    }

    private function assertBloque(ResponseInterface $reponse): void
    {
        $this->assertSame(429, $reponse->getStatusCode());
        $this->assertSame('60', $reponse->getHeaders(false)['retry-after'][0] ?? null);
        $this->assertSame(429, $reponse->toArray(false)['code']);
        // Symfony efface « se souvenir de moi » à tout refus de connexion ; aucun cookie n'est posé
        foreach ($reponse->getHeaders(false)['set-cookie'] ?? [] as $cookie) {
            $this->assertStringStartsWith('REMEMBERME=deleted;', $cookie);
        }
        $this->assertArrayNotHasKey('token', $reponse->toArray(false));
    }

    #[TestDox('Après 5 échecs sur le site, le 6e essai est refusé (429, Retry-After) même avec le bon mot de passe, sur le site comme dans l’extension')]
    public function testBlocageApresCinqEchecs(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();

        $this->echecs(5, $utilisateur->getLogin());

        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret'));
        $this->assertBloque($this->extension($utilisateur->getLogin(), 'secret'));
    }

    #[TestDox('Après 5 échecs dans l’extension, le 6e essai est refusé (429) même avec le bon mot de passe, dans l’extension comme sur le site')]
    public function testBlocageDansLExtension(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();

        for ($i = 0; $i < 5; ++$i) {
            $this->assertSame(401, $this->extension($utilisateur->getLogin(), 'faux')->getStatusCode());
        }

        $this->assertBloque($this->extension($utilisateur->getLogin(), 'secret'));
        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret'));
    }

    #[TestDox('Les échecs du site et de l’extension s’additionnent : 3 sur le site et 2 dans l’extension bloquent les deux')]
    public function testCompteurCommun(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();

        $this->echecs(3, $utilisateur->getLogin());
        $this->assertSame(401, $this->extension($utilisateur->getLogin(), 'faux')->getStatusCode());
        $this->assertSame(401, $this->extension($utilisateur->getLogin(), 'faux')->getStatusCode());

        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret'));
        $this->assertBloque($this->extension($utilisateur->getLogin(), 'secret'));
    }

    #[TestDox('Le blocage ne vise que ce login depuis cette IP : le même login depuis une autre IP, et un autre login depuis cette IP, se connectent')]
    public function testBlocageCible(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $autre = UserFactory::new()->avecMotDePasse('secret')->create();
        $this->echecs(5, $utilisateur->getLogin());

        $this->assertSame(200, $this->site($utilisateur->getLogin(), 'secret', self::AUTRE_IP)->getStatusCode());
        $this->assertSame(200, $this->extension($utilisateur->getLogin(), 'secret', self::AUTRE_IP)->getStatusCode());
        $this->assertSame(200, $this->site($autre->getLogin(), 'secret')->getStatusCode());
    }

    #[TestDox('En IPv6, un même réseau /64 compte comme une seule adresse : changer d’adresse dans son réseau ne contourne pas le blocage')]
    public function testReseauIpv6(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $this->echecs(5, $utilisateur->getLogin(), '2001:db8:1:1::1');

        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret', '2001:db8:1:1::2'));
        $this->assertSame(200, $this->site($utilisateur->getLogin(), 'secret', '2001:db8:1:2::1')->getStatusCode());
    }

    #[TestDox('Un X-Forwarded-For écrit par le client ne change pas l’IP comptée : il ne contourne pas le blocage')]
    public function testEnTeteForwardedIgnore(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $this->echecs(5, $utilisateur->getLogin());

        $reponse = static::createClient([], ['headers' => ['Accept' => 'application/json', 'REMOTE_ADDR' => self::IP, 'X-Forwarded-For' => self::AUTRE_IP]])
            ->request('POST', '/session/login', ['json' => ['login' => $utilisateur->getLogin(), 'password' => 'secret']]);

        $this->assertBloque($reponse);
    }

    #[TestDox('Une connexion réussie remet le compteur du login à zéro : 4 échecs, une connexion, puis de nouveau 5 essais')]
    public function testConnexionReussieRemetAZero(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();

        $this->echecs(4, $utilisateur->getLogin());
        $this->assertSame(200, $this->site($utilisateur->getLogin(), 'secret')->getStatusCode());

        $this->echecs(4, $utilisateur->getLogin());
        $this->assertSame(200, $this->extension($utilisateur->getLogin(), 'secret')->getStatusCode(), '5e essai après la remise à zéro');
        $this->echecs(5, $utilisateur->getLogin());
        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret'));
    }

    #[TestDox('25 échecs depuis une IP sur des logins différents bloquent tout autre login depuis cette IP, pas depuis une autre')]
    public function testBlocageDeLIp(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();

        for ($i = 0; $i < 25; ++$i) {
            $this->echecs(1, 'inconnu-'.$i);
        }

        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret'));
        $this->assertBloque($this->extension($utilisateur->getLogin(), 'secret'));
        $this->assertSame(200, $this->site($utilisateur->getLogin(), 'secret', self::AUTRE_IP)->getStatusCode());
    }

    #[TestDox('Une connexion réussie ne vide pas le compteur de l’IP : 24 échecs, une connexion, et le suivant est bloqué')]
    public function testConnexionReussieGardeLeCompteurDeLIp(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();

        for ($i = 0; $i < 24; ++$i) {
            $this->echecs(1, 'inconnu-'.$i);
        }
        $this->assertSame(200, $this->site($utilisateur->getLogin(), 'secret')->getStatusCode());
        $this->echecs(1, 'inconnu-24');

        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret'));
    }

    #[TestDox('Pendant un blocage de son login depuis son IP, l’extension déjà connectée continue : requêtes et renouvellement du jeton')]
    public function testExtensionConnecteeNonBloquee(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $connexion = $this->extension($utilisateur->getLogin(), 'secret')->toArray();
        $this->echecs(5, $utilisateur->getLogin());
        $this->assertBloque($this->extension($utilisateur->getLogin(), 'secret'));

        $requete = $this->poste()->request('GET', '/me', ['auth_bearer' => $connexion['token']]);
        $this->assertSame(200, $requete->getStatusCode());

        $renouvellement = $this->poste()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $connexion['refresh_token']]]);
        $this->assertSame(200, $renouvellement->getStatusCode());
        $this->assertSame(200, $this->poste()->request('GET', '/me', ['auth_bearer' => $renouvellement->toArray()['token']])->getStatusCode());
    }

    #[TestDox('Pendant un blocage de son login depuis son IP, la session du site déjà ouverte continue')]
    public function testSessionDuSiteNonBloquee(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->poste();
        $this->assertSame(200, $this->site($utilisateur->getLogin(), 'secret', poste: $navigateur)->getStatusCode());
        $this->echecs(5, $utilisateur->getLogin());
        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret'));

        $navigateur->getKernelBrowser()->getKernel()->shutdown();
        $this->assertSame(200, $navigateur->request('GET', '/me')->getStatusCode());
    }

    #[TestDox('Pendant un blocage de son login depuis son IP, la reconnexion par « se souvenir de moi » d’un navigateur sans session passe, et garde son cookie')]
    public function testSeSouvenirPendantUnBlocage(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->poste();
        $this->assertSame(200, $this->site($utilisateur->getLogin(), 'secret', poste: $navigateur)->getStatusCode());
        $cookie = $navigateur->getKernelBrowser()->getCookieJar()->get('REMEMBERME');
        $this->assertNotNull($cookie);
        $this->echecs(5, $utilisateur->getLogin());
        $this->assertBloque($this->site($utilisateur->getLogin(), 'secret'));

        // Le même navigateur, sa session perdue : il ne garde que « se souvenir de moi »
        $sansSession = $this->poste();
        $sansSession->getKernelBrowser()->getCookieJar()->set($cookie);
        $this->assertSame(200, $sansSession->request('GET', '/me')->getStatusCode());
        $this->assertNotNull($sansSession->getKernelBrowser()->getCookieJar()->get('REMEMBERME'), 'Cookie gardé');
    }
}
