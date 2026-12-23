<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\BaseDesFuitesSimulee;
use App\Tests\Factory\UserFactory;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Mot de passe fuité : changement imposé à la connexion (POST /session/login, /login et /users/mot-de-passe-fuite)')]
final class MotDePasseFuiteTest extends ApiTestCase
{
    private const FUITE = 'motdepassemotdepasse';
    private const NOUVEAU = 'un nouveau mot de passe jamais fuité';
    private const MESSAGE = 'Votre mot de passe figure dans une fuite de données connue. Connectez-vous sur le site pour en choisir un nouveau.';

    private function compte(string $motDePasse = self::FUITE, array $attributs = []): User
    {
        BaseDesFuitesSimulee::fuite(self::FUITE);

        return UserFactory::new()->avecMotDePasse($motDePasse)->create($attributs + ['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);
    }

    private function site(string $login, string $motDePasse): ResponseInterface
    {
        return static::createClient()->request('POST', '/session/login', ['json' => ['login' => $login, 'password' => $motDePasse]]);
    }

    private function changer(string $actuel, string $nouveau, string $login = 'lecteur'): ResponseInterface
    {
        return $this->post(null, '/users/mot-de-passe-fuite', ['login' => $login, 'currentPassword' => $actuel, 'password' => $nouveau]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function connexions(): iterable
    {
        yield 'sur le site' => ['site'];
        yield 'dans l’extension' => ['extension'];
    }

    private function seConnecter(string $ou, string $login, string $motDePasse): ResponseInterface
    {
        return 'site' === $ou ? $this->site($login, $motDePasse) : $this->connexion($login, $motDePasse);
    }

    #[DataProvider('connexions')]
    #[TestDox('Connexion $_dataName avec un mot de passe fuité : refusée (403, message, type « mot-de-passe-fuite »), sans session ni jeton')]
    public function testConnexionRefusee(string $ou): void
    {
        $this->compte();

        $reponse = $this->seConnecter($ou, 'lecteur', self::FUITE);

        $this->assertSame(403, $reponse->getStatusCode());
        $this->assertSame(['code' => 403, 'message' => self::MESSAGE, 'type' => 'mot-de-passe-fuite'], $reponse->toArray(false));
        $this->assertArrayNotHasKey('www-authenticate', $reponse->getHeaders(false));
        foreach ($reponse->getHeaders(false)['set-cookie'] ?? [] as $cookie) {
            $this->assertStringStartsWith('REMEMBERME=deleted;', $cookie, 'Aucun cookie de session ni « se souvenir de moi »');
        }
    }

    #[TestDox('La vérification porte sur le mot de passe tapé, ses lettres accentuées ramenées à une seule forme')]
    public function testAccentsTapesAPart(): void
    {
        $compose = 'mot de passe accentué fuité';
        BaseDesFuitesSimulee::fuite($compose);
        UserFactory::new()->avecMotDePasse($compose)->create(['login' => 'lecteur']);

        $this->assertSame(403, $this->site('lecteur', \Normalizer::normalize($compose, \Normalizer::FORM_D))->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function motsDePasseAcceptes(): iterable
    {
        foreach (self::connexions() as $nom => [$ou]) {
            yield 'non fuité, '.$nom => [$ou, 'un mot de passe jamais fuité'];
            yield 'court non fuité, '.$nom => [$ou, 'azerty'];
        }
    }

    #[DataProvider('motsDePasseAcceptes')]
    #[TestDox('Connexion avec un mot de passe $_dataName : connecté, après vérification dans la base des fuites')]
    public function testConnexionAcceptee(string $ou, string $motDePasse): void
    {
        $this->compte($motDePasse);

        $this->assertSame(200, $this->seConnecter($ou, 'lecteur', $motDePasse)->getStatusCode());
        $this->assertNotNull(BaseDesFuitesSimulee::derniereRequete(), 'La base des fuites est interrogée');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pannes(): iterable
    {
        foreach (self::connexions() as $nom => [$ou]) {
            yield 'base en erreur, '.$nom => [$ou, 'erreur'];
            yield 'base trop lente, '.$nom => [$ou, 'lenteur'];
        }
    }

    #[DataProvider('pannes')]
    #[TestDox('Mot de passe fuité, $_dataName : connecté normalement, et noté dans le journal de sécurité')]
    public function testBaseIndisponible(string $ou, string $panne): void
    {
        $this->compte();
        BaseDesFuitesSimulee::panne($panne);

        $this->assertSame(200, $this->seConnecter($ou, 'lecteur', self::FUITE)->getStatusCode());
        $journal = static::getContainer()->get('monolog.handler.securite');
        $this->assertInstanceOf(TestHandler::class, $journal);
        $this->assertTrue($journal->hasRecordThatContains('sans vérification des fuites', Level::Warning));
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, string}>
     */
    public static function autresRefus(): iterable
    {
        foreach (self::connexions() as $nom => [$ou]) {
            yield 'mauvais mot de passe, '.$nom => [$ou, 'lecteur', [], 'Invalid credentials.'];
            yield 'login inconnu, '.$nom => [$ou, 'inconnu', [], 'Invalid credentials.'];
            yield 'compte désactivé, '.$nom => [$ou, 'lecteur', ['publish' => false], 'Votre compte a été désactivé.'];
        }
    }

    #[DataProvider('autresRefus')]
    #[TestDox('Connexion refusée pour une autre raison ($_dataName) : refus habituel (401), sans interroger la base des fuites')]
    public function testAutreRefus(string $ou, string $login, array $attributs, string $message): void
    {
        $this->compte(self::FUITE, $attributs);
        $motDePasse = [] === $attributs && 'lecteur' === $login ? 'faux mot de passe' : self::FUITE;

        $reponse = $this->seConnecter($ou, $login, $motDePasse);

        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame($message, $reponse->toArray(false)['message']);
        $this->assertNull(BaseDesFuitesSimulee::derniereRequete(), 'La base des fuites n’est pas interrogée');
    }

    #[DataProvider('connexions')]
    #[TestDox('Trop de tentatives $_dataName : bloqué (429) sans interroger la base des fuites, même avec le mot de passe fuité')]
    public function testBlocage(string $ou): void
    {
        $this->compte();
        for ($i = 0; $i < 5; ++$i) {
            $this->seConnecter($ou, 'lecteur', 'faux');
        }

        $this->assertSame(429, $this->seConnecter($ou, 'lecteur', self::FUITE)->getStatusCode());
        $this->assertNull(BaseDesFuitesSimulee::derniereRequete());
    }

    #[TestDox('Les sessions déjà ouvertes d’un compte au mot de passe fuité continuent, sans interroger la base des fuites : session du site, « se souvenir de moi », jeton et renouvellement de l’extension')]
    public function testSessionsOuvertesSansVerification(): void
    {
        $utilisateur = $this->compte();
        BaseDesFuitesSimulee::panne('erreur');
        $navigateur = static::createClient();
        $this->assertSame(200, $navigateur->request('POST', '/session/login', ['json' => ['login' => 'lecteur', 'password' => self::FUITE]])->getStatusCode());
        $seSouvenir = $navigateur->getKernelBrowser()->getCookieJar()->get('REMEMBERME');
        $this->assertNotNull($seSouvenir);
        $renouvellement = $this->connexion('lecteur', self::FUITE)->toArray()['refresh_token'];
        BaseDesFuitesSimulee::reinitialiser();
        BaseDesFuitesSimulee::fuite(self::FUITE);

        $navigateur->getKernelBrowser()->getKernel()->shutdown();
        $this->assertSame(200, $navigateur->request('GET', '/me')->getStatusCode(), 'Session du site');
        $sansSession = static::createClient();
        $sansSession->getKernelBrowser()->getCookieJar()->set($seSouvenir);
        $this->assertSame(200, $sansSession->request('GET', '/me')->getStatusCode(), 'Reconnexion par « se souvenir de moi »');
        $this->assertSame(200, $this->client($utilisateur)->request('GET', '/me')->getStatusCode(), 'Jeton de l’extension');
        $this->assertSame(200, $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $renouvellement]])->getStatusCode(), 'Renouvellement de l’extension');
        $this->assertNull(BaseDesFuitesSimulee::derniereRequete(), 'La base des fuites n’est pas interrogée');
    }

    #[TestDox('Le nouveau mot de passe choisi permet de se connecter sur le site et dans l’extension ; l’ancien ne connecte plus')]
    public function testChangement(): void
    {
        $this->compte();

        $this->assertSame(204, $this->changer(self::FUITE, self::NOUVEAU)->getStatusCode());

        $this->assertSame(200, $this->site('lecteur', self::NOUVEAU)->getStatusCode());
        $this->assertSame(200, $this->connexion('lecteur', self::NOUVEAU)->getStatusCode());
        $this->assertSame(401, $this->connexion('lecteur', self::FUITE)->getStatusCode());
    }

    #[TestDox('Le changement envoie l’alerte de mot de passe, coupe les sessions ouvertes, rend inutilisables les liens de mot de passe oublié et annule l’adresse en attente')]
    public function testEffetsDuChangement(): void
    {
        $utilisateur = $this->compte(self::FUITE, ['pendingEmail' => 'nouvelle@dramatoons.test']);
        $sessionOuverte = $this->client($utilisateur);
        // Session de l'extension ouverte avant : la base en panne laisse passer le mot de passe fuité
        BaseDesFuitesSimulee::panne('erreur');
        $renouvellement = $this->connexion('lecteur', self::FUITE)->toArray()['refresh_token'];
        $autreNavigateur = static::createClient();
        $this->assertSame(200, $autreNavigateur->request('POST', '/session/login', ['json' => ['login' => 'lecteur', 'password' => self::FUITE]])->getStatusCode());
        BaseDesFuitesSimulee::reinitialiser();
        BaseDesFuitesSimulee::fuite(self::FUITE);
        $this->post(null, '/users/forgot-password', ['email' => 'lecteur@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'lecteur@dramatoons.test');

        $this->changer(self::FUITE, self::NOUVEAU);
        $this->assertResponseStatusCodeSame(204);
        $alerte = $this->mailEnvoye();

        $this->assertEmailAddressContains($alerte, 'To', 'lecteur@dramatoons.test');
        $this->assertEmailSubjectContains($alerte, 'Votre mot de passe a été modifié');
        $this->assertSame(401, $sessionOuverte->request('GET', '/me')->getStatusCode(), 'La session ouverte avant est coupée');
        $autreNavigateur->getKernelBrowser()->getKernel()->shutdown();
        $this->assertSame(401, $autreNavigateur->request('GET', '/me')->getStatusCode(), 'La session du site d’un autre navigateur est fermée');
        $this->client()->request('POST', '/token/refresh', ['json' => ['refresh_token' => $renouvellement]]);
        $this->assertResponseStatusCodeSame(401, 'La session de l’extension ne se renouvelle plus');
        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'encore un autre mot de passe']);
        $this->assertResponseStatusCodeSame(404);
        static::ensureKernelShutdown();
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'lecteur'])->getPendingEmail());
    }

    #[TestDox('Un compte sans email change son mot de passe sans alerte')]
    public function testCompteSansEmail(): void
    {
        $this->compte(self::FUITE, ['email' => null]);

        $this->assertSame(204, $this->changer(self::FUITE, self::NOUVEAU)->getStatusCode());
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function pannesOuNon(): iterable
    {
        yield 'base des fuites disponible' => [null];
        yield 'base des fuites en erreur' => ['erreur'];
    }

    #[TestDox('L’ancien mot de passe fuité retapé comme nouveau est refusé par la règle des fuites, sans changement ni email')]
    public function testAncienFuiteRetape(): void
    {
        $this->compte();

        $reponse = $this->changer(self::FUITE, self::FUITE);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(['Ce mot de passe figure dans une fuite de données connue : choisissez-en un autre.'], array_column($reponse->toArray(false)['violations'], 'message'));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(403, $this->site('lecteur', self::FUITE)->getStatusCode(), 'Le mot de passe n’a pas changé');
    }

    #[TestDox('L’ancien mot de passe court et fuité retapé comme nouveau est refusé par la seule règle de longueur')]
    public function testAncienCourtRetape(): void
    {
        BaseDesFuitesSimulee::fuite('azerty');
        UserFactory::new()->avecMotDePasse('azerty')->create(['login' => 'lecteur', 'email' => 'lecteur@dramatoons.test']);

        $reponse = $this->changer('azerty', 'azerty');

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame(['Le mot de passe doit contenir au moins 15 caractères.'], array_column($reponse->toArray(false)['violations'], 'message'));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(403, $this->site('lecteur', 'azerty')->getStatusCode(), 'Le mot de passe n’a pas changé');
    }

    #[DataProvider('pannesOuNon')]
    #[TestDox('Un nouveau mot de passe identique à l’ancien est refusé (422 sous le champ), $_dataName')]
    public function testIdentiqueALAncien(?string $panne): void
    {
        $ancien = 'ancien mot de passe assez long';
        $this->compte($ancien);
        if (null !== $panne) {
            BaseDesFuitesSimulee::panne($panne);
        }

        $reponse = $this->changer($ancien, $ancien);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertSame([['propertyPath' => 'password', 'message' => 'Choisissez un mot de passe différent de l\'actuel.']], array_map(
            static fn (array $violation): array => ['propertyPath' => $violation['propertyPath'], 'message' => $violation['message']],
            $reponse->toArray(false)['violations'],
        ));
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, string}>
     */
    public static function identifiantsRefuses(): iterable
    {
        yield 'mot de passe actuel faux' => ['lecteur', 'faux mot de passe', [], 'Identifiants incorrects.'];
        yield 'login inconnu' => ['inconnu', self::FUITE, [], 'Identifiants incorrects.'];
        yield 'compte désactivé' => ['lecteur', self::FUITE, ['publish' => false], 'Votre compte a été désactivé.'];
    }

    #[DataProvider('identifiantsRefuses')]
    #[TestDox('Changement refusé, $_dataName : 401 sans en-tête WWW-Authenticate, le mot de passe ne change pas')]
    public function testIdentifiantsRefuses(string $login, string $actuel, array $attributs, string $message): void
    {
        $this->compte(self::FUITE, $attributs);

        $reponse = $this->changer($actuel, self::NOUVEAU, $login);

        $this->assertSame(401, $reponse->getStatusCode());
        $this->assertSame($message, $reponse->toArray(false)['detail']);
        $this->assertArrayNotHasKey('www-authenticate', $reponse->getHeaders(false));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(401, $this->connexion('lecteur', self::NOUVEAU)->getStatusCode(), 'Le nouveau mot de passe n’a pas été enregistré');
    }

    #[TestDox('Les essais de changement comptent dans la limite des tentatives de connexion : bloqué après 5 échecs, même avec le bon mot de passe actuel, et la connexion aussi')]
    public function testTentativesComptees(): void
    {
        $this->compte();
        for ($i = 0; $i < 5; ++$i) {
            $this->assertSame(401, $this->changer('faux mot de passe', self::NOUVEAU)->getStatusCode(), 'Échec n° '.($i + 1));
        }

        $reponse = $this->changer(self::FUITE, self::NOUVEAU);
        $this->assertSame(429, $reponse->getStatusCode());
        $this->assertArrayHasKey('retry-after', $reponse->getHeaders(false));
        $this->assertSame(429, $this->site('lecteur', self::FUITE)->getStatusCode());
    }

    #[TestDox('Une connexion arrêtée pour un mot de passe fuité remet à zéro les tentatives du compte, comme une connexion réussie : les fautes de frappe d’avant ne bloquent pas le changement')]
    public function testRefusPourFuiteRemetAZero(): void
    {
        $this->compte();
        for ($i = 0; $i < 4; ++$i) {
            $this->site('lecteur', 'faux');
        }
        $this->assertSame(403, $this->site('lecteur', self::FUITE)->getStatusCode());

        for ($i = 0; $i < 4; ++$i) {
            $this->assertSame(401, $this->site('lecteur', 'faux')->getStatusCode(), 'Échec n° '.($i + 1).' après la remise à zéro');
        }
        $this->assertSame(204, $this->changer(self::FUITE, self::NOUVEAU)->getStatusCode());
    }

    #[TestDox('Un changement réussi remet à zéro les tentatives du compte, comme une connexion réussie')]
    public function testRemiseAZero(): void
    {
        $this->compte();
        for ($i = 0; $i < 4; ++$i) {
            $this->changer('faux mot de passe', self::NOUVEAU);
        }

        $this->assertSame(204, $this->changer(self::FUITE, self::NOUVEAU)->getStatusCode());

        for ($i = 0; $i < 4; ++$i) {
            $this->site('lecteur', 'faux');
        }
        $this->assertSame(200, $this->site('lecteur', self::NOUVEAU)->getStatusCode());
    }
}
