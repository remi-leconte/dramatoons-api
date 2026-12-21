<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Mime\Email;

#[TestDox('Adresse email en attente de validation, écrite par la version suivante : lecture, renvoi du lien, validation et remplacement')]
final class AdresseEnAttenteTest extends ApiTestCase
{
    private const ADRESSE_PRISE = 'Cette adresse email est déjà utilisée par un autre compte.';

    /**
     * Email, adresse en attente et validation du compte, lus en base : après un refus de la base, le compte gardé en
     * mémoire par Doctrine n'est plus celui de la base.
     *
     * @return array{email: ?string, pending_email: ?string, verified: int}
     */
    private function enBase(int $id): array
    {
        $ligne = static::getContainer()->get('doctrine')->getConnection()
            ->fetchAssociative('SELECT email, pending_email, verified FROM user WHERE id = ?', [$id]);
        $this->assertIsArray($ligne);

        return ['email' => $ligne['email'], 'pending_email' => $ligne['pending_email'], 'verified' => (int) $ligne['verified']];
    }

    private function lienPour(string $adresse): string
    {
        $this->post(null, '/users/resend-verification', ['email' => $adresse]);
        $this->assertResponseStatusCodeSame(204);

        return $this->lienDeVerification($adresse);
    }

    #[TestDox('Le compte et un administrateur à l’email validé lisent l’adresse en attente ; un autre utilisateur connecté ne la lit pas')]
    public function testLecture(): void
    {
        $compte = UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);
        $url = '/users/'.$compte->getId();

