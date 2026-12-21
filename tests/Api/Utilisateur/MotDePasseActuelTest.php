<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Mot de passe actuel exigé pour changer de mot de passe, d’email ou de login, ou supprimer son compte')]
final class MotDePasseActuelTest extends ApiTestCase
{
    private const ACTUEL = 'mot de passe actuel';
    private const NOUVEAU = 'nouveau mot de passe tout neuf';

    private function compte(): User
    {
        return UserFactory::new()->avecMotDePasse(self::ACTUEL)->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
    }

    private function supprimer(User $par, User $compte, ?string $motDePasseActuel): ResponseInterface
    {
        return $this->post($par, '/users/'.$compte->getId().'/suppression', null === $motDePasseActuel ? [] : ['currentPassword' => $motDePasseActuel]);
    }

    private function relire(User $compte): ?User
    {
        static::ensureKernelShutdown();

        return static::getContainer()->get(UserRepository::class)->find($compte->getId());
    }

    private function assertMotDePasseActuelIncorrect(ResponseInterface $reponse): void
    {
        $this->assertSame(422, $reponse->getStatusCode());
        $violations = array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath');
        $this->assertSame('Le mot de passe actuel est incorrect.', $violations['currentPassword'] ?? null);
    }

    private function assertBloque(ResponseInterface $reponse): void
    {
        $this->assertSame(429, $reponse->getStatusCode());
        $this->assertSame('Trop de tentatives. Réessayez dans une minute.', $reponse->toArray(false)['detail'] ?? null);
        $this->assertNotEmpty($reponse->getHeaders(false)['retry-after'][0] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function changementsSensibles(): iterable
    {
        yield 'mot de passe' => [['plainPassword' => self::NOUVEAU]];
        yield 'email' => [['email' => 'nouveau@dramatoons.test']];
        yield 'login' => [['login' => 'nouveau-login']];
        yield 'mot de passe, login et email ensemble' => [['plainPassword' => self::NOUVEAU, 'login' => 'nouveau-login', 'email' => 'nouveau@dramatoons.test']];
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function motsDePasseActuelsRefuses(): iterable
    {
        yield 'absent' => [null];
        yield 'vide' => [''];
        yield 'faux' => ['faux mot de passe'];
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string}>
     */
    public static function changementsRefuses(): iterable
    {
        foreach (self::changementsSensibles() as $changement => [$donnees]) {
            foreach (self::motsDePasseActuelsRefuses() as $cas => [$motDePasse]) {
                yield $changement.', mot de passe actuel '.$cas => [$donnees, $motDePasse];
            }
        }
    }

    /**
     * @param array<string, string> $donnees
     */
    #[DataProvider('changementsRefuses')]
    #[TestDox('Changement de $_dataName : 422, et rien n’est modifié')]
    public function testChangementRefuse(array $donnees, ?string $motDePasseActuel): void
    {
        $compte = $this->compte();

        $reponse = $this->patch($compte, '/users/'.$compte->getId(), $donnees + (null === $motDePasseActuel ? [] : ['currentPassword' => $motDePasseActuel]));

        $this->assertMotDePasseActuelIncorrect($reponse);
        $relu = $this->relire($compte);
        $this->assertSame('lecteur', $relu->getLogin());
        $this->assertSame('lecteur@dramatoons.test', $relu->getEmail());
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(200, $this->connexion('lecteur', self::ACTUEL)->getStatusCode());
    }

    #[TestDox('Nouveau mot de passe avec le bon mot de passe actuel : changé, l’ancien ne connecte plus')]
    public function testNouveauMotDePasseAccepte(): void
    {
        $compte = $this->compte();

        $this->patch($compte, '/users/'.$compte->getId(), ['plainPassword' => self::NOUVEAU, 'currentPassword' => self::ACTUEL]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->connexion('lecteur', self::NOUVEAU)->getStatusCode());
        $this->assertSame(401, $this->connexion('lecteur', self::ACTUEL)->getStatusCode());
    }

    #[TestDox('Nouvel email avec le bon mot de passe actuel : changé, et le lien de vérification part à la nouvelle adresse')]
    public function testNouvelEmailAccepte(): void
    {
        $compte = $this->compte();

        $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => self::ACTUEL]);

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['email' => 'nouveau@dramatoons.test']);
        $this->assertCount(1, $this->mailsEnvoyes());
        $this->assertEmailAddressContains($this->mailEnvoye(), 'To', 'nouveau@dramatoons.test');
    }

