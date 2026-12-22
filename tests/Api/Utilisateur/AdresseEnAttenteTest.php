<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261222120000;
use Psr\Log\NullLogger;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Mime\Email;

#[TestDox('Adresse email en attente de validation : saisie, lecture, renvoi du lien, validation, remplacement, annulation et reprise des comptes existants')]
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

    #[TestDox('L’adresse en attente ne s’écrit pas directement, ni à l’inscription, ni par le compte, ni par un administrateur : seule l’adresse saisie dans l’email y va, et aucun mail ne part à l’adresse forcée')]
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
        $this->assertSame('nouveau@dramatoons.test', $this->enBase((int) $nouveau->getId())['pending_email']);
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

    #[TestDox('Redemander le lien pour une adresse en attente qui est déjà l’email d’un autre compte n’envoie rien au compte qui l’attend, avec la même réponse')]
    public function testRenvoiVersUneAdresseDejaUtilisee(): void
    {
        UserFactory::createOne(['email' => 'ATTENTE@dramatoons.test']);
        UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);

        $inconnue = $this->reponseComparable($this->post(null, '/users/resend-verification', ['email' => 'inconnue@dramatoons.test']));
        $prise = $this->reponseComparable($this->post(null, '/users/resend-verification', ['email' => 'attente@dramatoons.test']));

        $this->assertSame($inconnue, $prise);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Redemander le lien avec l’email d’un compte, qu’il attende ou non une autre adresse, n’envoie rien à cet email, déjà validé')]
    public function testRenvoiVersLEmailDUnCompteQuiAttendUneAutreAdresse(): void
    {
        UserFactory::createOne(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);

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
     * @return iterable<string, array{bool}>
     */
    public static function auteurs(): iterable
    {
        yield 'par le compte' => [false];
        yield 'par un administrateur' => [true];
    }

    /**
     * @param array<string, mixed> $donnees
     */
    private function modifier(User $compte, bool $parUnAdministrateur, array $donnees): void
    {
        if ($parUnAdministrateur) {
            $this->patch(UserFactory::new()->administrateur()->create(), '/users/'.$compte->getId(), $donnees);
        } else {
            $this->patch($compte, '/users/'.$compte->getId(), $donnees + ['currentPassword' => 'secret']);
        }
        $this->assertResponseIsSuccessful();
    }

    #[DataProvider('auteurs')]
    #[TestDox('Une nouvelle adresse enregistrée $_dataName remplace l’adresse en attente, dont le lien est refusé (404) ; le lien de la nouvelle en fait l’email du compte')]
    public function testRemplacement(bool $parUnAdministrateur): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);
        $ancienLien = $this->lienPour('attente@dramatoons.test');

        $this->modifier($compte, $parUnAdministrateur, ['email' => 'nouvelle@dramatoons.test']);
        $nouveauLien = $this->lienDeVerification('nouvelle@dramatoons.test');
        $this->assertSame(['email' => 'actuelle@dramatoons.test', 'pending_email' => 'nouvelle@dramatoons.test', 'verified' => 1], $this->enBase($compte->getId()));

        $this->verifier($ancienLien);
        $this->assertResponseStatusCodeSame(404);
        $this->verifier($nouveauLien);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(['email' => 'nouvelle@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($compte->getId()));
    }

    #[DataProvider('auteurs')]
    #[TestDox('Un retrait de l’email $_dataName retire aussi l’adresse en attente, dont le lien est refusé : 404')]
    public function testRetrait(bool $parUnAdministrateur): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);
        $lien = $this->lienPour('attente@dramatoons.test');

        $this->modifier($compte, $parUnAdministrateur, ['email' => null]);
        $this->assertSame(['email' => null, 'pending_email' => null, 'verified' => 0], $this->enBase($compte->getId()));

        $this->verifier($lien);
        $this->assertResponseStatusCodeSame(404);
    }

    #[DataProvider('auteurs')]
    #[TestDox('Une nouvelle adresse enregistrée $_dataName sur un compte validé : l’ancienne reste son email, validé, avec ses droits et ses liens de mot de passe oublié, et reçoit l’avis de changement ; la nouvelle reçoit le lien')]
    public function testChangementGardeLAncienneAdresse(bool $parUnAdministrateur): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['email' => 'actuelle@dramatoons.test']);
        $this->post(null, '/users/forgot-password', ['email' => 'actuelle@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'actuelle@dramatoons.test');

        $this->modifier($compte, $parUnAdministrateur, ['email' => 'nouvelle@dramatoons.test']);

        $this->assertCount(2, $this->mailsEnvoyes());
        $this->lienDeVerification('nouvelle@dramatoons.test');
        $avis = $this->mailA('actuelle@dramatoons.test');
        $this->assertEmailSubjectContains($avis, 'Demande de changement de votre adresse email');
        $this->assertEmailHtmlBodyContains($avis, 'Si ce n\'est pas vous, changez votre mot de passe : cela annule la demande.');
        $this->assertEmailHtmlBodyNotContains($avis, 'nouvelle@dramatoons.test');
        $this->assertSame(['email' => 'actuelle@dramatoons.test', 'pending_email' => 'nouvelle@dramatoons.test', 'verified' => 1], $this->enBase($compte->getId()));
        $this->post($compte, '/webtoons', ['title' => ['title' => 'Avant la validation'], 'status' => 'ongoing']);
        $this->assertResponseStatusCodeSame(201);
        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe']);
        $this->assertResponseStatusCodeSame(204);
    }

    #[TestDox('Un compte sans email qui ajoute une adresse ne reçoit aucun avis : seul le lien part, à la nouvelle adresse')]
    public function testAjoutSansAvis(): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['email' => null]);

        $this->modifier($compte, false, ['email' => 'nouvelle@dramatoons.test']);

        $this->lienDeVerification('nouvelle@dramatoons.test');
        $this->assertCount(1, $this->mailsEnvoyes());
    }

    #[DataProvider('auteurs')]
    #[TestDox('La même adresse retapée $_dataName avec d’autres majuscules n’est pas une nouvelle adresse : enregistrée telle quelle, toujours validée, sans lien ni avis, et l’adresse en attente reste')]
    public function testMemeAdresseAvecDAutresMajuscules(bool $parUnAdministrateur): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['email' => 'lecteur@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);

        $this->modifier($compte, $parUnAdministrateur, ['email' => 'Lecteur@Dramatoons.test']);

        $this->assertCount(0, $this->mailsEnvoyes());
        $this->assertSame(['email' => 'Lecteur@Dramatoons.test', 'pending_email' => 'attente@dramatoons.test', 'verified' => 1], $this->enBase($compte->getId()));
    }

    #[TestDox('Le mot de passe oublié demandé avec une adresse en attente répond comme d’habitude (204), sans aucun mail')]
    public function testMotDePasseOublieAvecUneAdresseEnAttente(): void
    {
        UserFactory::createOne(['email' => null, 'pendingEmail' => 'attente@dramatoons.test', 'verified' => false]);

        $inconnue = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => 'inconnue@dramatoons.test']));
        $enAttente = $this->reponseComparable($this->post(null, '/users/forgot-password', ['email' => 'attente@dramatoons.test']));

        $this->assertSame($inconnue, $enAttente);
        $this->assertCount(0, $this->mailsEnvoyes());
    }

    #[TestDox('Le compte annule son adresse en attente, sans mot de passe actuel : 204, son lien est refusé (404), son email ne change pas')]
    public function testAnnulation(): void
    {
        $compte = UserFactory::createOne(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);
        $lien = $this->lienPour('attente@dramatoons.test');

        $reponse = $this->client($compte)->request('POST', '/users/'.$compte->getId().'/annulation-adresse');

        $this->assertSame(204, $reponse->getStatusCode());
        $this->assertSame('', $reponse->getContent());
        $this->assertSame(['email' => 'actuelle@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($compte->getId()));
        $this->verifier($lien);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Seul le compte annule son adresse en attente : un autre lecteur, un modérateur ou un administrateur reçoit 403, un visiteur 401, et l’adresse reste')]
    public function testAnnulationRefusee(): void
    {
        $compte = UserFactory::createOne(['pendingEmail' => 'attente@dramatoons.test']);
        $url = '/users/'.$compte->getId().'/annulation-adresse';

        foreach ([[UserFactory::createOne(), 403], [UserFactory::new()->moderateur()->create(), 403], [UserFactory::new()->administrateur()->create(), 403], [null, 401]] as [$auteur, $code]) {
            $this->assertSame($code, $this->client($auteur)->request('POST', $url)->getStatusCode());
        }
        $this->assertSame('attente@dramatoons.test', $this->enBase($compte->getId())['pending_email']);
    }

    #[TestDox('Un nouveau mot de passe choisi depuis le profil annule l’adresse en attente, dont le lien est refusé : 404')]
    public function testNouveauMotDePasseDepuisLeProfil(): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);
        $lien = $this->lienPour('attente@dramatoons.test');

        $this->modifier($compte, false, ['plainPassword' => 'nouveau mot de passe']);

        $this->assertSame(['email' => 'actuelle@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($compte->getId()));
        $this->verifier($lien);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Un nouveau mot de passe choisi par le lien de mot de passe oublié annule l’adresse en attente, dont le lien est refusé : 404')]
    public function testNouveauMotDePasseParLeLien(): void
    {
        $compte = UserFactory::createOne(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);
        $lien = $this->lienPour('attente@dramatoons.test');
        $this->post(null, '/users/forgot-password', ['email' => 'actuelle@dramatoons.test']);
        $jeton = $this->jetonDuMail('/reset-password', 'actuelle@dramatoons.test');

        $this->post(null, '/users/reset-password', ['token' => $jeton, 'password' => 'nouveau mot de passe']);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame(['email' => 'actuelle@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($compte->getId()));
        $this->verifier($lien);
        $this->assertResponseStatusCodeSame(404);
    }

    #[TestDox('Une nouvelle adresse enregistrée avec un nouveau mot de passe reste en attente, et son lien en fait l’email du compte')]
    public function testNouvelleAdresseAvecNouveauMotDePasse(): void
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['email' => 'actuelle@dramatoons.test', 'pendingEmail' => 'attente@dramatoons.test']);

        $this->modifier($compte, false, ['email' => 'nouvelle@dramatoons.test', 'plainPassword' => 'nouveau mot de passe']);
        $lien = $this->lienDeVerification('nouvelle@dramatoons.test');

        $this->assertSame('nouvelle@dramatoons.test', $this->enBase($compte->getId())['pending_email']);
        $this->verifier($lien);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame('nouvelle@dramatoons.test', $this->enBase($compte->getId())['email']);
    }

    #[TestDox('Deux comptes inscrits avec la même adresse l’attendent tous les deux : le premier lien ouvert la valide, le second est refusé (409) et ce compte ne change pas')]
    public function testDeuxComptesQuiAttendentLaMemeAdresse(): void
    {
        $liens = [];
        foreach (['premier', 'second'] as $login) {
            $this->post(null, '/users', ['login' => $login, 'email' => 'meme@dramatoons.test', 'plainPassword' => 'mon secret de lecture']);
            $this->assertResponseStatusCodeSame(201);
            $liens[$login] = $this->lienDeVerification('meme@dramatoons.test');
        }
        $repository = static::getContainer()->get(UserRepository::class);
        $premier = (int) $repository->findOneBy(['login' => 'premier'])?->getId();
        $second = (int) $repository->findOneBy(['login' => 'second'])?->getId();

        $this->verifier($liens['premier']);
        $this->assertResponseStatusCodeSame(204);
        $reponse = $this->verifier($liens['second']);

        $this->assertResponseStatusCodeSame(409);
        $this->assertSame(self::ADRESSE_PRISE, $reponse->toArray(false)['detail']);
        $this->assertSame(['email' => 'meme@dramatoons.test', 'pending_email' => null, 'verified' => 1], $this->enBase($premier));
        $this->assertSame(['email' => null, 'pending_email' => 'meme@dramatoons.test', 'verified' => 0], $this->enBase($second));
    }

    #[TestDox('La reprise des comptes existants met en attente une adresse non validée, sans envoyer de mail ; un email validé ou une adresse déjà en attente restent ; le compte redemande ensuite son lien')]
    public function testRepriseDesComptesExistants(): void
    {
        $connexion = static::getContainer()->get(Connection::class);
        $comptes = [];
        foreach ([
            'non validé' => ['nonvalide@dramatoons.test', null, 0],
            'état vide' => ['vide@dramatoons.test', null, null],
            'non validé, adresse en attente' => ['ancienne@dramatoons.test', 'attente@dramatoons.test', 0],
            'validé' => ['valide@dramatoons.test', 'autre@dramatoons.test', 1],
            'sans email' => [null, null, 0],
        ] as $cas => [$email, $enAttente, $verified]) {
            $comptes[$cas] = $compte = UserFactory::createOne();
            $connexion->executeStatement('UPDATE user SET email = ?, pending_email = ?, verified = ? WHERE id = ?', [$email, $enAttente, $verified, $compte->getId()]);
        }

        require_once \dirname(__DIR__, 3).'/migrations/Version20261222120000.php';
        $migration = new Version20261222120000($connexion, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $requete) {
            $connexion->executeStatement($requete->getStatement());
        }

        $this->assertSame(['email' => null, 'pending_email' => 'nonvalide@dramatoons.test', 'verified' => 0], $this->enBase($comptes['non validé']->getId()));
        $this->assertSame(['email' => null, 'pending_email' => 'vide@dramatoons.test', 'verified' => 0], $this->enBase($comptes['état vide']->getId()));
        $this->assertSame(['email' => null, 'pending_email' => 'attente@dramatoons.test', 'verified' => 0], $this->enBase($comptes['non validé, adresse en attente']->getId()));
        $this->assertSame(['email' => 'valide@dramatoons.test', 'pending_email' => 'autre@dramatoons.test', 'verified' => 1], $this->enBase($comptes['validé']->getId()));
        $this->assertSame(['email' => null, 'pending_email' => null, 'verified' => 0], $this->enBase($comptes['sans email']->getId()));
        $this->assertCount(0, $this->mailsEnvoyes());

        $this->lienPour('nonvalide@dramatoons.test');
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