        $this->assertSame('attente@dramatoons.test', $this->client($compte)->request('GET', $url)->toArray()['pendingEmail']);
        $this->assertSame('attente@dramatoons.test', $this->client(UserFactory::new()->administrateur()->create())->request('GET', $url)->toArray()['pendingEmail']);
        $this->assertArrayNotHasKey('pendingEmail', $this->client(UserFactory::createOne())->request('GET', $url)->toArray());
    }

    #[TestDox('Un administrateur à l’email non validé et un modérateur ne lisent pas l’adresse en attente d’un autre compte')]
    public function testLectureRefusee(): void
    {
        $compte = UserFactory::createOne(['pendingEmail' => 'attente@dramatoons.test']);
        $url = '/users/'.$compte->getId();

        foreach ([UserFactory::new()->administrateur()->create(['verified' => false]), UserFactory::new()->moderateur()->create()] as $lecteur) {
            $this->assertArrayNotHasKey('pendingEmail', $this->client($lecteur)->request('GET', $url)->toArray());
        }
    }

    #[TestDox('L’adresse en attente ne s’écrit ni à l’inscription, ni par le compte, ni par un administrateur : rien n’est mis en attente, et aucun mail n’y part')]
    public function testLectureSeule(): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['pendingEmail' => null]);
        $autre = UserFactory::createOne(['pendingEmail' => 'attente@dramatoons.test']);
        $ecritures = [
            fn () => $this->patch($compte, '/users/'.$compte->getId(), ['pendingEmail' => 'forcee@dramatoons.test', 'currentPassword' => 'secret']),
            fn () => $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$autre->getId(), ['pendingEmail' => 'forcee@dramatoons.test']),
            fn () => $this->post(null, '/users', ['login' => 'nouveau', 'email' => 'nouveau@dramatoons.test', 'pendingEmail' => 'forcee@dramatoons.test', 'plainPassword' => 'mon secret de lecture']),
        ];

        foreach ($ecritures as $ecriture) {
            $ecriture();
            foreach ($this->mailsEnvoyes() as $mail) {
                $this->assertInstanceOf(Email::class, $mail);
                $this->assertNotContains('forcee@dramatoons.test', array_map(fn ($adresse) => $adresse->getAddress(), $mail->getTo()));
            }
        }

        $this->assertNull($this->enBase($compte->getId())['pending_email']);
        $this->assertSame('attente@dramatoons.test', $this->enBase($autre->getId())['pending_email']);
        $nouveau = static::getContainer()->get(UserRepository::class)->findOneBy(['login' => 'nouveau']);
        $this->assertNotNull($nouveau);
        $this->assertNull($this->enBase((int) $nouveau->getId())['pending_email']);
    }

    #[TestDox('Un compte sans adresse en attente n’en a pas dans la réponse')]
    public function testLectureSansAdresseEnAttente(): void
    {
        $compte = UserFactory::createOne();

        $this->assertArrayNotHasKey('pendingEmail', $this->client($compte)->request('GET', '/users/'.$compte->getId())->toArray());
    }

    #[TestDox('Redemander le lien avec une adresse en attente l’envoie à cette adresse, à chaque compte qui l’attend, avec la même réponse que pour une adresse inconnue')]
    public function testRenvoiVersLAdresseEnAttente(): void
    {
        $premier = UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);
        $second = UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);

        $inconnue = $this->reponseComparable($this->post(null, '/users/resend-verification', ['email' => 'inconnue@dramatoons.test']));
        $this->assertCount(0, $this->mailsEnvoyes());
        $enAttente = $this->reponseComparable($this->post(null, '/users/resend-verification', ['email' => 'attente@dramatoons.test']));

        $this->assertSame($inconnue, $enAttente);
        $this->assertCount(2, $this->mailsEnvoyes());
        $ids = [];
        foreach ($this->mailsEnvoyes() as $mail) {
            $this->assertEmailAddressContains($mail, 'To', 'attente@dramatoons.test');
            $this->assertSame(1, preg_match('#[?&;]id=(\d+)#', (string) $mail->getHtmlBody(), $id));
            $ids[] = (int) $id[1];
        }
        sort($ids);
        $this->assertSame([$premier->getId(), $second->getId()], $ids);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function titulaires(): iterable
    {
        yield 'validée' => [true];
        yield 'non validée' => [false];
    }

    #[DataProvider('titulaires')]
    #[TestDox('Redemander le lien pour une adresse en attente qui est déjà l’email ($_dataName) d’un autre compte n’envoie rien au compte qui l’attend, avec la même réponse')]
    public function testRenvoiVersUneAdresseDejaUtilisee(bool $validee): void
    {
        $titulaire = UserFactory::createOne(['email' => 'ATTENTE@dramatoons.test', 'verified' => $validee]);
        UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);

        $inconnue = $this->reponseComparable($this->post(null, '/users/resend-verification', ['email' => 'inconnue@dramatoons.test']));
        $prise = $this->reponseComparable($this->post(null, '/users/resend-verification', ['email' => 'attente@dramatoons.test']));

        $this->assertSame($inconnue, $prise);
        // Seul le titulaire non validé reçoit, comme avant, le lien de son propre compte
        $this->assertCount($validee ? 0 : 1, $this->mailsEnvoyes());
        if (!$validee) {
            parse_str($this->lienDeVerification('ATTENTE@dramatoons.test'), $parametres);
            $this->assertSame((string) $titulaire->getId(), $parametres['id']);
        }
    }

    #[TestDox('Redemander le lien avec l’email non validé d’un compte qui attend une autre adresse n’envoie rien à cet email')]
    public function testRenvoiVersLEmailDUnCompteQuiAttendUneAutreAdresse(): void
    {
        UserFactory::createOne(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);

        $this->post(null, '/users/resend-verification', ['email' => 'actuelle@dramatoons.test']);

        $this->assertResponseStatusCodeSame(204);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Le lien reçu pour l’adresse en attente d’un compte sans email la valide : elle devient son email, validé ; réutilisé, il redit que l’email est validé')]
    public function testValidation(): void
    {
        $compte = UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);
        $lien = $this->lienPour('attente@dramatoons.test');

        $this->verifier($lien);

        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(['email' => 'attente@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($compte->getId()));
        $this->verifier($lien);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(['email' => 'attente@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($compte->getId()));
    }

    #[TestDox('Un lien envoyé à l’email d’un compte qui attend depuis une autre adresse est refusé : 404, et rien ne change')]
    public function testLienDeLEmailQuandUneAdresseEstEnAttente(): void
    {
        $compte = UserFactory::createOne(['email' => 'actuelle@dramatoons.test', 'verified' => false]);
        $lien = $this->lienPour('actuelle@dramatoons.test');
        static::getContainer()->get('doctrine')->getConnection()->update('user', ['pending_email' => 'attente@dramatoons.test'], ['id' => $compte->getId()]);

        $this->verifier($lien);

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame(['email' => 'actuelle@dramatoons.test', 'pending_email' => 'attente@dramatoons.test', 'verified' => 0], $this->enBase($compte->getId()));
    }

    #[TestDox('L’adresse en attente validée remplace l’email validé du compte, et le lien de mot de passe oublié envoyé à l’ancien email ne sert plus')]
    public function testValidationRemplaceLEmail(): void
    {
        $compte = UserFactory::createOne(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test', 'verified' => true]);
        $this->post(null, '/users/forgot-password', ['email' => 'actuelle@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'actuelle@dramatoons.test');

        $this->verifier($this->lienPour('attente@dramatoons.test'));

        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(['email' => 'attente@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($compte->getId()));
        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe']);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Le lien d’une adresse en attente validée entre-temps par un autre compte est refusé : 409, et aucun des deux comptes ne change')]
    public function testAdressePriseEntreTemps(): void
    {
        $compte = UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);
        $lien = $this->lienPour('attente@dramatoons.test');
        $titulaire = UserFactory::createOne(['email' => 'ATTENTE@dramatoons.test', 'verified' => true]);

        $reponse = $this->verifier($lien);

        $this->assertResponseStatusCodeSame(409);
        $this->assertSame(self::ADRESSE_PRISE, $reponse->toArray(false)['detail']);
        $this->assertSame(['email' => null, 'pending_email' => 'attente@dramatoons.test', 'verified' => 0], $this->enBase($compte->getId()));
        $this->assertSame(['email' => 'ATTENTE@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($titulaire->getId()));
    }

    #[TestDox('Le lien d’une adresse en attente qu’un autre compte prend au même instant est refusé par la base : 409 avec le même message, sans panne, et le compte ne change pas')]
    public function testAdressePriseAuMemeInstant(): void
    {
        $compte = UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);
        $lien = $this->lienPour('attente@dramatoons.test');
        $client = $this->client();
        $connexion = static::getContainer()->get('doctrine')->getConnection();
        // L'autre compte prend l'adresse juste après le contrôle de celui-ci, comme deux requêtes simultanées
        static::getContainer()->get('doctrine')->getManager()->getEventManager()->addEventListener(Events::preUpdate, new class($connexion) {
            public function __construct(private readonly Connection $connexion) {}

            public function preUpdate(PreUpdateEventArgs $evenement): void
            {
                if ($evenement->getObject() instanceof User) {
                    $this->connexion->insert('user', ['login' => 'autre', 'email' => 'attente@dramatoons.test', 'verified' => 1, 'roles' => '["ROLE_USER"]', 'password' => 'x', 'created' => '2026-01-01 00:00:00', 'updated' => '2026-01-01 00:00:00']);
                }
            }
        });

        $reponse = $client->request('POST', '/users/verify?'.$lien);

        $this->assertSame(409, $reponse->getStatusCode());
        $this->assertSame(self::ADRESSE_PRISE, $reponse->toArray(false)['detail']);
        $this->assertSame(['email' => null, 'pending_email' => 'attente@dramatoons.test', 'verified' => 0], $this->enBase($compte->getId()));
    }

    /**
     * @return iterable<string, array{bool, ?string}>
     */
    public static function ecrituresDirectes(): iterable
    {
        yield 'nouvel email du compte' => [false, 'nouvelle@dramatoons.test'];
        yield 'retrait par le compte' => [false, null];
        yield 'nouvel email donné par un administrateur' => [true, 'nouvelle@dramatoons.test'];
    }

    #[DataProvider('ecrituresDirectes')]
    #[TestDox('Une écriture directe de l’email ($_dataName) remplace l’adresse en attente, dont le lien est alors refusé : 404')]
    public function testEcritureDirecte(bool $parUnAdministrateur, ?string $email): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test', 'verified' => true]);
        $lien = $this->lienPour('attente@dramatoons.test');

        if ($parUnAdministrateur) {
            $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), ['email' => $email]);
        } else {
            $this->patch($compte, '/users/'.$compte->getId(), ['email' => $email, 'currentPassword' => 'secret']);
        }
        $this->assertResponseIsSuccessful();
        $this->assertSame(['email' => $email, 'pending_email' => null, 'verified' => 0], $this->enBase($compte->getId()));

        $this->verifier($lien);
        $this->assertResponseStatusCodeSame(404);
        $this->assertSame(['email' => $email, 'pending_email' => null, 'verified' => 0], $this->enBase($compte->getId()));
    }

    #[TestDox('Un changement de login seul garde l’adresse en attente')]
    public function testChangementDeLoginSeul(): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['pendingEmail' => 'attente@dramatoons.test']);

        $this->patch($compte, '/users/'.$compte->getId(), ['login' => 'autre-login', 'currentPassword' => 'secret']);

        $this->assertResponseIsSuccessful();
        $this->assertSame('attente@dramatoons.test', $this->enBase($compte->getId())['pending_email']);
    }
}
