<?php

namespace App\Tests\Api\Utilisateur;

use ApiPlatform\Test\Client;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Mise à jour à la connexion d’un mot de passe haché avec un réglage plus ancien que le réglage actuel')]
final class MiseAJourEmpreinteTest extends ApiTestCase
{
    // Le réglage actuel des tests est le coût 4 (security.yaml, when@test) : tout autre coût est à mettre à jour
    private const COUT_ACTUEL = 4;

    private function utilisateurAncienReglage(): User
    {
        return UserFactory::new()->create(['password' => password_hash('secret', \PASSWORD_BCRYPT, ['cost' => self::COUT_ACTUEL + 1])]);
    }

    private function hashEnBase(User $utilisateur): string
    {
        return (string) static::getContainer()->get(Connection::class)->fetchOne('SELECT password FROM user WHERE id = ?', [$utilisateur->getId()]);
    }

    private function assertReglageActuel(string $hash): void
    {
        $this->assertSame(self::COUT_ACTUEL, password_get_info($hash)['options']['cost'] ?? null);
        $this->assertTrue(password_verify('secret', $hash));
    }

    /** Un navigateur : un client qui garde ses cookies d'une requête à l'autre. */
    private function navigateur(): Client
    {
        return static::createClient([], ['headers' => ['Accept' => 'application/ld+json']]);
    }

    private function connexionSite(Client $navigateur, User $utilisateur, string $motDePasse = 'secret'): ResponseInterface
    {
        return $navigateur->request('POST', '/session/login', ['json' => ['login' => $utilisateur->getLogin(), 'password' => $motDePasse]]);
    }

    // Noyau arrêté avant la requête : le compte est relu en base, comme dans une vraie requête
    private function me(Client $navigateur): int
    {
        $navigateur->getKernelBrowser()->getKernel()->shutdown();

        return $navigateur->request('GET', '/me')->getStatusCode();
    }

    #[TestDox('Connexion du site avec le bon mot de passe : acceptée, hash mis au réglage actuel, puis nouvelle connexion acceptée')]
    public function testConnexionSite(): void
    {
        $utilisateur = $this->utilisateurAncienReglage();

        $this->assertSame(200, $this->connexionSite($this->navigateur(), $utilisateur)->getStatusCode());
        $this->assertReglageActuel($this->hashEnBase($utilisateur));

        $this->assertSame(200, $this->connexionSite($this->navigateur(), $utilisateur)->getStatusCode());
    }