    #[TestDox('Nouveau login avec le bon mot de passe actuel : changé, la session ouverte est coupée, et la connexion se fait avec le nouveau login')]
    public function testNouveauLoginAccepte(): void
    {
        $compte = $this->compte();
        $session = $this->connexion('lecteur', self::ACTUEL)->toArray();

        $this->patch($compte, '/users/'.$compte->getId(), ['login' => 'nouveau-login', 'currentPassword' => self::ACTUEL]);

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['login' => 'nouveau-login']);
        $this->client()->request('GET', '/me', ['auth_bearer' => $session['token']]);
        $this->assertResponseStatusCodeSame(401);
        $this->assertSame(200, $this->connexion('nouveau-login', self::ACTUEL)->getStatusCode());
    }

    #[DataProvider('motsDePasseActuelsRefuses')]
    #[TestDox('Nouveau login, mot de passe actuel $_dataName : refusé, et la session ouverte continue')]
    public function testLoginRefuseGardeLaSession(?string $motDePasseActuel): void
    {
        $compte = $this->compte();
        $session = $this->connexion('lecteur', self::ACTUEL)->toArray();

        $this->client()->request('PATCH', '/users/'.$compte->getId(), [
            'json' => ['login' => 'nouveau-login'] + (null === $motDePasseActuel ? [] : ['currentPassword' => $motDePasseActuel]),
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'auth_bearer' => $session['token'],
        ]);
        $this->assertResponseStatusCodeSame(422);

        $this->client()->request('GET', '/me', ['auth_bearer' => $session['token']]);
        $this->assertResponseIsSuccessful();
        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $session['refresh_token']]]);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Login et email renvoyés tels qu’ils sont : le mot de passe actuel n’est pas demandé')]
    public function testProfilInchangeSansMotDePasseActuel(): void
    {
        $compte = $this->compte();

        $this->patch($compte, '/users/'.$compte->getId(), ['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);

        $this->assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function changementsDeSonCompteParUnRoleEleve(): iterable
    {
        foreach (['modérateur' => 'ROLE_MODO', 'administrateur' => 'ROLE_ADMIN'] as $nom => $role) {
            yield $nom.', email' => [$role, ['email' => 'nouveau@dramatoons.test']];
            yield $nom.', mot de passe' => [$role, ['plainPassword' => self::NOUVEAU]];
            yield $nom.', login' => [$role, ['login' => 'nouveau-login']];
        }
    }

    /**
     * @param array<string, string> $donnees
     */
    #[DataProvider('changementsDeSonCompteParUnRoleEleve')]
    #[TestDox('Un $_dataName de son propre compte : refusé sans mot de passe actuel ou avec un faux (422, rien ne change), accepté avec le bon')]
    public function testRoleEleveSurSonPropreCompte(string $role, array $donnees): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::ACTUEL)->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test', 'roles' => [$role]]);

        $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), $donnees));
        $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), $donnees + ['currentPassword' => 'faux']));
        $relu = $this->relire($compte);
        $this->assertSame('lecteur', $relu->getLogin());
        $this->assertSame('lecteur@dramatoons.test', $relu->getEmail());
        $this->assertTrue(password_verify(self::ACTUEL, $relu->getPassword()));

        $this->patch($compte, '/users/'.$compte->getId(), $donnees + ['currentPassword' => self::ACTUEL]);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Un administrateur change le login et l’email d’un autre compte sans mot de passe actuel')]
    public function testAdministrateurSansMotDePasseActuel(): void
    {
        $compte = $this->compte();
        $administrateur = UserFactory::new()->administrateur()->create();

        $this->patch($administrateur, '/users/'.$compte->getId(), ['login' => 'nouveau-login', 'email' => 'nouveau@dramatoons.test']);

        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['login' => 'nouveau-login', 'email' => 'nouveau@dramatoons.test']);
    }

    #[DataProvider('motsDePasseActuelsRefuses')]
    #[TestDox('Suppression de son compte, mot de passe actuel $_dataName : 422, et rien n’est supprimé')]
    public function testSuppressionRefusee(?string $motDePasseActuel): void
    {
        $compte = $this->compte();

        $this->assertMotDePasseActuelIncorrect($this->supprimer($compte, $compte, $motDePasseActuel));

        $this->assertNotNull($this->relire($compte));
        $this->assertSame(200, $this->connexion('lecteur', self::ACTUEL)->getStatusCode());
    }

    #[TestDox('Suppression de son compte avec le bon mot de passe actuel : 204, compte supprimé et sessions de l’extension coupées')]
    public function testSuppressionAcceptee(): void
    {
        $compte = $this->compte();
        $session = $this->connexion('lecteur', self::ACTUEL)->toArray();

        $reponse = $this->supprimer($compte, $compte, self::ACTUEL);

        $this->assertSame(204, $reponse->getStatusCode());
        $this->assertNull($this->relire($compte));
        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $session['refresh_token']]]);
        $this->assertResponseStatusCodeSame(401);
    }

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
    #[TestDox('Un $_dataName ne supprime pas son propre compte sans mot de passe (DELETE) : 403, compte intact')]
    public function testDeleteDeSonPropreCompteRefuse(string $role): void
    {
        $compte = UserFactory::createOne(['roles' => [$role]]);

        $reponse = $this->client($compte)->request('DELETE', '/users/'.$compte->getId());

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertStringStartsWith('Pour supprimer votre propre compte, passez par votre profil.', $reponse->toArray(false)['detail'] ?? '');
        $this->assertNotNull($this->relire($compte));
    }

    #[TestDox('Un visiteur non connecté ne supprime aucun compte par la suppression avec mot de passe : 401')]
    public function testSuppressionParUnVisiteur(): void
    {
        $compte = $this->compte();

        $this->assertSame(401, $this->post(null, '/users/'.$compte->getId().'/suppression', ['currentPassword' => self::ACTUEL])->getStatusCode());
        $this->assertNotNull($this->relire($compte));
    }

    #[DataProvider('roles')]
    #[TestDox('Un $_dataName ne supprime pas le compte d’un autre par la suppression avec mot de passe : 403')]
    public function testSuppressionDuCompteDUnAutre(string $role): void
    {
        $compte = $this->compte();
        $autre = UserFactory::new()->avecMotDePasse(self::ACTUEL)->create(['roles' => [$role]]);

        $this->assertSame(403, $this->supprimer($autre, $compte, self::ACTUEL)->getStatusCode());
        $this->assertNotNull($this->relire($compte));
    }

    #[TestDox('5 mots de passe actuels faux en une minute (changement et suppression confondus) : le 6e essai est refusé (429) même juste, et la connexion de ce login aussi ; la session ouverte continue')]
    public function testBlocageApresCinqEchecs(): void
    {
        $compte = $this->compte();

        for ($i = 0; $i < 3; ++$i) {
            $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), ['plainPassword' => self::NOUVEAU, 'currentPassword' => 'faux']));
        }
        for ($i = 0; $i < 2; ++$i) {
            $this->assertMotDePasseActuelIncorrect($this->supprimer($compte, $compte, 'faux'));
        }

        $this->assertBloque($this->patch($compte, '/users/'.$compte->getId(), ['plainPassword' => self::NOUVEAU, 'currentPassword' => self::ACTUEL]));
        $this->assertBloque($this->supprimer($compte, $compte, self::ACTUEL));
        $this->assertSame(429, $this->connexion('lecteur', self::ACTUEL)->getStatusCode());
        $this->client($compte)->request('GET', '/me');
        $this->assertResponseIsSuccessful();
        $relu = $this->relire($compte);
        $this->assertNotNull($relu);
        $this->assertTrue(password_verify(self::ACTUEL, $relu->getPassword()));
    }

    #[TestDox('5 mots de passe actuels faux pour changer de login : le 6e essai est refusé (429) même juste')]
    public function testBlocageSurLeLogin(): void
    {
        $compte = $this->compte();
        for ($i = 0; $i < 5; ++$i) {
            $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), ['login' => 'nouveau-login', 'currentPassword' => 'faux']));
        }

        $this->assertBloque($this->patch($compte, '/users/'.$compte->getId(), ['login' => 'nouveau-login', 'currentPassword' => self::ACTUEL]));
        $this->assertSame('lecteur', $this->relire($compte)->getLogin());
    }

    #[TestDox('Un mot de passe actuel absent ou vide ne compte pas : des envois refusés (422) pour l’email, le login et la suppression, puis la connexion et un changement avec le bon mot de passe passent')]
    public function testMotDePasseVideNeComptePas(): void
    {
        $compte = $this->compte();
        for ($i = 0; $i < 3; ++$i) {
            $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test']));
            $this->assertMotDePasseActuelIncorrect($this->supprimer($compte, $compte, ''));
            $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), ['login' => 'nouveau-login', 'currentPassword' => '']));
        }

        $this->assertSame(200, $this->connexion('lecteur', self::ACTUEL)->getStatusCode());
        $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => self::ACTUEL]);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Les échecs de connexion comptent aussi : 5 échecs à la connexion bloquent le changement de mot de passe')]
    public function testCompteurCommunAvecLaConnexion(): void
    {
        $compte = $this->compte();
        for ($i = 0; $i < 5; ++$i) {
            $this->assertSame(401, $this->connexion('lecteur', 'faux')->getStatusCode());
        }

        $this->assertBloque($this->patch($compte, '/users/'.$compte->getId(), ['plainPassword' => self::NOUVEAU, 'currentPassword' => self::ACTUEL]));
    }

    #[TestDox('Un bon mot de passe actuel remet le compteur à zéro : 4 échecs, un changement réussi, puis de nouveau 5 essais')]
    public function testReussiteRemetAZero(): void
    {
        $compte = $this->compte();
        for ($i = 0; $i < 4; ++$i) {
            $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => 'faux']));
        }

        $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'nouveau@dramatoons.test', 'currentPassword' => self::ACTUEL]);
        $this->assertResponseIsSuccessful();

        for ($i = 0; $i < 4; ++$i) {
            $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), ['email' => 'autre@dramatoons.test', 'currentPassword' => 'faux']));
        }
        $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'autre@dramatoons.test', 'currentPassword' => self::ACTUEL]);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Le compteur suit le login enregistré, même quand la requête change le login')]
    public function testCompteurSousLeLoginEnregistre(): void
    {
        $compte = $this->compte();
        for ($i = 0; $i < 5; ++$i) {
            $this->assertMotDePasseActuelIncorrect($this->patch($compte, '/users/'.$compte->getId(), ['login' => 'autre-login-'.$i, 'plainPassword' => self::NOUVEAU, 'currentPassword' => 'faux']));
        }

        $this->assertSame(429, $this->connexion('lecteur', self::ACTUEL)->getStatusCode());
    }
}
