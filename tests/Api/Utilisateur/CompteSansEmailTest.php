<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\UserMailer;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Email facultatif : inscription et retrait sans adresse, compte sans email modifiable, email unique en base')]
final class CompteSansEmailTest extends ApiTestCase
{
    private const MOT_DE_PASSE = 'mon secret de lecture';

    private function relire(int $id): User
    {
        static::ensureKernelShutdown();

        return static::getContainer()->get(UserRepository::class)->find($id);
    }

    private function sansEmail(string $login = 'lecteur'): User
    {
        return UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['login' => $login, 'email' => null, 'verified' => false]);
    }

    /** Compte à l'adresse validée, qui pourrait créer un webtoon. */
    private function avecEmailValide(): User
    {
        return UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['email' => 'retire@dramatoons.test', 'verified' => true]);
    }

    /** Ce qu'envoie le profil : email null, avec le login ; un champ vide est aussi accepté. */
    private function retirerParLeTitulaire(User $compte, ?string $email = null): ResponseInterface
    {
        return $this->patch($compte, '/users/'.$compte->getId(), ['login' => $compte->getLogin(), 'email' => $email, 'currentPassword' => self::MOT_DE_PASSE]);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function emailsRetires(): iterable
    {
        yield 'email null, comme le profil' => [null];
        yield 'email vide' => [''];
    }

    /** Ce qu'envoie la fiche d'administration : email null, avec le login et le rôle. */
    private function retirerParUnAdministrateur(User $compte): ResponseInterface
    {
        return $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['login' => $compte->getLogin(), 'email' => null, 'roles' => ['ROLE_USER']]);
    }

    /**
     * @return iterable<string, array{array<string, ?string>}>
     */
    public static function inscriptionsSansEmail(): iterable
    {
        yield 'champ absent' => [[]];
        yield 'champ nul' => [['email' => null]];
        yield 'champ vide' => [['email' => '']];
        yield 'champ fait d’espaces' => [['email' => '   ']];
    }

    /**
     * @param array<string, ?string> $email
     */
    #[DataProvider('inscriptionsSansEmail')]
    #[TestDox('Inscription sans email ($_dataName) : compte créé sans adresse, non vérifié, aucun mail, connexion par le login')]
    public function testInscriptionSansEmail(array $email): void
    {
        $this->post(null, '/users', ['login' => 'nouveau', 'plainPassword' => self::MOT_DE_PASSE] + $email);

        $this->assertResponseStatusCodeSame(201);
        $compte = static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']);
        $this->assertNotNull($compte);
        $this->assertNull($compte->getEmail());
        $this->assertFalse($compte->isVerified());
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(200, $this->connexion('nouveau', self::MOT_DE_PASSE)->getStatusCode());
    }

    #[TestDox('Plusieurs inscriptions sans email : tous les comptes sont créés')]
    public function testPlusieursInscriptionsSansEmail(): void
    {
        foreach (['premier', 'deuxieme', 'troisieme'] as $login) {
            $this->post(null, '/users', ['login' => $login, 'email' => null, 'plainPassword' => self::MOT_DE_PASSE]);
            $this->assertResponseStatusCodeSame(201);
        }

        $this->assertSame(3, static::getContainer()->get(UserRepository::class)->count(['email' => null]));
    }

    #[DataProvider('emailsRetires')]
    #[TestDox('Un lecteur à l’email validé le retire avec son mot de passe actuel ($_dataName) : plus d’adresse, non vérifié, aucun mail, création d’un webtoon refusée (403)')]
    public function testRetraitParLeTitulaire(?string $email): void
    {
        $compte = $this->avecEmailValide();

        $this->retirerParLeTitulaire($compte, $email);

        $this->assertResponseStatusCodeSame(200);
        $relu = $this->relire($compte->getId());
        $this->assertNull($relu->getEmail());
        $this->assertFalse($relu->isVerified());
        $this->assertCount(0, $this->mailsEnvoyes());
        $this->post($relu, '/webtoons', ['title' => ['title' => 'Refusé'], 'status' => 'ongoing']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, WebtoonFactory::repository()->count([]));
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

    #[DataProvider('motsDePasseActuelsRefuses')]
    #[TestDox('Un lecteur qui retire son email avec un mot de passe actuel $_dataName : 422 sur le mot de passe actuel, adresse et validation gardées')]
    public function testRetraitRefuse(?string $motDePasseActuel): void
    {
        $compte = $this->avecEmailValide();

        $reponse = $this->patch($compte, '/users/'.$compte->getId(), ['email' => ''] + (null === $motDePasseActuel ? [] : ['currentPassword' => $motDePasseActuel]));

        $this->assertSame(422, $reponse->getStatusCode());
        $violations = array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath');
        $this->assertSame('Le mot de passe actuel est incorrect.', $violations['currentPassword'] ?? null);
        $relu = $this->relire($compte->getId());
        $this->assertSame('retire@dramatoons.test', $relu->getEmail());
        $this->assertTrue($relu->isVerified());
    }

    #[TestDox('Un administrateur retire l’email d’un autre compte, avec ce qu’envoie la fiche d’administration : plus d’adresse, non vérifié, aucun mail')]
    public function testRetraitParUnAdministrateur(): void
    {
        $compte = $this->avecEmailValide();

        $this->retirerParUnAdministrateur($compte);

        $this->assertResponseStatusCodeSame(200);
        $relu = $this->relire($compte->getId());
        $this->assertNull($relu->getEmail());
        $this->assertFalse($relu->isVerified());
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Un administrateur ne retire pas son propre email par l’administration, sans son mot de passe actuel : 422 sur le mot de passe actuel seulement (le site renvoie alors au profil), adresse et validation gardées')]
    public function testRetraitDeSonPropreEmailParLAdministration(): void
    {
        $administrateur = UserFactory::new()->administrateur()->create(['email' => 'admin@dramatoons.test', 'verified' => true]);

        $reponse = $this->patch($administrateur, '/users/'.$administrateur->getId(), ['login' => $administrateur->getLogin(), 'email' => null, 'roles' => ['ROLE_ADMIN']]);

        $this->assertSame(422, $reponse->getStatusCode());
        $violations = array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath');
        $this->assertSame(['currentPassword' => 'Le mot de passe actuel est incorrect.'], $violations);
        $relu = $this->relire($administrateur->getId());
        $this->assertSame('admin@dramatoons.test', $relu->getEmail());
        $this->assertTrue($relu->isVerified());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function auteursDuRetrait(): iterable
    {
        yield 'par le titulaire' => [false];
        yield 'par un administrateur' => [true];
    }

    #[DataProvider('auteursDuRetrait')]
    #[TestDox('Après un retrait de l’email $_dataName, l’adresse en attente est retirée aussi, leurs liens ne servent plus (vérification et mot de passe oublié en 404), le compte n’est plus validé, et l’adresse retirée reçoit un avis')]
    public function testLiensDeLAdresseRetiree(bool $parUnAdministrateur): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['email' => 'retire@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);
        $this->post(null, '/users/resend-verification', ['email' => 'attente@dramatoons.test']);
        $lien = $this->lienDeVerification('attente@dramatoons.test');
        $this->post(null, '/users/forgot-password', ['email' => 'retire@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'retire@dramatoons.test');

        $parUnAdministrateur ? $this->retirerParUnAdministrateur($compte) : $this->retirerParLeTitulaire($compte);
        $this->assertResponseStatusCodeSame(200);
        $avis = $this->mailEnvoye();
        $this->assertEmailAddressContains($avis, 'To', 'retire@dramatoons.test');
        $this->assertEmailSubjectContains($avis, 'Votre adresse email a été retirée de votre compte');
        $this->assertEmailHtmlBodyContains($avis, 'Si ce n\'est pas vous, connectez-vous, changez votre mot de passe, puis remettez votre adresse depuis votre profil.');

        $this->assertSame(404, $this->verifier($lien)->getStatusCode());
        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe tout neuf']);
        $this->assertResponseStatusCodeSame(404);
        $relu = $this->relire($compte->getId());
        $this->assertFalse($relu->isVerified());
        $this->assertNull($relu->getPendingEmail());
        $this->assertSame(200, $this->connexion($compte->getLogin(), self::MOT_DE_PASSE)->getStatusCode());
    }

    #[TestDox('Après un retrait de l’email, une demande de mot de passe oublié ou de lien de vérification pour l’adresse retirée : 204, aucun mail')]
    public function testDemandesPourLAdresseRetiree(): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['email' => 'retire@dramatoons.test']);
        $this->retirerParLeTitulaire($compte);
        $this->assertResponseStatusCodeSame(200);

        $this->post(null, '/users/forgot-password', ['email' => 'retire@dramatoons.test']);
        $this->assertResponseStatusCodeSame(204);
        $this->post(null, '/users/resend-verification', ['email' => 'retire@dramatoons.test']);
        $this->assertResponseStatusCodeSame(204);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Un email déjà pris, même écrit autrement en majuscules, est refusé à l’inscription : 422 « Cette adresse email est déjà utilisée. », un seul compte avec cette adresse')]
    public function testEmailDejaPrisAutrementEcrit(): void
    {
        UserFactory::createOne(['email' => 'pris@dramatoons.test']);

        $reponse = $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'PRIS@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE]);

        $this->assertSame(422, $reponse->getStatusCode());
        $violations = array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath');
        $this->assertSame('Cette adresse email est déjà utilisée.', $violations['email'] ?? null);
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']));
        $this->assertSame(1, static::getContainer()->get(UserRepository::class)->count(['email' => 'pris@dramatoons.test']));
    }

    #[TestDox('La base refuse elle-même deux comptes de même email, et accepte plusieurs comptes sans email')]
    public function testUniciteEnBase(): void
    {
        $this->sansEmail('premier');
        $this->sansEmail('deuxieme');
        UserFactory::createOne(['email' => 'meme@dramatoons.test']);

        $this->expectException(UniqueConstraintViolationException::class);
        UserFactory::createOne(['email' => 'meme@dramatoons.test']);
    }

    /**
     * @return iterable<string, array{array{login: string, email: string}, string}>
     */
    public static function autresInscriptions(): iterable
    {
        // Pas de cas « même email » : l'adresse saisie attend sa validation, et plusieurs comptes peuvent l'attendre (fiche 0015)
        yield 'même login' => [['login' => 'nouveau', 'email' => 'autre@dramatoons.test'], 'nouveau'];
    }

    /**
     * @param array{login: string, email: string} $autre
     */
    #[DataProvider('autresInscriptions')]
    #[TestDox('Inscription simultanée à une autre avec le $_dataName : la base refuse la seconde, qui reçoit 409 (conflit) avec un message neutre, noté comme avertissement et non comme panne')]
    public function testInscriptionsSimultanees(array $autre, string $valeurEnDouble): void
    {
        $client = $this->client();
        $journal = new TestHandler();
        $logger = static::getContainer()->get('monolog.logger.request');
        $this->assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($journal);
        $connexion = static::getContainer()->get('doctrine')->getConnection();
        // L'autre inscription est enregistrée juste après la validation de celle-ci, comme deux requêtes simultanées
        static::getContainer()->get('doctrine')->getManager()->getEventManager()->addEventListener(Events::prePersist, new class($connexion, $autre) {
            /** @param array{login: string, email: string} $autre */
            public function __construct(private readonly Connection $connexion, private readonly array $autre) {}

            public function prePersist(PrePersistEventArgs $evenement): void
            {
                if ($evenement->getObject() instanceof User) {
                    $this->connexion->insert('user', $this->autre + ['roles' => '["ROLE_USER"]', 'password' => 'x', 'created' => '2026-01-01 00:00:00', 'updated' => '2026-01-01 00:00:00']);
                }
            }
        });

        $reponse = $client->request('POST', '/users', [
            'json' => ['login' => 'nouveau', 'email' => 'meme@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertSame(409, $reponse->getStatusCode());
        $corps = $reponse->getContent(false);
        $this->assertSame('Ce login vient d’être pris par un autre compte.', $reponse->toArray(false)['detail']);
        foreach (['SQLSTATE', 'INSERT', $valeurEnDouble] as $fuite) {
            $this->assertStringNotContainsString($fuite, $corps);
        }
        $this->assertTrue($journal->hasWarningThatContains('ConflictHttpException'));
        $this->assertFalse($journal->hasCriticalRecords());
        $this->assertFalse($journal->hasErrorRecords());
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['pendingEmail' => 'meme@dramatoons.test', 'login' => 'nouveau']));
        $this->assertSame(1, static::getContainer()->get(UserRepository::class)->count([]));
    }

    #[TestDox('Un compte sans email se connecte, suit un webtoon et change son suivi')]
    public function testConnexionEtSuivis(): void
    {
        $compte = $this->sansEmail();
        $webtoon = WebtoonFactory::new()->publie()->create();

        $this->assertSame(200, $this->connexion('lecteur', self::MOT_DE_PASSE)->getStatusCode());
        $suivi = $this->post($compte, '/webtoon_users', ['webtoon' => '/webtoons/'.$webtoon->getId(), 'state' => 'reading']);
        $this->assertResponseStatusCodeSame(201);
        $this->patch($compte, '/webtoon_users/'.$suivi->toArray()['id'], ['bookmark' => 3, 'rate' => 4, 'state' => 'pause']);
        $this->assertResponseStatusCodeSame(200);
    }

    #[TestDox('Un compte sans email change son login avec son mot de passe actuel, en renvoyant un email vide comme le fait son profil : accepté, toujours sans email')]
    public function testChangementDeLogin(): void
    {
        $compte = $this->sansEmail();

        $this->patch($compte, '/users/'.$compte->getId(), ['login' => 'nouveau-login', 'email' => null, 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertResponseIsSuccessful();
        $relu = $this->relire($compte->getId());
        $this->assertSame('nouveau-login', $relu->getLogin());
        $this->assertNull($relu->getEmail());
    }

    #[TestDox('Un compte sans email change son mot de passe avec son mot de passe actuel : accepté, le nouveau connecte')]
    public function testChangementDeMotDePasse(): void
    {
        $compte = $this->sansEmail();

        $this->patch($compte, '/users/'.$compte->getId(), ['plainPassword' => 'nouveau mot de passe tout neuf', 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(200, $this->connexion('lecteur', 'nouveau mot de passe tout neuf')->getStatusCode());
    }

    #[TestDox('Un compte sans email ajoute une adresse avec son mot de passe actuel : en attente, lien envoyé, qui en fait l’email du compte, validé')]
    public function testAjoutDUnEmail(): void
    {
        $compte = $this->sansEmail();

        $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'ajoute@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertResponseIsSuccessful();
        $lien = $this->lienDeVerification('ajoute@dramatoons.test');
        $this->assertSame('ajoute@dramatoons.test', $this->relire($compte->getId())->getPendingEmail());
        $this->assertFalse($this->relire($compte->getId())->isVerified());
        $this->assertSame(204, $this->verifier($lien)->getStatusCode());
        $this->assertSame('ajoute@dramatoons.test', $this->relire($compte->getId())->getEmail());
        $this->assertTrue($this->relire($compte->getId())->isVerified());
    }

    #[DataProvider('motsDePasseActuelsRefuses')]
    #[TestDox('Un compte sans email qui ajoute une adresse avec un mot de passe actuel $_dataName : 422 sur le mot de passe actuel, toujours sans email, aucun mail')]
    public function testAjoutRefuse(?string $motDePasseActuel): void
    {
        $compte = $this->sansEmail();

        $reponse = $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'ajoute@dramatoons.test'] + (null === $motDePasseActuel ? [] : ['currentPassword' => $motDePasseActuel]));

        $this->assertSame(422, $reponse->getStatusCode());
        $violations = array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath');
        $this->assertSame('Le mot de passe actuel est incorrect.', $violations['currentPassword'] ?? null);
        $this->assertNull($this->relire($compte->getId())->getEmail());
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Un administrateur change le rôle d’un compte sans email, puis le désactive : accepté, toujours sans email')]
    public function testModificationParUnAdministrateur(): void
    {
        $compte = $this->sansEmail();
        $administrateur = UserFactory::new()->administrateur()->create();

        $this->patch($administrateur, '/users/'.$compte->getId(), ['roles' => ['ROLE_MODO']]);
        $this->assertResponseIsSuccessful();
        $this->patch($administrateur, '/users/'.$compte->getId(), ['publish' => false]);
        $this->assertResponseIsSuccessful();

        $relu = $this->relire($compte->getId());
        $this->assertSame('ROLE_MODO', $relu->getRole());
        $this->assertFalse($relu->isPublish());
        $this->assertNull($relu->getEmail());
    }

    #[TestDox('Un administrateur change le login d’un compte sans email, avec ce qu’envoie la fiche d’administration (email null, rôle) : accepté, toujours sans email')]
    public function testChangementDeLoginParUnAdministrateur(): void
    {
        $compte = $this->sansEmail();

        $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['login' => 'nouveau-login', 'email' => null, 'roles' => ['ROLE_USER']]);

        $this->assertResponseStatusCodeSame(200);
        $relu = $this->relire($compte->getId());
        $this->assertSame('nouveau-login', $relu->getLogin());
        $this->assertNull($relu->getEmail());
    }

    #[TestDox('Le service des mails refuse d’écrire à un compte sans adresse, pour la vérification comme pour le mot de passe oublié : aucun mail')]
    public function testAucunMailSansAdresse(): void
    {
        $mailer = static::getContainer()->get(UserMailer::class);
        $compte = $this->sansEmail();

        foreach ([
            fn () => $mailer->sendVerificationEmail($compte),
            fn () => $mailer->sendForgotPasswordEmail($compte, new ResetPasswordToken('jeton', new \DateTimeImmutable('+1 hour'), time())),
        ] as $envoi) {
            try {
                $envoi();
                $this->fail('Un mail est parti vers un compte sans adresse.');
            } catch (\LogicException) {
            }
        }
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('GET /me d’un compte sans email : pas d’email dans la réponse, non vérifié')]
    public function testMeSansEmail(): void
    {
        $compte = $this->sansEmail();

        $me = $this->client($compte)->request('GET', '/me')->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertArrayNotHasKey('email', $me);
        $this->assertFalse($me['verified']);
    }

    #[TestDox('La liste des utilisateurs se filtre et se trie par email avec des comptes sans email')]
    public function testListeAvecDesComptesSansEmail(): void
    {
        $this->sansEmail('sans-adresse-liste');
        UserFactory::createOne(['login' => 'avec-adresse-liste', 'email' => 'liste@dramatoons.test']);
        $administrateur = UserFactory::new()->administrateur()->create();

        $tri = $this->client($administrateur)->request('GET', '/users', ['query' => ['login' => 'adresse-liste', 'order' => ['email' => 'asc']]]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['sans-adresse-liste', 'avec-adresse-liste'], array_column($tri->toArray()['member'], 'login'));

        $filtre = $this->client($administrateur)->request('GET', '/users', ['query' => ['email' => 'liste@']]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['avec-adresse-liste'], array_column($filtre->toArray()['member'], 'login'));
    }
}
