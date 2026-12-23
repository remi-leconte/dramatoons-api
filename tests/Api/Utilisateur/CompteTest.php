<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\RefreshToken;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Compte : inscription (POST /users), connexion (POST /login) et session de l’extension (POST /token/refresh)')]
final class CompteTest extends ApiTestCase
{
    /**
     * @param array<string, mixed> $donnees
     */
    private function inscription(array $donnees): ResponseInterface
    {
        return $this->post(null, '/users', $donnees + ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'mon secret de lecture']);
    }

    private function utilisateur(string $login): ?User
    {
        return static::getContainer()->get(UserRepository::class)->findOneBy(['login' => $login]);
    }

    private function jeton(string $jeton): RefreshToken
    {
        return static::getContainer()->get('doctrine')->getRepository(RefreshToken::class)->findOneBy(['refreshToken' => $jeton]);
    }

    #[TestDox('Un visiteur crée un compte : rôle utilisateur, compte actif, adresse en attente de validation et pas encore d’email')]
    public function testInscription(): void
    {
        $this->inscription([]);

        $this->assertResponseStatusCodeSame(201);
        $utilisateur = $this->utilisateur('nouveau');
        $this->assertNull($utilisateur->getEmail());
        $this->assertSame('nouveau@dramatoons.test', $utilisateur->getPendingEmail());
        $this->assertSame('ROLE_USER', $utilisateur->getRole());
        $this->assertTrue($utilisateur->isPublish());
        $this->assertFalse($utilisateur->isVerified());
    }

    #[TestDox('À l’inscription, les rôles, l’état du compte et la vérification envoyés sont ignorés')]
    public function testInscriptionChampsProteges(): void
    {
        $this->inscription(['roles' => ['ROLE_ADMIN'], 'publish' => false, 'verified' => true]);

        $this->assertResponseStatusCodeSame(201);
        $utilisateur = $this->utilisateur('nouveau');
        $this->assertSame(['ROLE_USER'], $utilisateur->getRoles());
        $this->assertTrue($utilisateur->isPublish());
        $this->assertFalse($utilisateur->isVerified());
    }

    #[TestDox('Un compte créé par un administrateur connecté est lui aussi un utilisateur actif, au email non vérifié')]
    public function testInscriptionParUnAdministrateur(): void
    {
        $this->post(UserFactory::new()->administrateur()->create(), '/users', [
            'login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'plainPassword' => 'mon secret de lecture',
            'roles' => ['ROLE_ADMIN'], 'publish' => false, 'verified' => true,
        ]);

        $this->assertResponseStatusCodeSame(201);
        $utilisateur = $this->utilisateur('nouveau');
        $this->assertSame(['ROLE_USER'], $utilisateur->getRoles());
        $this->assertTrue($utilisateur->isPublish());
        $this->assertFalse($utilisateur->isVerified());
    }

    #[TestDox('Le login et le mot de passe sont obligatoires : 422 (l’email est facultatif)')]
    public function testInscriptionChampsObligatoires(): void
    {
        foreach (['login', 'plainPassword'] as $champ) {
            $this->inscription([$champ => '']);
            $this->assertResponseStatusCodeSame(422);
        }
    }

    #[TestDox('Sans mot de passe, l’inscription est refusée : 422')]
    public function testInscriptionSansMotDePasse(): void
    {
        $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test']);

        $this->assertResponseStatusCodeSame(422);
        $this->assertNull($this->utilisateur('nouveau'));
    }

    #[TestDox('À l’inscription, le mot de passe est enregistré haché, jamais en clair')]
    public function testInscriptionMotDePasseHache(): void
    {
        $this->inscription([]);

        $this->assertResponseStatusCodeSame(201);
        $hash = $this->utilisateur('nouveau')->getPassword();
        $this->assertNotSame('mon secret de lecture', $hash);
        $this->assertTrue(password_verify('mon secret de lecture', $hash));
        $this->connexion('nouveau', 'mon secret de lecture');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Le champ password n’est jamais écrit par le client, quel que soit le groupe d’écriture')]
    public function testChampPasswordJamaisEcrit(): void
    {
        // À l'inscription, un password écrit serait aussitôt remplacé par le hachage de plainPassword : aucune
        // réponse HTTP ne le montrerait, seul le désérialiseur le peut
        $serializer = static::getContainer()->get(SerializerInterface::class);

        foreach (['user:write', 'user:patch:owner', 'user:patch:admin'] as $groupe) {
            $utilisateur = $serializer->denormalize(['password' => 'clair', 'plainPassword' => 'secret'], User::class, null, ['groups' => [$groupe]]);
            $this->assertNull($utilisateur->getPassword(), 'Groupe '.$groupe);
        }
    }

    #[TestDox('Un login ou un email qui n’est pas un texte : 422, avec la violation sur ce champ')]
    public function testInscriptionMauvaisType(): void
    {
        foreach (['login' => ['x'], 'email' => 123] as $champ => $valeur) {
            $reponse = $this->inscription([$champ => $valeur]);
            $this->assertResponseStatusCodeSame(422);
            $this->assertContains($champ, array_column($reponse->toArray(false)['violations'] ?? [], 'propertyPath'), 'Champ : '.$champ);
        }
    }

    #[TestDox('Le login est unique : 422')]
    public function testInscriptionLoginUnique(): void
    {
        UserFactory::createOne(['login' => 'pris']);

        $this->inscription(['login' => 'pris']);
        $this->assertResponseStatusCodeSame(422);
    }

    #[TestDox('On se connecte avec son login et son mot de passe : jetons et compte renvoyés ; la date de dernière connexion est enregistrée')]
    public function testConnexionParLogin(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'lastLogin' => null]);

        $reponse = $this->connexion('lecteur', 'secret');

        $this->assertResponseIsSuccessful();
        $this->assertArrayHasKey('token', $reponse->toArray());
        $this->assertArrayHasKey('refresh_token', $reponse->toArray());
        $this->assertSame(['id' => $utilisateur->getId(), 'login' => 'lecteur', 'roles' => ['ROLE_USER']], $reponse->toArray()['user']);
        $this->assertNotNull($this->utilisateur('lecteur')->getLastLogin());
    }

    #[TestDox('On ne se connecte pas avec son email, ni avec un mauvais mot de passe : 401')]
    public function testConnexionRefusee(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);

        $this->connexion('lecteur@dramatoons.test', 'secret');
        $this->assertResponseStatusCodeSame(401);

        $this->connexion('lecteur', 'mauvais');
        $this->assertResponseStatusCodeSame(401);
    }

    #[TestDox('Un compte désactivé ne peut pas se connecter : 401 « Votre compte a été désactivé. », type compte-desactive')]
    public function testCompteDesactive(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'publish' => false]);

        $this->connexion('lecteur', 'secret');

        $this->assertResponseStatusCodeSame(401);
        $this->assertJsonContains(['message' => 'Votre compte a été désactivé.', 'type' => 'compte-desactive']);
    }

    #[TestDox('Un compte désactivé avec un mauvais mot de passe : même refus qu’un login inconnu, sans dire qu’il est désactivé')]
    public function testCompteDesactiveMauvaisMotDePasse(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'publish' => false]);

        $inconnu = $this->connexion('inconnu', 'mauvais');
        $desactive = $this->connexion('lecteur', 'mauvais');

        $this->assertSame(401, $desactive->getStatusCode());
        $this->assertSame($inconnu->toArray(false), $desactive->toArray(false));
        $this->assertSame('Invalid credentials.', $desactive->toArray(false)['message']);
        $this->assertArrayNotHasKey('type', $desactive->toArray(false));
    }

    #[TestDox('Un email non vérifié n’empêche pas de se connecter ni de lire ses listes (le reste : EmailNonValideTest)')]
    public function testEmailNonVerifie(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur', 'verified' => false]);

        $this->connexion('lecteur', 'secret');
        $this->assertResponseIsSuccessful();

        $this->listing($utilisateur, 'catalogue');

        $this->client($utilisateur)->request('GET', '/me');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Extension : le jeton dure 15 min ; chaque renouvellement donne un nouveau jeton de renouvellement, valable 15 jours à partir de ce renouvellement')]
    public function testDureeDeSession(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $connexion = $this->connexion('lecteur', 'secret')->toArray();

        $jeton = json_decode(base64_decode(strtr(explode('.', $connexion['token'])[1], '-_', '+/')), true);
        $this->assertSame(900, $jeton['exp'] - $jeton['iat']);
        $this->assertEqualsWithDelta((new \DateTimeImmutable('+15 days'))->getTimestamp(), $this->jeton($connexion['refresh_token'])->getValid()->getTimestamp(), 60);

        // Jeton vieilli de 10 jours : le renouvellement doit repartir pour 15 jours, pas garder l'échéance de la connexion
        $this->jeton($connexion['refresh_token'])->setValid(new \DateTimeImmutable('+5 days'));
        static::getContainer()->get('doctrine')->getManager()->flush();

        $renouvellement = $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $connexion['refresh_token']]])->toArray();
        $this->assertResponseIsSuccessful();
        $this->assertArrayHasKey('token', $renouvellement);
        $this->assertNotSame($connexion['refresh_token'], $renouvellement['refresh_token']);
        $this->assertEqualsWithDelta((new \DateTimeImmutable('+15 days'))->getTimestamp(), $this->jeton($renouvellement['refresh_token'])->getValid()->getTimestamp(), 60);
    }

    #[TestDox('Extension : un jeton de renouvellement inutilisé depuis plus de 15 jours est refusé : 401')]
    public function testSessionInutiliseeDepuisQuinzeJours(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $jeton = $this->connexion('lecteur', 'secret')->toArray()['refresh_token'];
        $this->jeton($jeton)->setValid(new \DateTimeImmutable('-1 minute'));
        static::getContainer()->get('doctrine')->getManager()->flush();

        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]]);

        $this->assertResponseStatusCodeSame(401);
    }

    #[TestDox('Extension : la session finit 60 jours après la connexion, même renouvelée chaque jour ; l’échéance ne recule pas au renouvellement, une nouvelle connexion repart pour 60 jours')]
    public function testDureeMaximaleDeSession(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $jeton = $this->connexion('lecteur', 'secret')->toArray()['refresh_token'];
        $this->assertEqualsWithDelta((new \DateTimeImmutable('+60 days'))->getTimestamp(), $this->jeton($jeton)->getFamilyValid()->getTimestamp(), 60);

        // Connexion faite il y a 58 jours : le renouvellement ne donne que les 2 jours qui restent
        $echeance = new \DateTimeImmutable('+2 days');
        $this->jeton($jeton)->setFamilyValid($echeance);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $renouvellement = $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]])->toArray();
        $this->assertResponseIsSuccessful();
        $nouveau = $this->jeton($renouvellement['refresh_token']);
        $this->assertSame($echeance->getTimestamp(), $nouveau->getFamilyValid()->getTimestamp());
        $this->assertSame($echeance->getTimestamp(), $nouveau->getValid()->getTimestamp());

        // Les 60 jours passés, la session est refusée, même avec un jeton utilisé la veille
        $nouveau->setFamilyValid(new \DateTimeImmutable('-1 minute'))->setValid(new \DateTimeImmutable('-1 minute'));
        static::getContainer()->get('doctrine')->getManager()->flush();
        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $renouvellement['refresh_token']]]);
        $this->assertResponseStatusCodeSame(401);

        $reconnexion = $this->connexion('lecteur', 'secret')->toArray()['refresh_token'];
        $this->assertEqualsWithDelta((new \DateTimeImmutable('+60 days'))->getTimestamp(), $this->jeton($reconnexion)->getFamilyValid()->getTimestamp(), 60);
    }

    #[TestDox('Un jeton de renouvellement ne sert qu’une fois : 401 à la seconde utilisation')]
    public function testJetonDeRenouvellementAUsageUnique(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $jeton = $this->connexion('lecteur', 'secret')->toArray()['refresh_token'];

        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]]);
        $this->assertResponseIsSuccessful();

        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]]);
        $this->assertResponseStatusCodeSame(401);
    }

    #[TestDox('Un jeton de renouvellement émis avant les familles de jetons (sans famille) renouvelle toujours la session, une seule fois ; le nouveau jeton a une famille')]
    public function testJetonSansFamille(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $jeton = $this->connexion('lecteur', 'secret')->toArray()['refresh_token'];
        $this->assertSame(1, static::getContainer()->get('doctrine')->getManager()->createQueryBuilder()
            ->update(RefreshToken::class, 'r')->set('r.family', 'NULL')->set('r.familyValid', 'NULL')
            ->where('r.refreshToken = :jeton')->andWhere('r.family IS NOT NULL')->setParameter('jeton', $jeton)
            ->getQuery()->execute());

        $renouvellement = $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]])->toArray();
        $this->assertResponseIsSuccessful();
        $this->assertArrayHasKey('token', $renouvellement);
        $this->assertNotNull(static::getContainer()->get('doctrine')->getRepository(RefreshToken::class)
            ->findOneBy(['refreshToken' => $renouvellement['refresh_token']])->getFamily());

        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $renouvellement['refresh_token']]]);
        $this->assertResponseIsSuccessful();

        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]]);
        $this->assertResponseStatusCodeSame(401);
    }

    #[TestDox('Un compte désactivé ne peut plus renouveler sa session : 401, sans le type du refus de connexion')]
    public function testRenouvellementCompteDesactive(): void
    {
        UserFactory::new()->avecMotDePasse('secret')->create(['login' => 'lecteur']);
        $jeton = $this->connexion('lecteur', 'secret')->toArray()['refresh_token'];
        $this->utilisateur('lecteur')->setPublish(false);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $reponse = $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $jeton]]);

        $this->assertResponseStatusCodeSame(401);
        $this->assertArrayNotHasKey('type', $reponse->toArray(false));
    }
}
