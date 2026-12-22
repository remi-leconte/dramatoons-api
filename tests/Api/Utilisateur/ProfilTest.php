<?php

namespace App\Tests\Api\Utilisateur;

use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

#[TestDox('Profil (PATCH /users/{id}) : login, email et mot de passe')]
final class ProfilTest extends ApiTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function roles(): iterable
    {
        yield 'utilisateur' => ['ROLE_USER'];
        yield 'modérateur' => ['ROLE_MODO'];
        yield 'administrateur' => ['ROLE_ADMIN'];
    }

    #[DataProvider('roles')]
    #[TestDox('Un $_dataName modifie son login, son email (mis en attente, et gardé en attente malgré le nouveau mot de passe enregistré avec lui) et son mot de passe')]
    public function testModificationDuProfil(string $role): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create(['roles' => [$role]]);

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['login' => 'nouveau-login', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'ancien']);

        $this->assertResponseIsSuccessful();
        // Enregistrée avec le nouveau mot de passe, la nouvelle adresse reste en attente
        $this->assertJsonContains(['login' => 'nouveau-login', 'email' => $utilisateur->getEmail(), 'pendingEmail' => 'nouveau@dramatoons.test']);
        $this->connexion('nouveau-login', 'nouveau mot de passe');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Une modification sans mot de passe garde l’ancien')]
    public function testModificationSansMotDePasse(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['login' => 'nouveau-login', 'currentPassword' => 'ancien']);

        $this->assertResponseIsSuccessful();
        $this->connexion('nouveau-login', 'ancien');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Après un changement de login, l’ancienne session n’est plus valable et ne peut pas être renouvelée : 401')]
    public function testDeconnexionApresChangementDeLogin(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $session = $this->connexion($utilisateur->getLogin(), 'secret')->toArray();

        $this->client()->request('PATCH', '/users/'.$utilisateur->getId(), [
            'json' => ['login' => 'nouveau-login', 'currentPassword' => 'secret'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'auth_bearer' => $session['token'],
        ]);
        $this->assertResponseIsSuccessful();

        $this->client()->request('GET', '/me', ['auth_bearer' => $session['token']]);
        $this->assertResponseStatusCodeSame(401);

        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $session['refresh_token']]]);
        $this->assertResponseStatusCodeSame(401);
    }

    #[TestDox('Le nouveau mot de passe est enregistré haché, jamais en clair')]
    public function testMotDePasseHache(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['plainPassword' => 'nouveau mot de passe', 'currentPassword' => 'ancien']);

        $this->assertResponseIsSuccessful();
        $hash = static::getContainer()->get(UserRepository::class)->find($utilisateur->getId())->getPassword();
        $this->assertNotSame('nouveau mot de passe', $hash);
        $this->assertTrue(password_verify('nouveau mot de passe', $hash));
    }

    #[TestDox('Un mot de passe vide est refusé : 422, et l’ancien reste valable')]
    public function testMotDePasseVide(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['plainPassword' => '', 'currentPassword' => 'ancien']);

        $this->assertResponseStatusCodeSame(422);
        $this->connexion($utilisateur->getLogin(), 'ancien');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Le champ password n’est jamais écrit par le client : ignoré, l’ancien mot de passe reste valable')]
    public function testChampPasswordIgnore(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['password' => 'nouveau mot de passe']);

        $this->assertResponseIsSuccessful();
        $this->connexion($utilisateur->getLogin(), 'ancien');
        $this->assertResponseIsSuccessful();
        $this->assertNotSame('nouveau mot de passe', static::getContainer()->get(UserRepository::class)->find($utilisateur->getId())->getPassword());
    }

    #[TestDox('Le login et l’email restent uniques à la modification : 422')]
    public function testUnicite(): void
    {
        $autre = UserFactory::createOne();
        $utilisateur = UserFactory::new()->avecMotDePasse('ancien')->create();

        $reponse = $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['login' => $autre->getLogin(), 'currentPassword' => 'ancien']);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(['login' => 'Ce nom d\'utilisateur est déjà utilisé.'], array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath'));

        $reponse = $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['email' => $autre->getEmail(), 'currentPassword' => 'ancien']);
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(['email' => 'Cette adresse email est déjà utilisée.'], array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath'));
    }

    #[TestDox('Un utilisateur ne peut changer ni son rôle, ni l’état de son compte, ni la vérification de son email')]
    public function testChampsProteges(): void
    {
        $utilisateur = UserFactory::createOne(['verified' => false]);

        $this->patch($utilisateur, '/users/'.$utilisateur->getId(), ['roles' => ['ROLE_ADMIN'], 'publish' => false, 'verified' => true]);

        $enBase = static::getContainer()->get(UserRepository::class)->find($utilisateur->getId());
        $this->assertSame('ROLE_USER', $enBase->getRole());
        $this->assertTrue($enBase->isPublish());
        $this->assertFalse($enBase->isVerified());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rolesSansDroitSurLesComptes(): iterable
    {
        yield 'utilisateur' => ['ROLE_USER'];
        yield 'modérateur' => ['ROLE_MODO'];
    }

    #[DataProvider('rolesSansDroitSurLesComptes')]
    #[TestDox('Un $_dataName ne peut pas modifier le compte d’un autre : 403')]
    public function testModificationDuCompteDUnAutre(string $role): void
    {
        $autre = UserFactory::createOne();

        $this->patch(UserFactory::createOne(['roles' => [$role]]), '/users/'.$autre->getId(), ['login' => 'pirate']);

        $this->assertResponseStatusCodeSame(403);
    }

    #[TestDox('Un visiteur non connecté ne peut modifier aucun compte : 401')]
    public function testVisiteurNonConnecte(): void
    {
        $this->patch(null, '/users/'.UserFactory::createOne()->getId(), ['login' => 'pirate']);

        $this->assertResponseStatusCodeSame(401);
    }
}
