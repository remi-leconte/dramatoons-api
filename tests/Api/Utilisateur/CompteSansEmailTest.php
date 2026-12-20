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

#[TestDox('Préparation de l’email facultatif : email toujours exigé, compte sans email (créé par la version suivante) modifiable, email unique en base')]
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

    /** Retire l'adresse en base, comme le fera la version suivante : l'API de cette version le refuse. */
    private function retirerEnBase(string $login): void
    {
        static::getContainer()->get('doctrine')->getConnection()->update('user', ['email' => null], ['login' => $login]);
    }

    private function assertEmailObligatoire(ResponseInterface $reponse): void
    {
        $this->assertSame(422, $reponse->getStatusCode());
        $violations = array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath');
        $this->assertSame("L'email est obligatoire.", $violations['email'] ?? null);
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
    #[TestDox('Inscription sans email ($_dataName) : 422 « L’email est obligatoire. », aucun compte créé')]
    public function testInscriptionSansEmailRefusee(array $email): void
    {
        $reponse = $this->post(null, '/users', ['login' => 'nouveau', 'plainPassword' => self::MOT_DE_PASSE] + $email);

        $this->assertEmailObligatoire($reponse);
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']));
    }

    #[TestDox('Un lecteur ne vide pas son email, même avec son mot de passe actuel : 422, adresse gardée')]
    public function testRetraitParLeTitulaireRefuse(): void
    {
        $compte = UserFactory::new()->avecMotDePasse(self::MOT_DE_PASSE)->create(['email' => 'garde@dramatoons.test']);

        $reponse = $this->patch($compte, '/users/'.$compte->getId(), ['email' => '', 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertEmailObligatoire($reponse);
        $this->assertSame('garde@dramatoons.test', $this->relire($compte->getId())->getEmail());
    }

    #[TestDox('Un administrateur ne vide pas l’email d’un autre compte : 422, adresse gardée')]
    public function testRetraitParUnAdministrateurRefuse(): void
    {
        $compte = UserFactory::createOne(['email' => 'garde@dramatoons.test']);

        $reponse = $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['email' => null]);

        $this->assertEmailObligatoire($reponse);
        $this->assertSame('garde@dramatoons.test', $this->relire($compte->getId())->getEmail());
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
        yield 'même email' => [['login' => 'autre', 'email' => 'meme@dramatoons.test'], 'meme@dramatoons.test'];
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
        $this->assertSame('Ce login ou cet email vient d’être pris par un autre compte.', $reponse->toArray(false)['detail']);
        foreach (['SQLSTATE', 'INSERT', $valeurEnDouble] as $fuite) {
            $this->assertStringNotContainsString($fuite, $corps);
        }
        $this->assertTrue($journal->hasWarningThatContains('ConflictHttpException'));
        $this->assertFalse($journal->hasCriticalRecords());
        $this->assertFalse($journal->hasErrorRecords());
        $this->assertNull(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'meme@dramatoons.test', 'login' => 'nouveau']));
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

    #[TestDox('Un compte sans email ajoute une adresse avec son mot de passe actuel : enregistrée, non vérifiée, lien envoyé, qui vérifie l’adresse')]
    public function testAjoutDUnEmail(): void
    {
        $compte = $this->sansEmail();

        $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'ajoute@dramatoons.test', 'currentPassword' => self::MOT_DE_PASSE]);

        $this->assertResponseIsSuccessful();
        $lien = $this->lienDeVerification('ajoute@dramatoons.test');
        $this->assertSame('ajoute@dramatoons.test', $this->relire($compte->getId())->getEmail());
        $this->assertFalse($this->relire($compte->getId())->isVerified());
        $this->assertSame(204, $this->verifier($lien)->getStatusCode());
        $this->assertTrue($this->relire($compte->getId())->isVerified());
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
    #[TestDox('Un compte sans email qui ajoute une adresse avec un mot de passe actuel $_dataName : 422 sur le mot de passe actuel, toujours sans email, aucun mail')]
    public function testAjoutRefuse(?string $motDePasseActuel): void
    {
        $compte = $this->sansEmail();

        $reponse = $this->patch($compte, '/users/'.$compte->getId(), ['email' => 'ajoute@dramatoons.test'] + (null === $motDePasseActuel ? [] : ['currentPassword' => $motDePasseActuel]));

        $this->assertSame(422, $reponse->getStatusCode());
        $violations = array_column($reponse->toArray(false)['violations'], 'message', 'propertyPath');
        $this->assertSame('Le mot de passe actuel est incorrect.', $violations['currentPassword'] ?? null);
        $this->assertNull($this->relire($compte->getId())->getEmail());
        $this->assertEmailCount(0);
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
        $this->assertEmailCount(0);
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

    #[TestDox('Le lien de vérification d’un compte qui n’a plus d’adresse est refusé : 404, le compte reste non vérifié')]
    public function testLienDeVerificationSansAdresse(): void
    {
        $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'retire@dramatoons.test', 'plainPassword' => self::MOT_DE_PASSE]);
        $lien = $this->lienDeVerification('retire@dramatoons.test');
        $this->retirerEnBase('nouveau');

        $this->assertSame(404, $this->verifier($lien)->getStatusCode());
        $this->assertFalse(static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau'])->isVerified());
    }

    #[TestDox('Une demande de mot de passe oublié ou de lien de vérification pour l’ancienne adresse d’un compte sans email : 204, aucun mail')]
    public function testDemandesPourUnCompteSansEmail(): void
    {
        UserFactory::createOne(['login' => 'ancien', 'email' => 'ancienne@dramatoons.test', 'verified' => false]);
        $this->retirerEnBase('ancien');

        $this->post(null, '/users/forgot-password', ['email' => 'ancienne@dramatoons.test']);
        $this->assertResponseStatusCodeSame(204);
        $this->post(null, '/users/resend-verification', ['email' => 'ancienne@dramatoons.test']);
        $this->assertResponseStatusCodeSame(204);
        $this->assertEmailCount(0);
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
