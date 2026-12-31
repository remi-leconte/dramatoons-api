<?php

namespace App\Tests\Api\Utilisateur;

use ApiPlatform\Test\Client;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\MiseEnFileSimulee;
use App\Tests\ServeurMailsSimule;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Session du site : connexion par cookie (POST /session/login), « se souvenir de moi », déconnexion et coupures')]
final class SessionSiteTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    private const QUINZE_JOURS = 15 * 24 * 3600;

    /** Un navigateur : un client qui garde ses cookies d'une requête à l'autre. */
    private function navigateur(): Client
    {
        return static::createClient([], ['headers' => ['Accept' => 'application/ld+json']]);
    }

    private function connexionSite(Client $navigateur, string $login, string $motDePasse): ResponseInterface
    {
        return $navigateur->request('POST', '/session/login', ['json' => ['login' => $login, 'password' => $motDePasse]]);
    }

    private function navigateurConnecte(User $utilisateur): Client
    {
        $navigateur = $this->navigateur();
        $this->assertSame(200, $this->connexionSite($navigateur, $utilisateur->getLogin(), 'secret')->getStatusCode());

        return $navigateur;
    }

    private function seSouvenir(Client $navigateur): ?Cookie
    {
        return $navigateur->getKernelBrowser()->getCookieJar()->get('REMEMBERME');
    }

    /** Le même navigateur après la perte de sa session (fermeture, session expirée) : il ne garde que « se souvenir de moi ». */
    private function sansSession(Client $navigateur): Client
    {
        $cookie = $this->seSouvenir($navigateur);
        $this->assertNotNull($cookie, 'Pas de cookie « se souvenir de moi »');
        $nouveau = $this->navigateur();
        $nouveau->getKernelBrowser()->getCookieJar()->set($cookie);

        return $nouveau;
    }

    /**
     * Comme une vraie requête, qui relit le compte en base : un client neuf, pas encore utilisé, garde sinon en mémoire
     * le compte tel que Foundry le lui a lu, d'avant un changement fait par un autre client.
     */
    private function me(Client $navigateur): ResponseInterface
    {
        $navigateur->getKernelBrowser()->getKernel()->shutdown();

        return $navigateur->request('GET', '/me');
    }

    private function assertConnecte(Client $navigateur, ?string $login = null): void
    {
        $reponse = $this->me($navigateur);
        $this->assertSame(200, $reponse->getStatusCode());
        if (null !== $login) {
            $this->assertSame($login, $reponse->toArray()['username']);
        }
    }

    private function assertDeconnecte(Client $navigateur): void
    {
        $this->assertSame(401, $this->me($navigateur)->getStatusCode());
    }

    /**
     * @param array<string, mixed> $donnees
     */
    private function patchSite(Client $navigateur, User $utilisateur, array $donnees): void
    {
        $reponse = $navigateur->request('PATCH', '/users/'.$utilisateur->getId(), [
            'json' => $donnees,
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        $this->assertSame(200, $reponse->getStatusCode());
    }

    private function effacerDerniereConnexion(User $utilisateur): void
    {
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE user SET lastLogin = NULL WHERE id = ?', [$utilisateur->getId()]);
    }

    private function derniereConnexion(User $utilisateur): ?\DateTimeInterface
    {
        static::ensureKernelShutdown();

        return static::getContainer()->get(UserRepository::class)->find($utilisateur->getId())?->getLastLogin();
    }

    #[TestDox('La connexion renvoie le compte, sans aucun jeton, et pose des cookies httpOnly, SameSite=Strict ; la dernière connexion est enregistrée')]
    public function testConnexion(): void
    {
        $utilisateur = UserFactory::new()->moderateur()->avecMotDePasse('secret')->create(['lastLogin' => null]);
        $navigateur = $this->navigateur();

        $reponse = $this->connexionSite($navigateur, $utilisateur->getLogin(), 'secret');

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['user' => [
            'id' => $utilisateur->getId(),
            'login' => $utilisateur->getLogin(),
            'roles' => ['ROLE_MODO', 'ROLE_USER'],
            'verified' => true,
        ]], $reponse->toArray());

        $cookies = $reponse->getHeaders()['set-cookie'];
        $this->assertCount(2, $cookies, 'Un cookie de session et un cookie « se souvenir de moi »');
        foreach ($cookies as $cookie) {
            $this->assertStringContainsStringIgnoringCase('httponly', $cookie);
            $this->assertStringContainsStringIgnoringCase('samesite=strict', $cookie);
        }

        $this->assertConnecte($navigateur, $utilisateur->getLogin());
        $this->assertNotNull(static::getContainer()->get(UserRepository::class)->find($utilisateur->getId())?->getLastLogin());
    }

    #[TestDox('Connexion refusée : mauvais mot de passe, email au lieu du login, compte désactivé (message et type seulement avec le bon mot de passe), avec les messages de /login')]
    public function testConnexionRefusee(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $desactive = UserFactory::new()->avecMotDePasse('secret')->create(['publish' => false]);

        foreach ([[$utilisateur->getLogin(), 'faux'], [$utilisateur->getEmail(), 'secret'], [$desactive->getLogin(), 'faux']] as [$login, $motDePasse]) {
            $navigateur = $this->navigateur();
            $reponse = $this->connexionSite($navigateur, $login, $motDePasse);
            $this->assertSame(401, $reponse->getStatusCode());
            $this->assertSame('Invalid credentials.', $reponse->toArray(false)['message']);
            $this->assertArrayNotHasKey('type', $reponse->toArray(false));
            $this->assertNull($this->seSouvenir($navigateur));
            $this->assertDeconnecte($navigateur);
        }

        $navigateur = $this->navigateur();
        $reponse = $this->connexionSite($navigateur, $desactive->getLogin(), 'secret');
        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame(['type' => 'compte-desactive', 'code' => 401, 'message' => 'Votre compte a été désactivé.'], $reponse->toArray(false));
        $this->assertDeconnecte($navigateur);
    }

    #[TestDox('Une connexion qui n’est pas en JSON (formulaire posté par une autre page) est refusée, sans cookie')]
    public function testConnexionHorsJson(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateur();

        $reponse = $navigateur->request('POST', '/session/login', ['body' => ['login' => $utilisateur->getLogin(), 'password' => 'secret']]);

        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertNull($this->seSouvenir($navigateur));
        $this->assertDeconnecte($navigateur);
    }

    #[TestDox('Sans session, le cookie « se souvenir de moi » reconnecte pendant 15 jours, et chaque usage le prolonge de 15 jours')]
    public function testSeSouvenirProlonge(): void
    {
        $horloge = self::mockTime();
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);

        $horloge->modify('+14 days');
        $navigateur = $this->sansSession($navigateur);
        $this->assertConnecte($navigateur, $utilisateur->getLogin());
        // Échéance signée dans le cookie (« :login:échéance:signature ») ; Max-Age, lui, est calculé sur l'heure réelle
        $this->assertSame((string) ($horloge->now()->getTimestamp() + self::QUINZE_JOURS), explode(':', urldecode((string) $this->seSouvenir($navigateur)?->getValue()))[2], 'Cookie prolongé de 15 jours');

        // 28 jours après la connexion, mais 14 jours après le dernier usage
        $horloge->modify('+14 days');
        $this->assertConnecte($this->sansSession($navigateur), $utilisateur->getLogin());
    }

    #[TestDox('Après 15 jours sans venir, le cookie « se souvenir de moi » ne reconnecte plus')]
    public function testSeSouvenirExpire(): void
    {
        $horloge = self::mockTime();
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);

        $horloge->modify('+15 days +1 second');

        $this->assertDeconnecte($this->sansSession($navigateur));
    }

    #[TestDox('La déconnexion (POST seulement) efface les deux cookies : le navigateur n’est plus connecté, même rouvert')]
    public function testDeconnexion(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);

        // Une simple adresse chargée par une autre page (GET) ne déconnecte pas
        $this->assertSame(405, $navigateur->request('GET', '/session/logout')->getStatusCode());
        $this->assertConnecte($navigateur);

        $this->assertSame(204, $navigateur->request('POST', '/session/logout')->getStatusCode());

        $this->assertNull($this->seSouvenir($navigateur));
        $this->assertDeconnecte($navigateur);
    }

    #[TestDox('Un nouveau mot de passe choisi depuis le site coupe toutes les sessions du site, celle qui l’a choisi comprise, même rouvertes')]
    public function testNouveauMotDePasse(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $premier = $this->navigateurConnecte($utilisateur);
        $second = $this->navigateurConnecte($utilisateur);
        $rouverts = [$this->sansSession($premier), $this->sansSession($second)];

        $this->patchSite($premier, $utilisateur, ['plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'secret']);

        foreach ([$premier, $second, ...$rouverts] as $navigateur) {
            $this->assertDeconnecte($navigateur);
        }

        $navigateur = $this->navigateur();
        $this->assertSame(200, $this->connexionSite($navigateur, $utilisateur->getLogin(), 'nouveau mot de passe')->getStatusCode());
        $this->assertConnecte($navigateur);
    }

    #[TestDox('Un nouveau mot de passe choisi depuis l’extension ou le lien de mot de passe oublié coupe aussi les sessions du site')]
    public function testNouveauMotDePasseAilleurs(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($navigateur);
        $this->assertSame(200, $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'secret'])->getStatusCode());

        $this->assertDeconnecte($rouvert);
        $this->assertDeconnecte($navigateur);

        $autre = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($autre);
        $rouvert = $this->sansSession($navigateur);
        $this->post(null, '/users/forgot-password', ['email' => $autre->getEmail()]);
        $jeton = $this->jetonDuMail('/reset-password', $autre->getEmail());
        $this->assertSame(204, $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe'])->getStatusCode());

        $this->assertDeconnecte($rouvert);
        $this->assertDeconnecte($navigateur);
    }

    #[TestDox('Un changement de login déconnecte toutes les sessions du site, celle qui l’a fait comprise')]
    public function testChangementDeLogin(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $premier = $this->navigateurConnecte($utilisateur);
        $second = $this->navigateurConnecte($utilisateur);
        $rouverts = [$this->sansSession($premier), $this->sansSession($second)];

        $ancien = $utilisateur->getLogin();
        $intact = $this->sansSession($second);
        $this->patchSite($premier, $utilisateur, ['login' => 'nouveau-login', 'currentPassword' => 'secret']);

        foreach ([$premier, $second, ...$rouverts] as $navigateur) {
            $this->assertDeconnecte($navigateur);
        }

        // Login remis à son ancienne valeur : un cookie émis avant, pas utilisé entre-temps, reste refusé
        $this->assertSame(200, $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$utilisateur->getId(), ['login' => $ancien])->getStatusCode());
        $this->assertDeconnecte($intact);
    }

    #[TestDox('Après un changement de login, un nouveau compte qui reprend l’ancien login n’hérite pas des sessions du site ; le nouveau login se connecte')]
    public function testLoginReprisApresChangement(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $ancien = $utilisateur->getLogin();
        $premier = $this->navigateurConnecte($utilisateur);
        $second = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($second);

        $this->patchSite($premier, $utilisateur, ['login' => 'nouveau-login', 'currentPassword' => 'secret']);
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => $ancien]);

        foreach ([$premier, $second, $rouvert] as $navigateur) {
            $this->assertDeconnecte($navigateur);
        }
        $navigateur = $this->navigateur();
        $this->assertSame(200, $this->connexionSite($navigateur, 'nouveau-login', 'secret')->getStatusCode());
        $this->assertConnecte($navigateur, 'nouveau-login');
    }

    #[TestDox('Après un changement de login par un administrateur, les sessions du site sont coupées, et un nouveau compte qui reprend l’ancien login n’en hérite pas')]
    public function testLoginReprisApresChangementParUnAdministrateur(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $ancien = $utilisateur->getLogin();
        $premier = $this->navigateurConnecte($utilisateur);
        $second = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($second);

        $this->assertSame(200, $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$utilisateur->getId(), ['login' => 'nouveau-login'])->getStatusCode());
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => $ancien]);

        foreach ([$premier, $second, $rouvert] as $navigateur) {
            $this->assertDeconnecte($navigateur);
        }
        $navigateur = $this->navigateur();
        $this->assertSame(200, $this->connexionSite($navigateur, 'nouveau-login', 'secret')->getStatusCode());
        $this->assertConnecte($navigateur, 'nouveau-login');
    }

    #[TestDox('Un login changé par un administrateur puis remis à son ancienne valeur ne rend pas les sessions du site d’avant le premier changement')]
    public function testRetourALAncienLogin(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $ancien = $utilisateur->getLogin();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));
        $administrateur = UserFactory::new()->administrateur()->create();

        $this->assertSame(200, $this->patch($administrateur, '/users/'.$utilisateur->getId(), ['login' => 'nouveau-login'])->getStatusCode());
        $this->assertSame(200, $this->patch($administrateur, '/users/'.$utilisateur->getId(), ['login' => $ancien])->getStatusCode());

        $this->assertDeconnecte($navigateur);
        $this->assertDeconnecte($rouvert);
    }

    #[TestDox('Le nouveau compte qui reprend un login libéré se connecte au site')]
    public function testNouveauCompteAuLoginRepris(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $ancien = $utilisateur->getLogin();
        $this->patchSite($this->navigateurConnecte($utilisateur), $utilisateur, ['login' => 'nouveau-login', 'currentPassword' => 'secret']);
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => $ancien]);

        $navigateur = $this->navigateur();
        $this->assertSame(200, $this->connexionSite($navigateur, $ancien, 'secret')->getStatusCode());
        $this->assertConnecte($navigateur, $ancien);
    }

    #[TestDox('Après la suppression d’un compte, un nouveau compte qui reprend son login n’hérite pas de ses sessions du site')]
    public function testLoginReprisApresSuppression(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $ancien = $utilisateur->getLogin();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $autre = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($autre);

        $this->assertSame(204, $navigateur->request('POST', '/users/'.$utilisateur->getId().'/suppression', ['json' => ['currentPassword' => 'secret']])->getStatusCode());
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => $ancien]);

        foreach ([$navigateur, $autre, $rouvert] as $client) {
            $this->assertDeconnecte($client);
        }
    }

    #[TestDox('Un compte désactivé par un administrateur est refusé dès sa requête suivante sur le site, même rouvert')]
    public function testDesactivation(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));

        $this->assertSame(200, $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$utilisateur->getId(), ['publish' => false])->getStatusCode());

        $this->assertDeconnecte($navigateur);
        $this->assertDeconnecte($rouvert);
    }

    #[TestDox('Un compte désactivé sans coupure de ses sessions est quand même refusé à sa requête suivante sur le site, même rouvert')]
    public function testCompteDesactiveRefuseAChaqueRequete(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));

        // Directement en base, sans passer par l'API qui couperait aussi les sessions : seul UserChecker refuse
        $enBase = static::getContainer()->get(UserRepository::class)->find($utilisateur->getId());
        $enBase->setPublish(false);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $this->assertDeconnecte($navigateur);
        $this->assertDeconnecte($rouvert);
    }

    #[TestDox('Un compte désactivé puis réactivé doit se reconnecter, même sur un navigateur qui n’est pas revenu entre-temps')]
    public function testReactivation(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));
        $admin = UserFactory::new()->administrateur()->create();

        $this->assertSame(200, $this->patch($admin, '/users/'.$utilisateur->getId(), ['publish' => false])->getStatusCode());
        $this->assertSame(200, $this->patch($admin, '/users/'.$utilisateur->getId(), ['publish' => true])->getStatusCode());

        $this->assertDeconnecte($navigateur);
        $this->assertDeconnecte($rouvert);
        $this->assertSame(200, $this->connexionSite($this->navigateur(), $utilisateur->getLogin(), 'secret')->getStatusCode());
    }

    #[TestDox('Un compte supprimé depuis le site n’a plus de session, même rouverte')]
    public function testSuppressionDuCompte(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($navigateur);

        $this->assertSame(204, $navigateur->request('POST', '/users/'.$utilisateur->getId().'/suppression', ['json' => ['currentPassword' => 'secret']])->getStatusCode());

        $this->assertDeconnecte($navigateur);
        $this->assertDeconnecte($rouvert);
    }

    #[TestDox('Un changement de rôle déconnecte du site, sur tous les navigateurs ; à la reconnexion, le nouveau rôle compte')]
    public function testChangementDeRole(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));

        $this->assertSame(200, $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$utilisateur->getId(), ['roles' => ['ROLE_MODO']])->getStatusCode());

        $this->assertDeconnecte($navigateur);
        $this->assertNull($this->seSouvenir($navigateur));
        $this->assertDeconnecte($rouvert);
        $navigateur = $this->navigateurConnecte($utilisateur);
        $this->assertEqualsCanonicalizing(['ROLE_MODO', 'ROLE_USER'], $this->me($navigateur)->toArray()['roles']);
        $this->assertSame(200, $navigateur->request('GET', '/webtoons', ['query' => ['mode' => 'admin']])->getStatusCode());
    }

    /**
     * @param array<string, mixed> $modification
     */
    #[DataProvider('changementsAvecEmail')]
    #[TestDox('Pendant une panne de l’envoi des mails, quand $_dataName, le changement est confirmé et les sessions du site sont coupées, même rouvertes')]
    public function testCoupurePendantUnePanneDesMails(bool $parUnAdministrateur, array $modification, bool $extensionCoupee): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));
        ServeurMailsSimule::panne();

        // Changement fait par un client neuf : la file des mails se lit dans le noyau de la dernière requête
        $auteur = $parUnAdministrateur ? UserFactory::new()->administrateur()->create() : $utilisateur;
        $this->assertSame(200, $this->patch($auteur, '/users/'.$utilisateur->getId(), $parUnAdministrateur ? $modification : $modification + ['currentPassword' => 'secret'])->getStatusCode());
        $this->assertMailsGardesDeCote(self::mailsDuChangement($modification));

        $this->assertDeconnecte($navigateur);
        $this->assertDeconnecte($rouvert);
    }

    #[TestDox('Même si la mise en file du lien de vérification échoue, un nouveau mot de passe a déjà coupé les sessions du site, même rouvertes')]
    public function testCoupureMalgreUneErreurDeMiseEnFile(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));
        MiseEnFileSimulee::panne();

        $this->assertSame(500, $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['email' => 'nouvelle@dramatoons.test', 'plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'secret'])->getStatusCode());

        $this->assertDeconnecte($navigateur);
        $this->assertDeconnecte($rouvert);
    }

    #[TestDox('Un rôle retiré ne compte plus : le compte est déconnecté du site sur tous les navigateurs, et reconnecté, il n’a plus ce rôle')]
    public function testRetraitDeRole(): void
    {
        $utilisateur = UserFactory::new()->moderateur()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));
        $this->assertSame(200, $navigateur->request('GET', '/webtoons', ['query' => ['mode' => 'admin']])->getStatusCode());

        $this->assertSame(200, $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$utilisateur->getId(), ['roles' => ['ROLE_USER']])->getStatusCode());

        $this->assertDeconnecte($navigateur);
        $this->assertDeconnecte($rouvert);
        $navigateur = $this->navigateurConnecte($utilisateur);
        $this->assertSame(['ROLE_USER'], $this->me($navigateur)->toArray()['roles']);
        $this->assertSame(403, $navigateur->request('GET', '/webtoons', ['query' => ['mode' => 'admin']])->getStatusCode());
    }

    #[TestDox('Un rôle retiré puis rendu ne fait pas de nouveau accepter un cookie « se souvenir de moi » émis avant')]
    public function testRoleRetirePuisRendu(): void
    {
        $utilisateur = UserFactory::new()->moderateur()->avecMotDePasse('secret')->create();
        $intact = $this->sansSession($this->navigateurConnecte($utilisateur));
        $admin = UserFactory::new()->administrateur()->create();

        $this->assertSame(200, $this->patch($admin, '/users/'.$utilisateur->getId(), ['roles' => ['ROLE_USER']])->getStatusCode());
        $this->assertSame(200, $this->patch($admin, '/users/'.$utilisateur->getId(), ['roles' => ['ROLE_MODO']])->getStatusCode());

        $this->assertDeconnecte($intact);
    }

    #[TestDox('Un administrateur à qui un autre retire son rôle est déconnecté du site, pas de l’extension')]
    public function testRoleDAdministrateurRetire(): void
    {
        $admin = UserFactory::new()->administrateur()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($admin);
        $jeton = $this->connexion($admin->getLogin(), 'secret')->toArray()['token'];

        $this->assertSame(200, $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$admin->getId(), ['roles' => ['ROLE_USER']])->getStatusCode());

        $this->assertDeconnecte($navigateur);
        $this->assertNull($this->seSouvenir($navigateur));
        $reponse = $this->client()->request('GET', '/me', ['auth_bearer' => $jeton]);
        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame(['ROLE_USER'], $reponse->toArray()['roles']);
    }

    #[TestDox('La dernière connexion suit la connexion, la reconnexion par « se souvenir de moi » et le renouvellement de jeton de l’extension, pas chaque requête de l’extension')]
    public function testDerniereConnexion(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $rouvert = $this->sansSession($this->navigateurConnecte($utilisateur));
        $extension = $this->connexion($utilisateur->getLogin(), 'secret')->toArray();

        $this->effacerDerniereConnexion($utilisateur);
        $this->assertConnecte($rouvert);
        $this->assertNotNull($this->derniereConnexion($utilisateur), 'Reconnexion par « se souvenir de moi »');

        $this->effacerDerniereConnexion($utilisateur);
        $this->assertSame(200, $this->client()->request('GET', '/me', ['auth_bearer' => $extension['token']])->getStatusCode());
        $this->assertNull($this->derniereConnexion($utilisateur), 'Requête de l’extension');

        $this->assertSame(200, $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $extension['refresh_token']]])->getStatusCode());
        $this->assertNotNull($this->derniereConnexion($utilisateur), 'Renouvellement de jeton');
    }

    /**
     * Limite des changements déjà atteinte, changement refusé, code de la réponse.
     *
     * @return iterable<string, array{bool, array<string, mixed>, int}>
     */
    public static function changementsRefuses(): iterable
    {
        yield 'mot de passe, après cinq changements dans l’heure' => [true, ['plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'secret'], 429];
        yield 'login, après cinq changements dans l’heure' => [true, ['login' => 'nouveau-login', 'currentPassword' => 'secret'], 429];
        yield 'email, après cinq changements dans l’heure' => [true, ['email' => 'nouveau@dramatoons.test', 'currentPassword' => 'secret'], 429];
        yield 'login déjà pris' => [false, ['login' => 'deja-pris', 'currentPassword' => 'secret'], 422];
        yield 'login non permis' => [false, ['login' => 'a b', 'currentPassword' => 'secret'], 422];
        yield 'login, mot de passe actuel faux' => [false, ['login' => 'nouveau-login', 'currentPassword' => 'faux'], 422];
        yield 'mot de passe, mot de passe actuel faux' => [false, ['plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'faux'], 422];
        yield 'mot de passe trop court' => [false, ['plainPassword' => 'court', 'currentPassword' => 'secret'], 422];
        yield 'email non valide' => [false, ['email' => 'pas-une-adresse', 'currentPassword' => 'secret'], 422];
        yield 'login permis avec un email du mauvais type' => [false, ['login' => 'nouveau-login', 'email' => 123, 'currentPassword' => 'secret'], 422];
    }

    /**
     * @param array<string, mixed> $changement
     */
    #[DataProvider('changementsRefuses')]
    #[TestDox('Un changement refusé ($_dataName) ne déconnecte pas et n’enregistre rien')]
    public function testChangementRefuse(bool $limiteAtteinte, array $changement, int $code): void
    {
        UserFactory::createOne(['login' => 'deja-pris']);
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
        $navigateur = $this->navigateurConnecte($utilisateur);
        if ($limiteAtteinte) {
            static::getContainer()->get('limiter.modifications_compte')->create((string) $utilisateur->getId())->consume(5);
        }

        $reponse = $navigateur->request('PATCH', '/users/'.$utilisateur->getId(), [
            'json' => $changement,
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);

        $this->assertSame($code, $reponse->getStatusCode());
        $this->assertResteConnecteSansChangement($navigateur);
    }

    #[TestDox('Un login pris au même instant par un autre compte (409, refusé par la base) ne déconnecte pas et n’enregistre rien')]
    public function testChangementRefuseParLaBase(): void
    {
        $autre = UserFactory::createOne();
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
        $navigateur = $this->navigateurConnecte($utilisateur);
        $navigateur->getKernelBrowser()->disableReboot();
        $connexion = static::getContainer()->get(Connection::class);
        // L'autre compte prend le login juste après la validation, comme deux requêtes simultanées
        static::getContainer()->get('doctrine')->getManager()->getEventManager()->addEventListener(Events::preUpdate, new class($connexion, (int) $autre->getId()) {
            public function __construct(private readonly Connection $connexion, private readonly int $autre) {}

            public function preUpdate(PreUpdateEventArgs $evenement): void
            {
                if ($evenement->getObject() instanceof User && $evenement->hasChangedField('login')) {
                    $this->connexion->update('user', ['login' => 'nouveau-login'], ['id' => $this->autre]);
                }
            }
        });

        $reponse = $navigateur->request('PATCH', '/users/'.$utilisateur->getId(), [
            'json' => ['login' => 'nouveau-login', 'currentPassword' => 'secret'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);

        $this->assertSame(409, $reponse->getStatusCode());
        $navigateur->getKernelBrowser()->enableReboot();
        $this->assertResteConnecteSansChangement($navigateur);
    }

    #[TestDox('Une panne de la base à l’enregistrement (500) ne déconnecte pas et n’enregistre rien')]
    public function testPanneALEnregistrement(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
        $navigateur = $this->navigateurConnecte($utilisateur);
        $navigateur->getKernelBrowser()->disableReboot();
        static::getContainer()->get('doctrine')->getManager()->getEventManager()->addEventListener(Events::preUpdate, new class {
            public function preUpdate(PreUpdateEventArgs $evenement): void
            {
                if ($evenement->hasChangedField('login')) {
                    throw new \RuntimeException('Panne simulée');
                }
            }
        });

        $reponse = $navigateur->request('PATCH', '/users/'.$utilisateur->getId(), [
            'json' => ['login' => 'nouveau-login', 'currentPassword' => 'secret'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);

        $this->assertSame(500, $reponse->getStatusCode());
        $navigateur->getKernelBrowser()->enableReboot();
        $this->assertResteConnecteSansChangement($navigateur);
    }

    #[TestDox('Trop de mots de passe actuels faux (429) : le changement de login est refusé sans déconnecter')]
    public function testMotDePasseActuelBloque(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
        $navigateur = $this->navigateurConnecte($utilisateur);

        foreach ([...array_fill(0, 5, ['faux', 422]), ['secret', 429]] as [$motDePasse, $code]) {
            $reponse = $navigateur->request('PATCH', '/users/'.$utilisateur->getId(), [
                'json' => ['login' => 'nouveau-login', 'currentPassword' => $motDePasse],
                'headers' => ['Content-Type' => 'application/merge-patch+json'],
            ]);
            $this->assertSame($code, $reponse->getStatusCode());
            $this->assertConnecte($navigateur, 'lecteur');
        }

        // La connexion finale de l'assertion serait bloquée par le même compteur
        static::getContainer()->get('cache.limiteur_connexion')->clear();
        $this->assertResteConnecteSansChangement($navigateur);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2?: string}>
     */
    public static function changementsRefusesAUnAdministrateur(): iterable
    {
        yield 'email déjà pris' => [['email' => 'pris@dramatoons.test'], 'email'];
        yield 'rôle inexistant' => [['roles' => ['ROLE_INCONNU']], 'roles[0]'];
        yield 'rôle utilisateur' => [['roles' => ['ROLE_USER']], 'roles', 'Vous ne pouvez pas changer votre propre rôle.'];
        yield 'rôle modérateur' => [['roles' => ['ROLE_MODO']], 'roles', 'Vous ne pouvez pas changer votre propre rôle.'];
        yield 'désactivation' => [['publish' => false], 'publish', 'Vous ne pouvez pas désactiver votre propre compte.'];
    }

    /**
     * @param array<string, mixed> $changement
     */
    #[DataProvider('changementsRefusesAUnAdministrateur')]
    #[TestDox('Un administrateur dont le changement de son propre compte est refusé ($_dataName) reste connecté, avec son ancien login')]
    public function testChangementRefuseAUnAdministrateur(array $changement, string $champ, ?string $message = null): void
    {
        UserFactory::createOne(['email' => 'pris@dramatoons.test']);
        $administrateur = UserFactory::new()->administrateur()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
        $navigateur = $this->navigateurConnecte($administrateur);

        $reponse = $navigateur->request('PATCH', '/users/'.$administrateur->getId(), [
            'json' => $changement + ['login' => 'nouveau-login', 'currentPassword' => 'secret'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);

        $this->assertSame(422, $reponse->getStatusCode());
        $violations = $reponse->toArray(false)['violations'];
        $this->assertSame([$champ], array_column($violations, 'propertyPath'));
        if (null !== $message) {
            $this->assertSame($message, $violations[0]['message']);
        }
        $this->assertResteConnecteSansChangement($navigateur);
        $this->assertSame('ROLE_ADMIN', $navigateur->request('GET', '/users/'.$administrateur->getId())->toArray()['role']);
    }

    private function assertResteConnecteSansChangement(Client $navigateur): void
    {
        $this->assertConnecte($navigateur, 'lecteur');
        $this->assertConnecte($this->sansSession($navigateur), 'lecteur');
        $enregistre = static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'lecteur']);
        $this->assertSame('lecteur@dramatoons.test', $enregistre?->getEmail());
        $this->assertNull($enregistre->getPendingEmail());
        $this->assertSame(200, $this->connexionSite($this->navigateur(), 'lecteur', 'secret')->getStatusCode());
    }

    #[TestDox('Un changement d’email ne déconnecte pas')]
    public function testChangementDEmail(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $navigateur = $this->navigateurConnecte($utilisateur);

        $this->patchSite($navigateur, $utilisateur, ['email' => 'nouveau@dramatoons.test', 'currentPassword' => 'secret']);

        $this->assertConnecte($navigateur);
        $this->assertConnecte($this->sansSession($navigateur));
    }

    #[TestDox('L’extension n’est pas touchée : /login et /token/refresh ne posent aucun cookie, et une requête avec un JWT est lue avec lui, quel que soit le cookie présent')]
    public function testExtensionIntacte(): void
    {
        $lecteur = UserFactory::new()->avecMotDePasse('secret')->create();
        $autre = UserFactory::new()->avecMotDePasse('secret')->create();

        $reponse = $this->connexion($lecteur->getLogin(), 'secret');
        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertArrayNotHasKey('set-cookie', $reponse->getHeaders());
        $reponse = $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $reponse->toArray()['refresh_token']]]);
        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertArrayNotHasKey('set-cookie', $reponse->getHeaders());
        $jeton = $reponse->toArray()['token'];

        $navigateur = $this->navigateurConnecte($autre);
        $reponse = $navigateur->request('GET', '/me', ['auth_bearer' => $jeton]);
        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertSame($lecteur->getLogin(), $reponse->toArray()['username']);

        // Une déconnexion du site ne coupe pas la session de l'extension
        $site = $this->navigateurConnecte($lecteur);
        $this->assertSame(204, $site->request('POST', '/session/logout')->getStatusCode());
        $this->assertSame(200, $this->client()->request('GET', '/me', ['auth_bearer' => $jeton])->getStatusCode());

        // La déconnexion du site reste celle du site, même envoyée avec le jeton de l'extension (documentation de l'API)
        $site = $this->navigateurConnecte($lecteur);
        $this->assertSame(204, $site->request('POST', '/session/logout', ['auth_bearer' => $jeton])->getStatusCode());
        $this->assertDeconnecte($site);
        $this->assertSame(200, $this->client()->request('GET', '/me', ['auth_bearer' => $jeton])->getStatusCode());
    }

    #[TestDox('Une modification envoyée par une page d’une autre origine, même un sous-domaine, est refusée avec les cookies ; l’extension n’est pas concernée')]
    public function testOrigineNonAutorisee(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $webtoon = WebtoonFactory::new()->create(['creator' => $utilisateur]);
        $navigateur = $this->navigateurConnecte($utilisateur);
        // Sous-domaine du même site que l'API de test (localhost), absent de CORS_ALLOW_ORIGIN : SameSite ne l'arrête pas
        $sousDomaine = ['Origin' => 'http://recette.localhost'];

        // Formulaire multipart : le navigateur l'envoie sans requête préalable, le CORS ne l'arrête pas
        $reponse = $navigateur->request('POST', '/webtoons/'.$webtoon->getId().'/cover', ['headers' => $sousDomaine + ['Content-Type' => 'multipart/form-data']]);
        $this->assertSame(403, $reponse->getStatusCode());
        $reponse = $navigateur->request('PATCH', '/users/'.$utilisateur->getId(), ['json' => ['email' => 'pirate@dramatoons.test', 'currentPassword' => 'secret'], 'headers' => $sousDomaine + ['Content-Type' => 'application/merge-patch+json']]);
        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(403, $this->navigateur()->request('POST', '/session/login', ['json' => ['login' => $utilisateur->getLogin(), 'password' => 'secret'], 'headers' => $sousDomaine])->getStatusCode());

        $reponse = $navigateur->request('PATCH', '/users/'.$utilisateur->getId(), ['json' => ['email' => 'site@dramatoons.test', 'currentPassword' => 'secret'], 'headers' => ['Origin' => 'http://localhost:5173', 'Content-Type' => 'application/merge-patch+json']]);
        $this->assertSame(200, $reponse->getStatusCode());

        $jeton = $this->connexion($utilisateur->getLogin(), 'secret')->toArray()['token'];
        $reponse = $this->client()->request('PATCH', '/users/'.$utilisateur->getId(), ['auth_bearer' => $jeton, 'json' => ['email' => 'extension@dramatoons.test', 'currentPassword' => 'secret'], 'headers' => $sousDomaine + ['Content-Type' => 'application/merge-patch+json']]);
        $this->assertSame(200, $reponse->getStatusCode());
    }

    /**
     * Demande du navigateur avant une modification venue d'une autre origine (requête CORS préalable).
     */
    private function preflight(string $origine, ?string $entetesDemandes = null): ResponseInterface
    {
        $utilisateur = UserFactory::createOne();

        return $this->client()->request('OPTIONS', '/users/'.$utilisateur->getId(), ['headers' => [
            'Origin' => $origine,
            'Access-Control-Request-Method' => 'PATCH',
        ] + ($entetesDemandes ? ['Access-Control-Request-Headers' => $entetesDemandes] : [])]);
    }

    #[TestDox('Le site, origine autorisée, peut appeler l’API avec ses cookies')]
    public function testOrigineDuSite(): void
    {
        // Origine autorisée en test (CORS_ALLOW_ORIGIN de .env.test)
        $entetes = $this->preflight('http://localhost:5173')->getHeaders(false);

        $this->assertSame(['http://localhost:5173'], $entetes['access-control-allow-origin'] ?? null);
        $this->assertSame(['true'], $entetes['access-control-allow-credentials'] ?? null);
    }

    #[TestDox('Une page d’un autre site n’obtient pas l’autorisation de modifier un compte avec les cookies')]
    public function testAutreSite(): void
    {
        // Sans cet en-tête, le navigateur n'envoie pas la modification
        $this->assertArrayNotHasKey('access-control-allow-origin', $this->preflight('https://pirate.example')->getHeaders(false));
    }

    #[TestDox('Le site n’est pas autorisé à envoyer l’en-tête de l’ancien mot de passe de la recette')]
    public function testAncienMotDePasseDeRecette(): void
    {
        // Une requête préalable acceptée annonce la liste complète des en-têtes autorisés
        $autorise = $this->preflight('http://localhost:5173', 'content-type');
        $this->assertSame(200, $autorise->getStatusCode());
        $autorises = $autorise->getHeaders(false)['access-control-allow-headers'][0] ?? '';
        $this->assertStringContainsStringIgnoringCase('content-type', $autorises);
        $this->assertStringNotContainsStringIgnoringCase('x-staging-auth', $autorises);

        $this->assertSame(400, $this->preflight('http://localhost:5173', 'content-type, x-staging-auth')->getStatusCode());
    }
}
