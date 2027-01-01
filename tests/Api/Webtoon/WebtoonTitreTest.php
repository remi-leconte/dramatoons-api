<?php

namespace App\Tests\Api\Webtoon;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Webtoon;
use App\Entity\WebtoonTitle;
use App\State\WebtoonTitleDeleteProcessor;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\Factory\WebtoonTitleFactory;
use App\Tests\Factory\WebtoonUserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

#[TestDox('Titres d’un webtoon (/webtoon_titles) : mêmes droits que le webtoon')]
final class WebtoonTitreTest extends ApiTestCase
{
    #[TestDox('Le créateur ajoute un titre à son webtoon dépublié que personne ne suit')]
    public function testCreateurAjouteTitre(): void
    {
        $createur = UserFactory::createOne();
        $webtoon = WebtoonFactory::createOne(['creator' => $createur]);

        $this->post($createur, '/webtoon_titles', ['title' => 'Autre titre', 'webtoon' => '/webtoons/'.$webtoon->getId()]);

        $this->assertResponseStatusCodeSame(201);
    }

    #[TestDox('Le créateur ne peut pas ajouter de titre à son webtoon publié : 403')]
    public function testCreateurWebtoonPublie(): void
    {
        $createur = UserFactory::createOne();
        $webtoon = WebtoonFactory::new()->publie()->create(['creator' => $createur]);

        $this->post($createur, '/webtoon_titles', ['title' => 'Autre titre', 'webtoon' => '/webtoons/'.$webtoon->getId()]);

        $this->assertResponseStatusCodeSame(403);
    }

    #[TestDox('Le créateur ne peut pas ajouter de titre à son webtoon dépublié suivi par un autre utilisateur : 403')]
    public function testCreateurWebtoonSuiviParUnAutre(): void
    {
        $createur = UserFactory::createOne();
        $webtoon = WebtoonFactory::createOne(['creator' => $createur]);
        WebtoonUserFactory::createOne(['webtoon' => $webtoon]);

        $this->post($createur, '/webtoon_titles', ['title' => 'Autre titre', 'webtoon' => '/webtoons/'.$webtoon->getId()]);

        $this->assertResponseStatusCodeSame(403);
    }

    #[TestDox('Un utilisateur ne peut pas ajouter de titre au webtoon d’un autre : 403')]
    public function testAutreUtilisateurAjouteTitre(): void
    {
        $webtoon = WebtoonFactory::new()->publie()->create();

        $this->post(UserFactory::createOne(), '/webtoon_titles', ['title' => 'Autre titre', 'webtoon' => '/webtoons/'.$webtoon->getId()]);

        $this->assertResponseStatusCodeSame(403);
    }

    #[TestDox('Un modérateur ajoute un titre à un webtoon publié qu’il n’a pas créé')]
    public function testModerateurAjouteTitre(): void
    {
        $webtoon = WebtoonFactory::new()->publie()->create();

        $this->post(UserFactory::new()->moderateur()->create(), '/webtoon_titles', ['title' => 'Autre titre', 'webtoon' => '/webtoons/'.$webtoon->getId()]);

        $this->assertResponseStatusCodeSame(201);
    }

    #[TestDox('Un titre vide ou fait uniquement d’espaces est refusé : 422')]
    public function testTitreVide(): void
    {
        $createur = UserFactory::createOne();
        $webtoon = WebtoonFactory::createOne(['creator' => $createur]);

        foreach (['', '   ', "\u{00A0}", "\u{3000}"] as $titre) {
            $this->post($createur, '/webtoon_titles', ['title' => $titre, 'webtoon' => '/webtoons/'.$webtoon->getId()]);
            $this->assertResponseStatusCodeSame(422);
        }
    }

    #[TestDox('Le créateur modifie puis supprime un titre de son webtoon dépublié que personne ne suit')]
    public function testCreateurModifieEtSupprimeTitre(): void
    {
        $createur = UserFactory::createOne();
        $titre = WebtoonTitleFactory::createOne(['webtoon' => WebtoonFactory::new(['creator' => $createur])]);
        $idTitre = $titre->getId();
        $idWebtoon = $titre->getWebtoon()->getId();
        $idTitrePrincipal = $titre->getWebtoon()->getTitle()->getId();

        $this->patch($createur, '/webtoon_titles/'.$idTitre, ['title' => 'Titre corrigé']);
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['title' => 'Titre corrigé']);

