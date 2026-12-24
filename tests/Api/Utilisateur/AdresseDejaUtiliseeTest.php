<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\BaseDesFuitesSimulee;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Adresse email déjà utilisée par un autre compte : même réponse qu’une adresse libre, sans lien, et email de tentative à son titulaire')]
final class AdresseDejaUtiliseeTest extends ApiTestCase
{
    private const MOT_DE_PASSE = 'mon secret de lecture';
    private const DEJA_UTILISEE = 'Cette adresse email est déjà utilisée.';
    private const SUJET_TENTATIVE = 'Tentative d\'utilisation de votre adresse email';

    private function titulaire(array $attributs = []): User
    {
        return UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create($attributs + ['login' => 'titulaire', 'email' => 'prise@dramatoons.test']);
    }

    private function inscription(string $login, string $email, string $motDePasse = self::MOT_DE_PASSE): ResponseInterface
    {
        return $this->post(null, '/users', ['login' => $login, 'email' => $email, 'plainPassword' => $motDePasse]);
    }

    /**
     * Réponse sans ce qui change d'un compte à l'autre (identifiants, login, adresses, dates) : ce qui reste doit être
     * identique pour une adresse libre et pour une adresse déjà utilisée.
     *
     * @return array{int, array<string, mixed>}
     */
    private function reponseSansLeCompte(ResponseInterface $reponse): array
    {
        [$code, $corps] = $this->reponseComparable($reponse);
        unset($corps['id'], $corps['login'], $corps['email'], $corps['pendingEmail'], $corps['created'], $corps['updated'], $corps['lastLogin']);

        return [$code, $corps];
    }

    /**
     * @return array{email: ?string, pending_email: ?string, password: string, login: string}
     */
    private function enBase(int $id): array
    {
        $ligne = static::getContainer()->get('doctrine')->getConnection()
            ->fetchAssociative('SELECT email, pending_email, password, login FROM user WHERE id = ?', [$id]);
        $this->assertIsArray($ligne);

        return $ligne;
    }

    private function assertMailDeTentative(Email $mail, string $destinataire): void
    {
        $this->assertEmailAddressContains($mail, 'To', $destinataire);
        $this->assertEmailSubjectContains($mail, self::SUJET_TENTATIVE);
        $this->assertEmailHtmlBodyContains($mail, 'connectez-vous avec votre nom d\'utilisateur, titulaire,');
        $this->assertEmailHtmlBodyContains($mail, 'Mot de passe oublié');
        $this->assertEmailHtmlBodyNotContains($mail, 'nouveau');
        $this->assertStringNotContainsString('/verify?', (string) $mail->getHtmlBody());
    }

    private function violations(ResponseInterface $reponse): array
    {
        $this->assertSame(422, $reponse->getStatusCode());

        return array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath');
    }

    public static function adressesPrises(): iterable
    {
        yield 'écrite comme celle du titulaire' => ['prise@dramatoons.test'];
        yield 'écrite avec d’autres majuscules' => ['PRISE@Dramatoons.test'];
    }

