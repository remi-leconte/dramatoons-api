<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\TestDox;

#[TestDox('Coupure des sessions : mot de passe changé ou réinitialisé, compte désactivé')]
final class CoupureSessionsTest extends ApiTestCase
{
    /**
     * @return array{token: string, refresh_token: string}
     */
    private function session(User $utilisateur): array
    {
        $session = $this->connexion($utilisateur->getLogin(), 'secret')->toArray();

        return ['token' => $session['token'], 'refresh_token' => $session['refresh_token']];
    }

    /**
     * @param array{token: string, refresh_token: string} $session
     */
    private function assertSessionCoupee(array $session): void
    {
        $this->client()->request('GET', '/me', ['auth_bearer' => $session['token']]);
        $this->assertResponseStatusCodeSame(401);
        // Le front déconnecte sur ce message sans tenter de renouvellement : seul « Expired JWT Token » en déclenche un
        $this->assertJsonContains(['message' => 'Invalid JWT Token']);

        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $session['refresh_token']]]);
        $this->assertResponseStatusCodeSame(401);
    }

    /**
     * @param array{token: string, refresh_token: string} $session
     */
    private function assertSessionActive(array $session): void
    {
        $this->client()->request('GET', '/me', ['auth_bearer' => $session['token']]);
        $this->assertResponseIsSuccessful();

        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $session['refresh_token']]]);
        $this->assertResponseIsSuccessful();
    }

    /**
     * @param array<string, mixed> $donnees
     */
    private function patchAvecSession(string $jeton, User $utilisateur, array $donnees): void
    {
        $this->client()->request('PATCH', '/users/'.$utilisateur->getId(), [
            'json' => $donnees,
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'auth_bearer' => $jeton,
        ]);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Un changement de mot de passe depuis le profil coupe toutes les sessions, celle qui l’a fait comprise')]
    public function testChangementDeMotDePasse(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $premiere = $this->session($utilisateur);
        $seconde = $this->session($utilisateur);

        $this->patchAvecSession($premiere['token'], $utilisateur, ['plainPassword' => 'nouveau']);

        $this->assertSessionCoupee($premiere);
        $this->assertSessionCoupee($seconde);
    }

    #[TestDox('Après la coupure, une connexion avec le nouveau mot de passe ouvre une session valable ; l’ancien est refusé')]
    public function testReconnexionApresCoupure(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $this->patchAvecSession($this->session($utilisateur)['token'], $utilisateur, ['plainPassword' => 'nouveau']);

        // Un jeton émis dans la même seconde que la coupure est refusé : la marque n'est précise qu'à la seconde
        sleep(1);
        $session = $this->connexion($utilisateur->getLogin(), 'nouveau')->toArray();

        $this->assertSessionActive(['token' => $session['token'], 'refresh_token' => $session['refresh_token']]);

        $this->connexion($utilisateur->getLogin(), 'secret');
        $this->assertResponseStatusCodeSame(401);
    }

    #[TestDox('Un changement de l’email seul ne coupe pas les sessions')]
    public function testChangementDEmail(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $session = $this->session($utilisateur);

        $this->patchAvecSession($session['token'], $utilisateur, ['email' => 'nouveau@dramatoons.test']);

        $this->assertSessionActive($session);
    }

    #[TestDox('Un nouveau mot de passe choisi par le lien de mot de passe oublié coupe toutes les sessions')]
    public function testReinitialisation(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $session = $this->session($utilisateur);
        $this->post(null, '/users/forgot-password', ['email' => $utilisateur->getEmail()]);
        $jeton = $this->jetonDuMail('/reset-password', $utilisateur->getEmail());

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau']);
        $this->assertResponseIsSuccessful();

        $this->assertSessionCoupee($session);
    }

    #[TestDox('L’envoi du lien de mot de passe oublié par un administrateur ne coupe pas les sessions')]
    public function testEnvoiDuLienParUnAdministrateur(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $session = $this->session($utilisateur);

        $this->post(UserFactory::new()->administrateur()->create(), '/users/forgot-password', ['email' => $utilisateur->getEmail()]);
        $this->assertResponseIsSuccessful();

        $this->assertSessionActive($session);
    }

    #[TestDox('Un compte désactivé est refusé dès sa requête suivante, et sa réactivation ne rend pas ses anciennes sessions')]
    public function testDesactivationPuisReactivation(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $session = $this->session($utilisateur);
        $administrateur = UserFactory::new()->administrateur()->create();

        $this->patch($administrateur, '/users/'.$utilisateur->getId(), ['publish' => false]);
        $this->assertResponseIsSuccessful();
        $this->client()->request('GET', '/me', ['auth_bearer' => $session['token']]);
        $this->assertResponseStatusCodeSame(401);

        $this->patch($administrateur, '/users/'.$utilisateur->getId(), ['publish' => true]);
        $this->assertResponseIsSuccessful();
        $this->assertSessionCoupee($session);
    }

    #[TestDox('Un compte désactivé sans coupure de ses sessions est quand même refusé à sa requête suivante')]
    public function testCompteDesactiveRefuseAChaqueRequete(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $session = $this->session($utilisateur);

        // Directement en base, sans passer par l'API qui couperait aussi les sessions : seul UserChecker refuse
        $enBase = static::getContainer()->get(UserRepository::class)->find($utilisateur->getId());
        $enBase->setPublish(false);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $this->client()->request('GET', '/me', ['auth_bearer' => $session['token']]);
        $this->assertResponseStatusCodeSame(401);
        $this->assertJsonContains(['message' => 'Votre compte a été désactivé.']);
    }

    #[TestDox('Un changement de rôle par un administrateur ne coupe pas les sessions de l’extension (celles du site, oui : SessionSiteTest)')]
    public function testChangementDeRole(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $session = $this->session($utilisateur);

        $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$utilisateur->getId(), ['roles' => ['ROLE_MODO']]);
        $this->assertResponseIsSuccessful();

        $this->assertSessionActive($session);
    }
}