        $this->client($createur)->request('DELETE', '/webtoon_titles/'.$idTitre);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(0, WebtoonTitleFactory::repository()->count(['id' => $idTitre]));
        $this->assertSame(1, WebtoonFactory::repository()->count(['id' => $idWebtoon, 'title' => $idTitrePrincipal]));
    }

    #[TestDox('Le créateur ne peut ni modifier ni supprimer un titre de son webtoon publié : 403')]
    public function testCreateurWebtoonPublieModifieTitre(): void
    {
        $createur = UserFactory::createOne();
        $titre = WebtoonTitleFactory::createOne(['webtoon' => WebtoonFactory::new()->publie()->with(['creator' => $createur])]);

        $this->patch($createur, '/webtoon_titles/'.$titre->getId(), ['title' => 'Titre corrigé']);
        $this->assertResponseStatusCodeSame(403);

        $this->client($createur)->request('DELETE', '/webtoon_titles/'.$titre->getId());
        $this->assertResponseStatusCodeSame(403);
    }

    #[TestDox('Un modérateur modifie puis supprime un titre d’un webtoon publié')]
    public function testModerateurModifieEtSupprimeTitre(): void
    {
        $moderateur = UserFactory::new()->moderateur()->create();
        $titre = WebtoonTitleFactory::createOne(['webtoon' => WebtoonFactory::new()->publie()]);

        $this->patch($moderateur, '/webtoon_titles/'.$titre->getId(), ['title' => 'Titre corrigé']);
        $this->assertResponseIsSuccessful();

        $this->client($moderateur)->request('DELETE', '/webtoon_titles/'.$titre->getId());
        $this->assertResponseStatusCodeSame(204);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function deplacements(): iterable
    {
        yield 'titre principal, par le créateur des deux webtoons' => [true, false];
        yield 'titre secondaire, par le créateur des deux webtoons' => [false, false];
        yield 'titre principal, par un modérateur' => [true, true];
        yield 'titre secondaire, par un modérateur' => [false, true];
    }

    #[DataProvider('deplacements')]
    #[TestDox('Le déplacement d’un titre vers un autre webtoon est ignoré : $_dataName')]
    public function testDeplacementIgnore(bool $principal, bool $parModerateur): void
    {
        $createur = UserFactory::createOne();
        $webtoon = WebtoonFactory::createOne(['creator' => $createur]);
        $autreWebtoon = WebtoonFactory::createOne(['creator' => $createur]);
        $titre = $principal ? $webtoon->getTitle() : WebtoonTitleFactory::createOne(['webtoon' => $webtoon]);
        $utilisateur = $parModerateur ? UserFactory::new()->moderateur()->create() : $createur;

        $this->patch($utilisateur, '/webtoon_titles/'.$titre->getId(), ['title' => 'Titre corrigé', 'webtoon' => '/webtoons/'.$autreWebtoon->getId()]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(1, WebtoonTitleFactory::repository()->count(['id' => $titre->getId(), 'title' => 'Titre corrigé', 'webtoon' => $webtoon->getId()]));
    }

    #[TestDox('Le titre d’un autre webtoon ne peut pas être choisi comme titre principal, à la création ni à la modification : 403')]
    public function testTitreDUnAutreWebtoonCommePrincipal(): void
    {
        $createur = UserFactory::createOne();
        $titre = WebtoonTitleFactory::createOne(['webtoon' => WebtoonFactory::new(['creator' => $createur])]);
        $idWebtoon = $titre->getWebtoon()->getId();
        $iriTitre = '/webtoon_titles/'.$titre->getId();
        $iriAutreWebtoon = '/webtoons/'.WebtoonFactory::createOne(['creator' => $createur])->getId();

        $this->patch($createur, $iriAutreWebtoon, ['title' => $iriTitre]);
        $this->assertResponseStatusCodeSame(403);

        $this->patch(UserFactory::new()->moderateur()->create(), $iriAutreWebtoon, ['title' => $iriTitre]);
        $this->assertResponseStatusCodeSame(403);

        $this->post($createur, '/webtoons', ['title' => $iriTitre, 'status' => 'ongoing']);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(1, WebtoonTitleFactory::repository()->count(['id' => $titre->getId(), 'webtoon' => $idWebtoon]));
    }

    #[TestDox('Un webtoon publié garde tous ses titres quand son créateur, après avoir tenté d’y déplacer un titre, supprime un autre de ses webtoons')]
    public function testWebtoonPublieGardeSesTitres(): void
    {
        $createur = UserFactory::createOne();
        $supprime = WebtoonFactory::createOne(['creator' => $createur]);
        $publie = WebtoonFactory::createOne(['creator' => $createur]);
        $idSupprime = $supprime->getId();
        $idPublie = $publie->getId();
        WebtoonTitleFactory::createOne(['webtoon' => $publie]);

        $this->patch($createur, '/webtoon_titles/'.$supprime->getTitle()->getId(), ['webtoon' => '/webtoons/'.$idPublie]);
        $this->patch(UserFactory::new()->moderateur()->create(), '/webtoons/'.$idPublie, ['publish' => true]);
        $this->assertResponseIsSuccessful();
        $titres = WebtoonTitleFactory::repository()->count(['webtoon' => $idPublie]);

        $this->client($createur)->request('DELETE', '/webtoons/'.$idSupprime);

        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(2, $titres);
        $this->assertSame(2, WebtoonTitleFactory::repository()->count(['webtoon' => $idPublie]));
    }

    #[TestDox('Le titre principal ne peut être supprimé ni par le créateur, ni par un modérateur, ni par un administrateur : 403')]
    public function testSuppressionTitrePrincipal(): void
    {
        $createur = UserFactory::createOne();
        $depublie = WebtoonFactory::createOne(['creator' => $createur]);
        $publie = WebtoonFactory::new()->publie()->create();

        foreach ([
            [$createur, $depublie],
            [UserFactory::new()->moderateur()->create(), $publie],
            [UserFactory::new()->administrateur()->create(), $publie],
        ] as [$utilisateur, $webtoon]) {
            $idTitre = $webtoon->getTitle()->getId();

            $this->client($utilisateur)->request('DELETE', '/webtoon_titles/'.$idTitre);

            $this->assertResponseStatusCodeSame(403);
            $this->assertSame(1, WebtoonFactory::repository()->count(['id' => $webtoon->getId(), 'title' => $idTitre]));
        }
    }

    #[TestDox('Le créateur remplace le titre principal par un titre secondaire du webtoon, puis supprime l’ancien')]
    public function testRemplacementPuisSuppressionAncienTitrePrincipal(): void
    {
        $createur = UserFactory::createOne();
        $titre = WebtoonTitleFactory::createOne(['webtoon' => WebtoonFactory::new(['creator' => $createur])]);
        $idTitre = $titre->getId();
        $idWebtoon = $titre->getWebtoon()->getId();
        $idAncien = $titre->getWebtoon()->getTitle()->getId();

        $this->patch($createur, '/webtoons/'.$idWebtoon, ['title' => '/webtoon_titles/'.$idTitre]);
        $this->assertResponseIsSuccessful();

        $this->client($createur)->request('DELETE', '/webtoon_titles/'.$idAncien);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame(0, WebtoonTitleFactory::repository()->count(['id' => $idAncien]));
        $this->assertSame(1, WebtoonFactory::repository()->count(['id' => $idWebtoon, 'title' => $idTitre]));
    }

    #[TestDox('Un titre devenu principal pendant sa suppression n’est pas supprimé : 403')]
    public function testTitreDevenuPrincipalPendantSaSuppression(): void
    {
        $createur = UserFactory::createOne();
        $titre = WebtoonTitleFactory::createOne(['webtoon' => WebtoonFactory::new(['creator' => $createur])]);
        $idTitre = $titre->getId();
        $idWebtoon = $titre->getWebtoon()->getId();
        $client = $this->client($createur);
        $connexion = static::getContainer()->get(Connection::class);
        // L'autre demande change le titre principal juste après la lecture du webtoon, comme deux requêtes simultanées
        static::getContainer()->get('doctrine')->getManager()->getEventManager()->addEventListener(Events::postLoad, new class($connexion, $idTitre, $idWebtoon) {
            public function __construct(private readonly Connection $connexion, private readonly int $titre, private readonly int $webtoon) {}

            public function postLoad(PostLoadEventArgs $evenement): void
            {
                if ($evenement->getObject() instanceof Webtoon) {
                    $this->connexion->update('webtoon', ['main_title_id' => $this->titre], ['id' => $this->webtoon]);
                }
            }
        });

        $client->request('DELETE', '/webtoon_titles/'.$idTitre);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame($idTitre, (int) $connexion->fetchOne('SELECT main_title_id FROM webtoon WHERE id = ?', [$idWebtoon]));
    }

    #[TestDox('Le webtoon est verrouillé pendant la suppression d’un de ses titres, et le cache du listing est vidé une fois la transaction terminée')]
    public function testVerrouEtCachePendantLaSuppression(): void
    {
        $webtoon = new Webtoon();
        $titre = (new WebtoonTitle())->setWebtoon($webtoon);
        $em = $this->createMock(EntityManagerInterface::class);
        $transactionTerminee = false;
        $em->expects($this->once())->method('wrapInTransaction')->willReturnCallback(static function (callable $suppression) use ($em, &$transactionTerminee): void {
            $suppression($em);
            $transactionTerminee = true;
        });
        $em->expects($this->once())->method('refresh')->with($webtoon, LockMode::PESSIMISTIC_WRITE);
        $suppression = $this->createMock(ProcessorInterface::class);
        $suppression->expects($this->once())->method('process')->with($titre);
        $cache = $this->createMock(TagAwareCacheInterface::class);
        $cache->expects($this->once())->method('invalidateTags')->with(['webtoons_list'])->willReturnCallback(function () use (&$transactionTerminee): bool {
            $this->assertTrue($transactionTerminee);

            return true;
        });

        (new WebtoonTitleDeleteProcessor($suppression, $em, $cache))->process($titre, new Delete());
    }

    #[TestDox('Un titre d’un webtoon invisible pour l’utilisateur ne lui est pas montré : 403')]
    public function testTitreWebtoonInvisible(): void
    {
        $titre = WebtoonTitleFactory::createOne();

        $this->client(UserFactory::createOne())->request('GET', '/webtoon_titles/'.$titre->getId());

        $this->assertResponseStatusCodeSame(403);
    }

    #[TestDox('La liste de tous les titres est réservée aux modérateurs : 403 pour un utilisateur')]
    public function testListeDesTitres(): void
    {
        $this->client(UserFactory::createOne())->request('GET', '/webtoon_titles');
        $this->assertResponseStatusCodeSame(403);

        $this->client(UserFactory::new()->moderateur()->create())->request('GET', '/webtoon_titles');
        $this->assertResponseIsSuccessful();
    }

    #[TestDox('Un visiteur non connecté n’a accès à aucun titre : 401')]
    public function testVisiteurNonConnecte(): void
    {
        $titre = WebtoonTitleFactory::createOne(['webtoon' => WebtoonFactory::new()->publie()]);

        $this->client()->request('GET', '/webtoon_titles/'.$titre->getId());
        $this->assertResponseStatusCodeSame(401);

        $this->post(null, '/webtoon_titles', ['title' => 'Autre titre', 'webtoon' => '/webtoons/'.$titre->getWebtoon()->getId()]);
        $this->assertResponseStatusCodeSame(401);

        $this->patch(null, '/webtoon_titles/'.$titre->getId(), ['title' => 'Titre corrigé']);
        $this->assertResponseStatusCodeSame(401);

        $this->client()->request('DELETE', '/webtoon_titles/'.$titre->getId());
        $this->assertResponseStatusCodeSame(401);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function utilisateursSansDroit(): iterable
    {
        yield 'créateur d’un webtoon suivi par un autre' => ['createur'];
        yield 'autre utilisateur' => ['autre'];
        yield 'lecteur qui suit le webtoon' => ['lecteur'];
    }

    #[DataProvider('utilisateursSansDroit')]
    #[TestDox('Ni modification ni suppression d’un titre par le $_dataName : 403')]
    public function testModificationSansDroit(string $qui): void
    {
        $createur = UserFactory::createOne();
        $titre = WebtoonTitleFactory::createOne(['webtoon' => WebtoonFactory::new(['creator' => $createur])]);
        $suivi = WebtoonUserFactory::createOne(['webtoon' => $titre->getWebtoon()]);
        $utilisateur = match ($qui) {
            'createur' => $createur,
            'lecteur' => $suivi->getReader(),
            default => UserFactory::createOne(),
        };

        $this->patch($utilisateur, '/webtoon_titles/'.$titre->getId(), ['title' => 'Titre corrigé']);
        $this->assertResponseStatusCodeSame(403);

        $this->client($utilisateur)->request('DELETE', '/webtoon_titles/'.$titre->getId());
        $this->assertResponseStatusCodeSame(403);
    }

    #[TestDox('Un administrateur modifie puis supprime un titre d’un webtoon dépublié suivi')]
    public function testAdministrateurModifieEtSupprimeTitre(): void
    {
        $administrateur = UserFactory::new()->administrateur()->create();
        $titre = WebtoonTitleFactory::createOne();
        WebtoonUserFactory::createOne(['webtoon' => $titre->getWebtoon()]);

        $this->patch($administrateur, '/webtoon_titles/'.$titre->getId(), ['title' => 'Titre corrigé']);
        $this->assertResponseIsSuccessful();

        $this->client($administrateur)->request('DELETE', '/webtoon_titles/'.$titre->getId());
        $this->assertResponseStatusCodeSame(204);
    }
}
