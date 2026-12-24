<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Entity\Webtoon;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\Factory\WebtoonTitleFactory;
use App\Tests\Factory\WebtoonUserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[TestDox('Email non validé : gérer ses webtoons et l’administration le demandent, pas la lecture ni les suivis')]
final class EmailNonValideTest extends ApiTestCase
{
    /**
     * Comptes sans email validé : l'email d'un compte n'est qu'une adresse validée (fiche 0015). Le dernier cas a la
     * mention « validée » qu'écrivait la version précédente : les droits ne la lisent pas.
     */
    public static function etatsNonValides(): iterable
    {
        yield 'adresse en attente' => ['en attente'];
        yield 'aucune adresse' => ['aucune'];
        yield 'aucune adresse, ancienne mention « validée »' => ['ancienne mention'];
    }

    private function compte(string $etat, string $role = 'ROLE_USER'): User
    {
        $compte = UserFactory::new()->avecMotDePasse('secret')->create(['roles' => [$role]]);
        if ('validé' !== $etat) {
            static::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE user SET pending_email = ?, email = NULL, verified = ? WHERE id = ?',
                ['en attente' === $etat ? $compte->getEmail() : null, (int) ('ancienne mention' === $etat), $compte->getId()]
            );
        }

        return $compte;
    }

    /** Webtoon que son créateur pourrait modifier avec un email validé : dépublié, suivi par personne d'autre. */
    private function webtoonModifiable(User $createur): Webtoon
    {
        return WebtoonFactory::createOne(['creator' => $createur]);
    }

    private function requete(?User $utilisateur, string $methode, string $url): ResponseInterface
    {
        return $this->client($utilisateur)->request($methode, $url);
    }

    private function envoyerCouverture(User $utilisateur, Webtoon $webtoon): ResponseInterface
    {
        $chemin = tempnam(sys_get_temp_dir(), 'couverture');
        file_put_contents($chemin, "\xFF\xD8\xFF\xE0".str_repeat("\x00", 996));

        try {
            return $this->client($utilisateur)->request('POST', '/webtoons/'.$webtoon->getId().'/cover', [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => ['files' => ['file' => new UploadedFile($chemin, 'couverture.jpg', null, null, true)]],
            ]);
        } finally {
            if (is_file($chemin)) {
                unlink($chemin);
            }
        }
    }

    #[DataProvider('etatsNonValides')]
    #[TestDox('Sans email validé ($etat), un lecteur ne peut pas créer de webtoon : 403, rien n’est créé')]
    public function testCreationRefusee(string $etat): void
    {
        $lecteur = $this->compte($etat);

        $this->post($lecteur, '/webtoons', ['title' => ['title' => 'Refusé'], 'status' => 'ongoing']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, WebtoonFactory::repository()->count([]));
    }

    #[DataProvider('etatsNonValides')]
    #[TestDox('Sans email validé ($etat), le créateur ne peut ni modifier, ni supprimer son webtoon, ni sa couverture, ni ses titres : 403, rien ne change')]
    public function testModificationEtSuppressionRefusees(string $etat): void
    {
        $createur = $this->compte($etat);
        $webtoon = $this->webtoonModifiable($createur);
        $titre = $webtoon->getTitle();
        $secondaire = WebtoonTitleFactory::createOne(['webtoon' => $webtoon, 'title' => 'Secondaire']);

        $this->patch($createur, '/webtoons/'.$webtoon->getId(), ['status' => 'completed']);
        $this->assertResponseStatusCodeSame(403);
        $this->requete($createur, 'DELETE', '/webtoons/'.$webtoon->getId());
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(403, $this->envoyerCouverture($createur, $webtoon)->getStatusCode());
        $this->post($createur, '/webtoon_titles', ['title' => 'Nouveau', 'webtoon' => '/webtoons/'.$webtoon->getId()]);
        $this->assertResponseStatusCodeSame(403);
        $this->patch($createur, '/webtoon_titles/'.$titre->getId(), ['title' => 'Changé']);
        $this->assertResponseStatusCodeSame(403);
        $this->requete($createur, 'DELETE', '/webtoon_titles/'.$secondaire->getId());
        $this->assertResponseStatusCodeSame(403);

        static::ensureKernelShutdown();
        $relu = WebtoonFactory::repository()->find($webtoon->getId());
        $this->assertNotNull($relu);
        $this->assertSame('ongoing', $relu->getStatus());
        $this->assertNull($relu->getImage());
        $this->assertSame(['Secondaire', $titre->getTitle()], $this->titres($relu));
    }

    /** @return list<string> */
    private function titres(Webtoon $webtoon): array
    {
        $titres = array_map(static fn ($titre): string => (string) $titre->getTitle(), WebtoonTitleFactory::repository()->findBy(['webtoon' => $webtoon->getId()]));
        sort($titres);

        return $titres;
    }

    #[TestDox('Avec un email validé, le même créateur modifie puis supprime son webtoon, comme avant')]
    public function testModificationAccepteeAvecEmailValide(): void
    {
        $createur = $this->compte('validé');
        $webtoon = $this->webtoonModifiable($createur);

        $this->patch($createur, '/webtoons/'.$webtoon->getId(), ['status' => 'completed']);
        $this->assertResponseStatusCodeSame(200);
        $this->requete($createur, 'DELETE', '/webtoons/'.$webtoon->getId());
        $this->assertResponseStatusCodeSame(204);
    }

    #[DataProvider('etatsNonValides')]
    #[TestDox('Sans email validé ($etat), un lecteur suit un webtoon, change son suivi et le supprime, et lit ses listes, extension comprise')]
    public function testLectureEtSuivisAcceptes(string $etat): void
    {
        $lecteur = $this->compte($etat);
        $webtoon = WebtoonFactory::new()->publie()->create();

        $suivi = $this->post($lecteur, '/webtoon_users', ['webtoon' => '/webtoons/'.$webtoon->getId(), 'state' => 'reading']);
        $this->assertResponseStatusCodeSame(201);
        $id = $suivi->toArray()['id'];
        $this->patch($lecteur, '/webtoon_users/'.$id, ['bookmark' => 12, 'rate' => 4, 'state' => 'pause']);
        $this->assertResponseStatusCodeSame(200);
        $this->requete($lecteur, 'GET', '/webtoons/'.$webtoon->getId());
        $this->assertResponseStatusCodeSame(200);
        $this->assertSame([$webtoon->getId()], $this->listing($lecteur, 'bibliotheque'));
        $this->assertSame([$webtoon->getId()], $this->listing($lecteur, 'ext'));
        $this->assertSame([$webtoon->getId()], $this->listing($lecteur, 'catalogue'));
        $this->requete($lecteur, 'DELETE', '/webtoon_users/'.$id);
        $this->assertResponseStatusCodeSame(204);
    }

    #[DataProvider('etatsNonValides')]
    #[TestDox('Sans email validé ($etat), un administrateur modifie son propre compte et un lecteur supprime le sien depuis son profil')]
    public function testProfilEtSuppressionDeSonCompteAcceptes(string $etat): void
    {
        $administrateur = $this->compte($etat, 'ROLE_ADMIN');
        $this->patch($administrateur, '/users/'.$administrateur->getId(), ['login' => 'nouveau-login', 'currentPassword' => 'secret']);
        $this->assertResponseStatusCodeSame(200);

        $lecteur = $this->compte($etat);
        $this->post($lecteur, '/users/'.$lecteur->getId().'/suppression', ['currentPassword' => 'secret']);
        $this->assertResponseStatusCodeSame(204);
    }

    #[DataProvider('etatsNonValides')]
    #[TestDox('Sans email validé ($etat), un modérateur n’a pas l’administration des webtoons et n’a que les droits d’un lecteur : 403')]
    public function testModerateurSansAdministration(string $etat): void
    {
        $moderateur = $this->compte($etat, 'ROLE_MODO');
        $autre = UserFactory::createOne();
        $webtoon = $this->webtoonModifiable($autre);
        $suivi = WebtoonUserFactory::createOne(['reader' => $autre, 'webtoon' => WebtoonFactory::new()->publie()]);

        $this->client($moderateur)->request('GET', '/webtoons', ['query' => ['mode' => 'admin']]);
        $this->assertResponseStatusCodeSame(403);
        $this->requete($moderateur, 'GET', '/webtoon_titles');
        $this->assertResponseStatusCodeSame(403);
        $this->requete($moderateur, 'GET', '/webtoon_users');
        $this->assertResponseStatusCodeSame(403);
        $this->requete($moderateur, 'GET', '/webtoon_users/'.$suivi->getId());
        $this->assertResponseStatusCodeSame(403);
        $this->requete($moderateur, 'GET', '/webtoons/'.$webtoon->getId());
        $this->assertResponseStatusCodeSame(403);
        $this->patch($moderateur, '/webtoons/'.$webtoon->getId(), ['publish' => true]);
        $this->assertResponseStatusCodeSame(403);
        $this->requete($moderateur, 'DELETE', '/webtoons/'.$webtoon->getId());
        $this->assertResponseStatusCodeSame(403);

        static::ensureKernelShutdown();
        $this->assertFalse(WebtoonFactory::repository()->find($webtoon->getId())?->isPublish());
    }

    #[DataProvider('etatsNonValides')]
    #[TestDox('Sans email validé ($etat), un modérateur qui crée un webtoon ne peut pas le publier : la création est refusée, 403')]
    public function testModerateurNePublieRien(string $etat): void
    {
        $this->post($this->compte($etat, 'ROLE_MODO'), '/webtoons', ['title' => ['title' => 'Publié ?'], 'status' => 'ongoing', 'publish' => true]);

        $this->assertResponseStatusCodeSame(403);
    }

    #[DataProvider('etatsNonValides')]
    #[TestDox('Sans email validé ($etat), un administrateur n’a pas l’administration des utilisateurs : 403, et ne voit pas les données privées des autres')]
    public function testAdministrateurSansAdministration(string $etat): void
    {
        $administrateur = $this->compte($etat, 'ROLE_ADMIN');
        $autre = UserFactory::createOne(['login' => 'autre-compte']);

        $this->requete($administrateur, 'GET', '/users');
        $this->assertResponseStatusCodeSame(403);
        $this->patch($administrateur, '/users/'.$autre->getId(), ['login' => 'renomme', 'roles' => ['ROLE_ADMIN']]);
        $this->assertResponseStatusCodeSame(403);
        $this->requete($administrateur, 'DELETE', '/users/'.$autre->getId());
        $this->assertResponseStatusCodeSame(403);
        $lu = $this->requete($administrateur, 'GET', '/users/'.$autre->getId())->toArray();
        $this->assertArrayNotHasKey('email', $lu);

        static::ensureKernelShutdown();
        $relu = UserFactory::repository()->find($autre->getId());
        $this->assertSame('autre-compte', $relu?->getLogin());
        $this->assertSame(['ROLE_USER'], $relu->getRoles());
    }

    #[DataProvider('etatsNonValides')]
    #[TestDox('Sans email validé ($etat), un modérateur ou un administrateur garde son rôle, et /me dit que l’email n’est pas validé')]
    public function testRoleConserveEtMe(string $etat): void
    {
        foreach (['ROLE_MODO', 'ROLE_ADMIN'] as $role) {
            $me = $this->requete($this->compte($etat, $role), 'GET', '/me')->toArray();

            $this->assertContains($role, $me['roles']);
            $this->assertFalse($me['verified']);
        }
    }

    #[TestDox('Avec un email validé, /me le dit')]
    public function testMeEmailValide(): void
    {
        $this->assertTrue($this->requete($this->compte('validé'), 'GET', '/me')->toArray()['verified']);
    }

    #[TestDox('Avec un email validé, un modérateur a l’administration des webtoons et un administrateur celle des utilisateurs')]
    public function testAdministrationAvecEmailValide(): void
    {
        $this->client($this->compte('validé', 'ROLE_MODO'))->request('GET', '/webtoons', ['query' => ['mode' => 'admin']]);
        $this->assertResponseStatusCodeSame(200);
        $this->requete($this->compte('validé', 'ROLE_ADMIN'), 'GET', '/users');
        $this->assertResponseStatusCodeSame(200);
    }

    #[TestDox('Un administrateur qui valide son email retrouve l’administration et la création dans la même session du site, sans se reconnecter')]
    public function testValidationSansReconnexion(): void
    {
        $administrateur = $this->compte('en attente', 'ROLE_ADMIN');
        $adresse = (string) $administrateur->getEmail();
        $navigateur = static::createClient([], ['headers' => ['Accept' => 'application/ld+json']]);
        $connexion = $navigateur->request('POST', '/session/login', ['json' => ['login' => $administrateur->getLogin(), 'password' => 'secret']]);
        $this->assertSame(200, $connexion->getStatusCode());
        $this->assertFalse($connexion->toArray()['user']['verified']);
        $creation = ['json' => ['title' => ['title' => 'Après validation'], 'status' => 'ongoing'], 'headers' => ['Content-Type' => 'application/ld+json']];
        $this->assertSame(403, $navigateur->request('GET', '/users')->getStatusCode());
        $this->assertSame(403, $navigateur->request('POST', '/webtoons', $creation)->getStatusCode());

        // Lien demandé depuis le profil et ouvert ailleurs, comme depuis la boîte mail
        $navigateur->request('POST', '/users/resend-verification', ['json' => []]);
        $this->assertResponseStatusCodeSame(204);
        $this->verifier($this->lienDeVerification($adresse));
        $this->assertResponseStatusCodeSame(204);

        // Le noyau du navigateur garde sinon en mémoire le compte d'avant la validation (SessionSiteTest::me())
        $navigateur->getKernelBrowser()->getKernel()->shutdown();
        $this->assertSame(200, $navigateur->request('GET', '/users')->getStatusCode());
        $this->assertSame(201, $navigateur->request('POST', '/webtoons', $creation)->getStatusCode());
        $me = $navigateur->request('GET', '/me');
        $this->assertSame(200, $me->getStatusCode());
        $this->assertTrue($me->toArray()['verified']);
    }
}
