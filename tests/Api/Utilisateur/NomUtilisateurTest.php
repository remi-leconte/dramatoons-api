<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Nom d’utilisateur : 4 à 30 caractères, lettres sans accent, chiffres, tiret et tiret bas')]
final class NomUtilisateurTest extends ApiTestCase
{
    private const MOT_DE_PASSE = 'mon secret de lecture';
    private const REFUS = 'Le nom d\'utilisateur doit faire de 4 à 30 caractères : lettres sans accent, chiffres, tiret (-) et tiret bas (_).';

    /**
     * @return iterable<string, array{string}>
     */
    public static function nomsRefuses(): iterable
    {
        yield 'trop court' => ['abc'];
        yield 'trop long' => [str_repeat('a', 31)];
        yield 'lettre accentuée' => ['Rémi-lecteur'];
        yield 'espace' => ['mon lecteur'];
        yield 'point' => ['mon.lecteur'];
        yield 'arobase' => ['lecteur@site'];
        yield 'barre oblique' => ['lecteur/site'];
        yield 'lettre cyrillique' => ["\u{0430}dmin"];
        yield 'saut de ligne final' => ["lecteur\n"];
        yield 'nom du compte « Utilisateur supprimé »' => [User::DELETED_USER_LOGIN];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nomsAcceptes(): iterable
    {
        yield '4 caractères' => ['abcd'];
        yield '30 caractères' => [str_repeat('a', 30)];
        yield 'lettres, chiffres, tiret et tiret bas' => ['Lecteur_42-bis'];
    }

    private function inscription(string $login): ResponseInterface
    {
        return $this->post(null, '/users', ['login' => $login, 'email' => 'nouveau@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE]);
    }

    private function compte(): User
    {
        return UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
    }

    private function assertRefus(ResponseInterface $reponse): void
    {
        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertContains(['login', self::REFUS], array_map(
            fn (array $violation) => [$violation['propertyPath'], $violation['message']],
            $reponse->toArray(false)['violations'],
        ));
    }

    private function utilisateur(string $login): ?User
    {
        return static::getContainer()->get(UserRepository::class)->findOneBy(['login' => $login]);
    }

    #[DataProvider('nomsAcceptes')]
    #[TestDox('Un visiteur s’inscrit avec un nom valide ($_dataName)')]
    public function testInscriptionAcceptee(string $login): void
    {
        $this->assertSame(201, $this->inscription($login)->getStatusCode());
        $this->assertNotNull($this->utilisateur($login));
    }

    #[DataProvider('nomsRefuses')]
    #[TestDox('L’inscription avec un nom hors règle ($_dataName) est refusée avec le message de la règle, sans compte créé')]
    public function testInscriptionRefusee(string $login): void
    {
        if (User::DELETED_USER_LOGIN === $login) {
            UserFactory::new()->compteUtilisateurSupprime()->create();
        }
        $comptes = static::getContainer()->get(UserRepository::class)->count([]);

        $this->assertRefus($this->inscription($login));
        $this->assertSame($comptes, static::getContainer()->get(UserRepository::class)->count([]));
        $this->assertSame([], $this->mailsEnvoyes());
    }

    #[TestDox('L’inscription sous « Utilisateur supprimé », compte existant, est refusée avec ses deux messages sur le nom : déjà utilisé, puis la règle')]
    public function testInscriptionSousLeCompteUtilisateurSupprime(): void
    {
        UserFactory::new()->compteUtilisateurSupprime()->create();

        $reponse = $this->inscription(User::DELETED_USER_LOGIN);

        $this->assertSame(422, $reponse->getStatusCode());
        $messages = array_column(array_filter($reponse->toArray(false)['violations'], fn (array $violation) => 'login' === $violation['propertyPath']), 'message');
        $this->assertSame(['Ce nom d\'utilisateur est déjà utilisé.', self::REFUS], $messages);
    }

    #[DataProvider('nomsRefuses')]
    #[TestDox('Un lecteur qui change son nom pour un nom hors règle ($_dataName) est refusé : rien n’est enregistré, aucune alerte ne part')]
    public function testProfilRefuse(string $login): void
    {
        $compte = $this->compte();

        $this->assertRefus($this->patch($compte, '/users/'.$compte->getId(), ['login' => $login, 'currentPassword' => self::MOT_DE_PASSE]));
        $this->assertSame([], $this->mailsEnvoyes());
        $this->assertNotNull($this->utilisateur('lecteur'));
    }

    #[TestDox('Un nom refusé ne compte pas dans la limite des 5 changements du compte par heure')]
    public function testRefusNeComptePasDansLaLimite(): void
    {
        $compte = $this->compte();
        for ($i = 1; $i <= 3; ++$i) {
            $this->assertRefus($this->patch($compte, '/users/'.$compte->getId(), ['login' => 'abc', 'currentPassword' => self::MOT_DE_PASSE]));
        }

        for ($i = 1; $i <= 5; ++$i) {
            $reponse = $this->patch($compte, '/users/'.$compte->getId(), ['login' => 'lecteur-'.$i, 'currentPassword' => self::MOT_DE_PASSE]);
            $this->assertSame(200, $reponse->getStatusCode(), 'Changement n° '.$i);
        }
    }

    #[TestDox('Un lecteur qui change son nom pour un nom valide l’enregistre et reçoit l’alerte')]
    public function testProfilAccepte(): void
    {
        $compte = $this->compte();

        $reponse = $this->patch($compte, '/users/'.$compte->getId(), ['login' => 'Lecteur_42-bis', 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertSame(200, $reponse->getStatusCode());
        $this->assertNotNull($this->utilisateur('Lecteur_42-bis'));
        $this->assertSame(['Votre nom d\'utilisateur a été modifié'], array_map(fn ($mail) => (string) $mail->getSubject(), $this->mailsEnvoyes()));
    }

    #[DataProvider('nomsRefuses')]
    #[TestDox('Un administrateur qui change le nom d’un autre pour un nom hors règle ($_dataName) est refusé, sans alerte')]
    public function testAdministrateurRefuse(string $login): void
    {
        $administrateur = UserFactory::new()->administrateur()->create(['email' => 'admin@dramatoons.test']);
        $compte = $this->compte();

        $this->assertRefus($this->patch($administrateur, '/users/'.$compte->getId(), ['login' => $login]));
        $this->assertSame([], $this->mailsEnvoyes());
        $this->assertNotNull($this->utilisateur('lecteur'));
    }

    #[TestDox('La connexion du site et de l’extension avec un nom hors règle reçoit la même réponse qu’un nom inconnu conforme')]
    public function testConnexionAvecUnNomHorsRegle(): void
    {
        $this->assertSame($this->reponseComparable($this->connexion('lecteur-inconnu', self::MOT_DE_PASSE)), $this->reponseComparable($this->connexion('mon lecteur', self::MOT_DE_PASSE)));

        $site = fn (string $login) => $this->reponseComparable(static::createClient()->request('POST', '/session/login', ['json' => ['login' => $login, 'password' => self::MOT_DE_PASSE]]));
        $this->assertSame($site('lecteur-inconnu'), $site('mon lecteur'));
        $this->assertSame(401, $site('mon lecteur')[0]);
    }

    #[TestDox('Limite acceptée : l’administration refuse d’enregistrer une modification du compte « Utilisateur supprimé », dont le nom ne suit pas la règle')]
    public function testCompteUtilisateurSupprime(): void
    {
        $administrateur = UserFactory::new()->administrateur()->create(['email' => 'admin@dramatoons.test']);
        $supprime = UserFactory::new()->compteUtilisateurSupprime()->create();

        $this->assertRefus($this->patch($administrateur, '/users/'.$supprime->getId(), ['roles' => ['ROLE_MODO']]));
    }
}