    #[DataProvider('adressesPrises')]
    #[TestDox('Inscription avec une adresse déjà utilisée, $_dataName : même réponse qu’une adresse libre, compte créé avec l’adresse en attente, connexion possible, aucun lien, email de tentative au titulaire, dont le compte ne change pas')]
    public function testInscription(string $adresse): void
    {
        $titulaire = $this->titulaire();
        $avant = $this->enBase($titulaire->getId());

        $libre = $this->reponseSansLeCompte($this->inscription('libre', 'libre@dramatoons.test'));
        $this->lienDeVerification('libre@dramatoons.test');
        $reponse = $this->inscription('nouveau', $adresse);

        $this->assertSame($libre, $this->reponseSansLeCompte($reponse));
        $this->assertMailDeTentative($this->mailEnvoye(), 'prise@dramatoons.test');
        $nouveau = static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']);
        $this->assertSame(['email' => null, 'pending_email' => $adresse], array_intersect_key($this->enBase($nouveau->getId()), ['email' => 0, 'pending_email' => 0]));
        $this->assertSame($avant, $this->enBase($titulaire->getId()));
        $this->connexion('nouveau', self::MOT_DE_PASSE);
        $this->assertResponseIsSuccessful();
        $this->connexion('titulaire', self::MOT_DE_PASSE);
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Une adresse libre reçoit toujours son lien de validation à l’inscription, sans email de tentative')]
    public function testInscriptionAvecUneAdresseLibre(): void
    {
        $this->titulaire();

        $this->inscription('nouveau', 'libre@dramatoons.test');

        $this->assertResponseStatusCodeSame(201);
        $this->lienDeVerification('libre@dramatoons.test');
        $this->assertCount(1, $this->mailsEnvoyes());
    }

    #[TestDox('Un lecteur qui enregistre dans son profil une adresse déjà utilisée : même réponse qu’une adresse libre, adresse en attente, aucun lien, email de tentative au titulaire et avis de changement à son ancienne adresse, comme pour une adresse libre')]
    public function testProfil(): void
    {
        $titulaire = $this->titulaire();
        $avant = $this->enBase($titulaire->getId());
        $premier = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => 'nouveau-1', 'email' => 'ancienne-1@dramatoons.test']);
        $second = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => 'nouveau-2', 'email' => 'ancienne-2@dramatoons.test']);

        $libre = $this->reponseSansLeCompte($this->patch($premier, '/users/'.$premier->getId(), ['email' => 'libre@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE]));
        $this->lienDeVerification('libre@dramatoons.test');
        $this->mailA('ancienne-1@dramatoons.test');
        $reponse = $this->patch($second, '/users/'.$second->getId(), ['email' => 'prise@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertSame($libre, $this->reponseSansLeCompte($reponse));
        $this->assertCount(2, $this->mailsEnvoyes());
        $this->assertMailDeTentative($this->mailA('prise@dramatoons.test'), 'prise@dramatoons.test');
        $this->assertEmailSubjectContains($this->mailA('ancienne-2@dramatoons.test'), 'Demande de changement de votre adresse email');
        $this->assertSame(['email' => 'ancienne-2@dramatoons.test', 'pending_email' => 'prise@dramatoons.test'], array_intersect_key($this->enBase($second->getId()), ['email' => 0, 'pending_email' => 0]));
        $this->assertSame($avant, $this->enBase($titulaire->getId()));
    }

    #[TestDox('Un seul email de tentative toutes les 20 minutes par titulaire : les essais suivants, à l’inscription comme dans le profil, reçoivent la même réponse, sans aucun email')]
    public function testUnEmailToutesLes20Minutes(): void
    {
        $titulaire = $this->titulaire();
        $autre = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['email' => null]);

        $premiere = $this->reponseSansLeCompte($this->inscription('nouveau-1', 'prise@dramatoons.test'));
        $this->assertMailDeTentative($this->mailEnvoye(), 'prise@dramatoons.test');
        $debut = time();

        $this->assertSame($premiere, $this->reponseSansLeCompte($this->inscription('nouveau-2', 'prise@dramatoons.test')));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->patch($autre, '/users/'.$autre->getId(), ['email' => 'prise@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->mailsEnvoyes());

        // Le prochain email ne part que 20 minutes après le premier
        $prochain = static::getContainer()->get('limiter.tentative_adresse')->create((string) $titulaire->getId())->consume(0)->getRetryAfter()->getTimestamp();
        $this->assertEqualsWithDelta($debut + 20 * 60, $prochain, 5);
    }

    #[TestDox('Le titulaire d’un compte désactivé reçoit aussi l’email de tentative')]
    public function testTitulaireDesactive(): void
    {
        $this->titulaire(['publish' => false]);

        $this->inscription('nouveau', 'prise@dramatoons.test');

        $this->assertResponseStatusCodeSame(201);
        $this->assertMailDeTentative($this->mailEnvoye(), 'prise@dramatoons.test');
    }

    #[TestDox('Redemander le lien de l’adresse déjà utilisée qu’un compte attend depuis son inscription : même réponse qu’une autre adresse, aucun email')]
    public function testRenvoiDuLien(): void
    {
        $this->titulaire();
        $this->inscription('nouveau', 'prise@dramatoons.test');
        $this->assertResponseStatusCodeSame(201);
        $libre = UserFactory::new()->emailAValider()->create();
        $this->mailsEnvoyes();

        $attendLaPrise = static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']);
        $prise = $this->reponseComparable($this->renvoyerLien($attendLaPrise));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame($this->reponseComparable($this->renvoyerLien($libre)), $prise);
    }

    #[TestDox('Une adresse déjà utilisée qui redevient libre, par le retrait de son titulaire, reçoit le lien redemandé et se valide comme toute adresse en attente')]
    public function testAdresseRedevenueLibre(): void
    {
        $titulaire = $this->titulaire();
        $this->inscription('nouveau', 'prise@dramatoons.test');
        $this->assertResponseStatusCodeSame(201);
        $this->patch($titulaire, '/users/'.$titulaire->getId(), ['email' => null, 'currentPassword' => self::MOT_DE_PASSE]);
        $this->assertResponseIsSuccessful();

        $this->renvoyerLien(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']));
        $this->verifier($this->lienDeVerification('prise@dramatoons.test'));

        $this->assertResponseStatusCodeSame(204);
        $nouveau = static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']);
        $this->assertSame(['email' => 'prise@dramatoons.test', 'pending_email' => null], array_intersect_key($this->enBase($nouveau->getId()), ['email' => 0, 'pending_email' => 0]));
    }

    #[TestDox('Inscription avec une adresse déjà utilisée et un login pris : seul le refus du login, aucun compte créé, aucun email')]
    public function testLoginPris(): void
    {
        $this->titulaire();
        UserFactory::createOne(['login' => 'pris']);

        $this->assertSame(['login' => 'Ce nom d\'utilisateur est déjà utilisé.'], $this->violations($this->inscription('pris', 'prise@dramatoons.test')));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(0, static::getContainer()->get(UserRepository::class)->count(['pendingEmail' => 'prise@dramatoons.test']));
    }

    public static function motsDePasseRefuses(): iterable
    {
        yield 'trop court' => ['court', 'Le mot de passe doit contenir au moins 15 caractères.'];
        yield 'trop long' => [str_repeat('a', 1001), 'Le mot de passe doit contenir au plus 1 000 caractères.'];
        yield 'connu des fuites' => ['motdepassemotdepasse', 'Ce mot de passe figure dans une fuite de données connue : choisissez-en un autre.'];
    }

    #[DataProvider('motsDePasseRefuses')]
    #[TestDox('Inscription avec une adresse déjà utilisée et un mot de passe $_dataName : seul ce refus, aucun email')]
    public function testMotDePasseRefuse(string $motDePasse, string $message): void
    {
        $this->titulaire();
        BaseDesFuitesSimulee::fuite('motdepassemotdepasse');

        $this->assertSame(['plainPassword' => $message], $this->violations($this->inscription('nouveau', 'prise@dramatoons.test', $motDePasse)));
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Profil avec une adresse déjà utilisée et un mot de passe actuel incorrect : seul ce refus, l’adresse n’est pas enregistrée, aucun email')]
    public function testMotDePasseActuelIncorrect(): void
    {
        $this->titulaire();
        $lecteur = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['email' => null]);

        $this->assertSame(['currentPassword' => 'Le mot de passe actuel est incorrect.'], $this->violations($this->patch($lecteur, '/users/'.$lecteur->getId(), ['email' => 'prise@dramatoons.test', 'currentPassword' => 'faux mot de passe actuel'])));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertNull($this->enBase($lecteur->getId())['pending_email']);
    }

    #[TestDox('Un administrateur qui donne à un autre compte une adresse déjà utilisée, même avec d’autres majuscules, reçoit le refus, et aucun email ne part')]
    public function testAdministrateurSurUnAutreCompte(): void
    {
        $this->titulaire();
        $compte = UserFactory::createOne(['email' => 'actuelle@dramatoons.test']);

        $reponse = $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['email' => 'PRISE@dramatoons.test']);

        $this->assertSame(['email' => self::DEJA_UTILISEE], $this->violations($reponse));
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertNull($this->enBase($compte->getId())['pending_email']);
    }

    #[TestDox('Un administrateur qui donne à un compte une adresse déjà utilisée et un login pris reçoit les deux refus ensemble')]
    public function testAdministrateurTousLesRefusEnsemble(): void
    {
        $this->titulaire();
        UserFactory::createOne(['login' => 'pris']);
        $compte = UserFactory::createOne();

        $reponse = $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['email' => 'prise@dramatoons.test', 'login' => 'pris']);

        $this->assertEqualsCanonicalizing(['email' => self::DEJA_UTILISEE, 'login' => 'Ce nom d\'utilisateur est déjà utilisé.'], $this->violations($reponse));
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    public static function sansDroitsDAdministrateur(): iterable
    {
        yield 'un modérateur' => [false];
        yield 'un administrateur sans email validé' => [true];
    }

    #[DataProvider('sansDroitsDAdministrateur')]
    #[TestDox('$_dataName qui enregistre dans son profil une adresse déjà utilisée est traité comme un lecteur : même réponse, adresse en attente, email de tentative au titulaire')]
    public function testSansDroitsDAdministrateur(bool $administrateur): void
    {
        $this->titulaire();
        $fabrique = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE);
        $compte = $administrateur
            ? $fabrique->administrateur()->create(['email' => null])
            : $fabrique->moderateur()->create();

        $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'prise@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertResponseIsSuccessful();
        $this->assertSame('prise@dramatoons.test', $this->enBase($compte->getId())['pending_email']);
        $this->assertMailDeTentative($this->mailA('prise@dramatoons.test'), 'prise@dramatoons.test');
    }

    #[TestDox('Un administrateur qui enregistre dans son propre profil une adresse déjà utilisée reçoit le refus, et aucun email ne part')]
    public function testAdministrateurDansSonProfil(): void
    {
        $this->titulaire();
        $administrateur = UserFactory::new()->administrateur()->avecMotDePasse(self::MOT_DE_PASSE)->create();

        $reponse = $this->patch($administrateur, '/users/'.$administrateur->getId(), ['email' => 'prise@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertSame(['email' => self::DEJA_UTILISEE], $this->violations($reponse));
        $this->assertCount(0, $this->mailsEnvoyes());
    }
}