    #[TestDox('Connexion de l’extension avec le bon mot de passe : acceptée, hash mis au réglage actuel, puis nouvelle connexion acceptée')]
    public function testConnexionExtension(): void
    {
        $utilisateur = $this->utilisateurAncienReglage();

        $this->connexion($utilisateur->getLogin(), 'secret');
        $this->assertResponseIsSuccessful();
        $this->assertReglageActuel($this->hashEnBase($utilisateur));

        $this->connexion($utilisateur->getLogin(), 'secret');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Un hash déjà au réglage actuel n’est pas réécrit, sur le site comme dans l’extension')]
    public function testReglageDejaActuel(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $avant = $this->hashEnBase($utilisateur);

        $this->assertSame(200, $this->connexionSite($this->navigateur(), $utilisateur)->getStatusCode());
        $this->connexion($utilisateur->getLogin(), 'secret');
        $this->assertResponseIsSuccessful();

        $this->assertSame($avant, $this->hashEnBase($utilisateur));
    }

    #[TestDox('Un mauvais mot de passe est refusé sans réécrire le hash, sur le site comme dans l’extension')]
    public function testMauvaisMotDePasse(): void
    {
        $utilisateur = $this->utilisateurAncienReglage();
        $avant = $this->hashEnBase($utilisateur);

        $this->assertSame(401, $this->connexionSite($this->navigateur(), $utilisateur, 'mauvais')->getStatusCode());
        $this->connexion($utilisateur->getLogin(), 'mauvais');
        $this->assertResponseStatusCodeSame(401);

        $this->assertSame($avant, $this->hashEnBase($utilisateur));
    }

    #[TestDox('Après la mise à jour, le compte enregistré dans une session du site d’avant ne correspond plus : Symfony ferme ces sessions, comme après un nouveau mot de passe')]
    public function testSessionsDuSite(): void
    {
        $utilisateur = $this->utilisateurAncienReglage();
        // Toute connexion met le hash à jour : une session du site d'avant se reproduit par le compte qu'elle enregistre
        $enSession = unserialize(serialize(static::getContainer()->get(UserRepository::class)->find($utilisateur->getId())));
        static::ensureKernelShutdown();

        $navigateur = $this->navigateur();
        $this->assertSame(200, $this->connexionSite($navigateur, $utilisateur)->getStatusCode());

        $this->assertSame(200, $this->me($navigateur));
        $relu = static::getContainer()->get(UserRepository::class)->find($utilisateur->getId());
        $this->assertInstanceOf(User::class, $enSession);
        $this->assertInstanceOf(User::class, $relu);
        $this->assertFalse($enSession->isEqualTo($relu));
    }

    #[TestDox('Après la mise à jour, un cookie « se souvenir de moi » émis avant sur un autre navigateur ne reconnecte plus')]
    public function testSeSouvenirDuSite(): void
    {
        $utilisateur = $this->utilisateurAncienReglage();
        // Une vraie connexion met le hash à jour avant de poser le cookie : on fabrique celui qu'un navigateur aurait reçu avant
        $compte = static::getContainer()->get(UserRepository::class)->find($utilisateur->getId());
        $this->assertInstanceOf(User::class, $compte);
        $echeance = time() + 3600;
        $signature = static::getContainer()->get('security.authenticator.remember_me_signature_hasher.main')->computeSignatureHash($compte, $echeance);
        $cookie = new Cookie('REMEMBERME', (new RememberMeDetails($compte->getUserIdentifier(), $echeance, $signature))->toString());
        static::ensureKernelShutdown();

        $avant = $this->navigateur();
        $avant->getKernelBrowser()->getCookieJar()->set($cookie);
        $this->assertSame(200, $this->me($avant), 'Le cookie fabriqué doit reconnecter avant la mise à jour');

        $this->assertSame(200, $this->connexionSite($this->navigateur(), $utilisateur)->getStatusCode());
        $this->assertReglageActuel($this->hashEnBase($utilisateur));

        $apres = $this->navigateur();
        $apres->getKernelBrowser()->getCookieJar()->set($cookie);
        $this->assertSame(401, $this->me($apres));
    }

    #[TestDox('Le cookie « se souvenir de moi » posé par la connexion qui met le hash à jour reconnecte ce navigateur après la perte de sa session')]
    public function testSeSouvenirDuNavigateurQuiSeConnecte(): void
    {
        $utilisateur = $this->utilisateurAncienReglage();
        $navigateur = $this->navigateur();
        $this->assertSame(200, $this->connexionSite($navigateur, $utilisateur)->getStatusCode());
        $this->assertReglageActuel($this->hashEnBase($utilisateur));
        $cookie = $navigateur->getKernelBrowser()->getCookieJar()->get('REMEMBERME');
        $this->assertNotNull($cookie);

        $sansSession = $this->navigateur();
        $sansSession->getKernelBrowser()->getCookieJar()->set($cookie);
        $this->assertSame(200, $this->me($sansSession));
    }

    #[TestDox('Après la mise à jour, l’extension reste connectée')]
    public function testSessionExtension(): void
    {
        $utilisateur = $this->utilisateurAncienReglage();
        $extension = $this->connexion($utilisateur->getLogin(), 'secret')->toArray();
        // Cette connexion a mis le hash à jour : remis à l'ancien réglage pour que la connexion du site le mette à jour
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE user SET password = ? WHERE id = ?', [
            password_hash('secret', \PASSWORD_BCRYPT, ['cost' => self::COUT_ACTUEL + 1]),
            $utilisateur->getId(),
        ]);

        $this->assertSame(200, $this->connexionSite($this->navigateur(), $utilisateur)->getStatusCode());
        $this->assertReglageActuel($this->hashEnBase($utilisateur));

        $this->client()->request('GET', '/me', ['auth_bearer' => $extension['token']]);
        $this->assertResponseIsSuccessful();
        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $extension['refresh_token']]]);
        $this->assertResponseIsSuccessful();
    }
}
