<?php

namespace App\Tests\Api\Webtoon;

use App\Entity\User;
use App\State\WebtoonProvider;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\Factory\WebtoonUserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

#[TestDox('Paramètres de GET /webtoons : pagination, filtres, tris et valeurs invalides')]
final class WebtoonParametresTest extends ApiTestCase
{
    /**
     * @param array<string, mixed> $parametres
     *
     * @return array<string, mixed>
     */
    private function reponse(?User $utilisateur, array $parametres): array
    {
        $reponse = $this->client($utilisateur)->request('GET', '/webtoons', ['query' => $parametres]);
        $this->assertResponseIsSuccessful();

        return $reponse->toArray();
    }

    /**
     * @param list<int> $attendus
     * @param list<int> $obtenus
     */
    private function assertMemesWebtoons(array $attendus, array $obtenus, string $message = ''): void
    {
        sort($attendus);
        sort($obtenus);
        $this->assertSame($attendus, $obtenus, $message);
    }

    /**
     * Webtoons publiés créés un jour d'écart, du plus ancien au plus récent.
     *
     * @return list<int>
     */
    private function publies(int $nombre): array
    {
        $ids = [];
        for ($i = 0; $i < $nombre; ++$i) {
            $ids[] = WebtoonFactory::new()->publie()->create(['created' => new \DateTimeImmutable(sprintf('-%d days', $nombre - $i))])->getId();
        }

        return $ids;
    }

    #[TestDox('Pagination par défaut : 20 webtoons par page, le total et le lien vers la page suivante')]
    public function testPaginationParDefaut(): void
    {
        $ids = $this->publies(21);
        $lecteur = UserFactory::createOne();

        $page1 = $this->reponse($lecteur, ['mode' => 'catalogue']);
        $this->assertCount(20, $page1['member']);
        $this->assertSame(21, $page1['totalItems']);
        $this->assertArrayHasKey('next', $page1['view']);

        $page2 = $this->reponse($lecteur, ['mode' => 'catalogue', 'page' => '2']);
        $this->assertCount(1, $page2['member']);
        $this->assertArrayNotHasKey('next', $page2['view']);

        $obtenus = array_map(static fn (array $w): int => $w['id'], [...$page1['member'], ...$page2['member']]);
        $this->assertSame(array_reverse($ids), $obtenus, 'du plus récent au plus ancien, sans répétition');
    }

    #[TestDox('Pagination : itemsPerPage fixe la taille des pages')]
    public function testItemsPerPage(): void
    {
        $ids = array_reverse($this->publies(5));

        $reponse = $this->reponse(UserFactory::createOne(), ['mode' => 'catalogue', 'itemsPerPage' => '2', 'page' => '2']);

        $this->assertSame([$ids[2], $ids[3]], array_map(static fn (array $w): int => $w['id'], $reponse['member']));
        $this->assertSame(5, $reponse['totalItems']);
    }

    #[TestDox('Pagination : itemsPerPage est plafonné à 100')]
    public function testItemsPerPagePlafonne(): void
    {
        $this->publies(101);

        $reponse = $this->reponse(UserFactory::createOne(), ['mode' => 'catalogue', 'itemsPerPage' => '150']);

        $this->assertCount(100, $reponse['member']);
        $this->assertSame(101, $reponse['totalItems']);
        $this->assertArrayHasKey('next', $reponse['view']);
    }

    #[TestDox('Administration : avec 10, 20, 50 ou 100 par page, chaque page est complète et les pages réunies montrent chaque webtoon une fois')]
    public function testAdministrationTaillesDePage(): void
    {
        $ids = $this->publies(101);
        $moderateur = UserFactory::new()->moderateur()->create();

        foreach ([10, 20, 50, 100] as $taille) {
            $obtenus = [];
            $pages = (int) ceil(101 / $taille);
            for ($page = 1; $page <= $pages; ++$page) {
                $reponse = $this->reponse($moderateur, ['mode' => 'admin', 'sortBy' => 'id', 'sortOrder' => 'asc', 'itemsPerPage' => (string) $taille, 'page' => (string) $page]);
                $this->assertCount($page < $pages ? $taille : 1, $reponse['member'], $taille.' par page, page '.$page);
                $this->assertSame(101, $reponse['totalItems']);
                $obtenus = [...$obtenus, ...array_map(static fn (array $w): int => $w['id'], $reponse['member'])];
            }

            $this->assertSame($ids, $obtenus, $taille.' par page');
        }
    }

    #[TestDox('Pagination : une page inférieure à 1 ou non numérique, ou une taille de page négative, donne 400')]
    public function testPaginationInvalide(): void
    {
        $lecteur = UserFactory::createOne();

        foreach ([['page' => '0'], ['page' => '-1'], ['page' => 'abc'], ['itemsPerPage' => '-1']] as $parametres) {
            $this->client($lecteur)->request('GET', '/webtoons', ['query' => ['mode' => 'catalogue'] + $parametres]);
            $this->assertResponseStatusCodeSame(400, (string) json_encode($parametres));
        }
    }

    #[TestDox('pagination=false : tous les webtoons d’un coup, sans page suivante (l’extension lit toute la bibliothèque)')]
    public function testSansPagination(): void
    {
        $ids = $this->publies(21);

        $reponse = $this->reponse(UserFactory::createOne(), ['mode' => 'catalogue', 'pagination' => 'false']);

        $this->assertCount(21, $reponse['member']);
        $this->assertMemesWebtoons($ids, array_map(static fn (array $w): int => $w['id'], $reponse['member']));
        $this->assertArrayNotHasKey('next', $reponse['view'] ?? []);
    }

    #[TestDox('Bibliothèque et catalogue : status[] garde les états demandés, exclude_status[] retire les états demandés (un webtoon sans état reste)')]
    public function testFiltresDEtat(): void
    {
        $lecteur = UserFactory::createOne();
        $etats = [];
        foreach (['reading', 'pause', 'break', 'completed', null] as $etat) {
            $webtoon = WebtoonFactory::new()->publie()->create();
            WebtoonUserFactory::createOne(['reader' => $lecteur, 'webtoon' => $webtoon, 'state' => $etat, 'bookmark' => 1]);
            $etats[$etat ?? 'aucun'] = $webtoon->getId();
        }
        $nonSuivi = WebtoonFactory::new()->publie()->create()->getId();

        foreach (['bibliotheque', 'catalogue'] as $mode) {
            $this->assertMemesWebtoons([$etats['reading'], $etats['pause']], $this->listing($lecteur, $mode, ['status' => ['reading', 'pause']]), $mode.' status[]');
            $sansExclus = [$etats['reading'], $etats['completed'], $etats['aucun']];
            if ('catalogue' === $mode) {
                $sansExclus[] = $nonSuivi;
            }
            $this->assertMemesWebtoons($sansExclus, $this->listing($lecteur, $mode, ['exclude_status' => ['pause', 'break']]), $mode.' exclude_status[]');
        }
    }

    #[TestDox('statusWebtoon : seulement les webtoons en cours ou terminés')]
    public function testStatutDuWebtoon(): void
    {
        $enCours = WebtoonFactory::new()->publie()->create(['status' => 'ongoing'])->getId();
        $termine = WebtoonFactory::new()->publie()->create(['status' => 'completed'])->getId();
        $lecteur = UserFactory::createOne();

        $this->assertSame([$enCours], $this->listing($lecteur, 'catalogue', ['statusWebtoon' => 'ongoing']));
        $this->assertSame([$termine], $this->listing($lecteur, 'catalogue', ['statusWebtoon' => 'completed']));
    }

    #[TestDox('title : filtre aussi la bibliothèque et l’administration')]
    public function testFiltreTitre(): void
    {
        $lecteur = UserFactory::createOne();
        $cherche = WebtoonFactory::createOne(['creator' => $lecteur]);
        $cherche->getTitle()->setTitle('Titre recherché');
        WebtoonFactory::createOne(['creator' => $lecteur]);
        static::getContainer()->get('doctrine')->getManager()->flush();

        $this->assertSame([$cherche->getId()], $this->listing($lecteur, 'bibliotheque', ['title' => 'recherch']));
        $this->assertSame([$cherche->getId()], $this->listing(UserFactory::new()->moderateur()->create(), 'admin', ['title' => 'recherch']));
    }

    #[TestDox('Administration : id ne garde que ce webtoon')]
    public function testFiltreId(): void
    {
        $cherche = WebtoonFactory::createOne()->getId();
        WebtoonFactory::createOne();

        $this->assertSame([$cherche], $this->listing(UserFactory::new()->moderateur()->create(), 'admin', ['id' => (string) $cherche]));
    }

    #[TestDox('Catalogue : tri par date d’ajout (par défaut), titre, note moyenne et note de l’utilisateur ; décroissant par défaut')]
    public function testTrisDuCatalogue(): void
    {
        $lecteur = UserFactory::createOne();
        $webtoons = [];
        // [titre, note moyenne, note du lecteur], créés du plus ancien au plus récent
        foreach ([['Bravo', 3, 9], ['Alpha', 8, 2], ['Charlie', 5, 6]] as $i => [$titre, $moyenne, $note]) {
            $webtoon = WebtoonFactory::new()->publie()->create(['created' => new \DateTimeImmutable(sprintf('-%d days', 3 - $i))]);
            $webtoon->getTitle()->setTitle($titre);
            WebtoonUserFactory::createOne(['webtoon' => $webtoon, 'rate' => 2 * $moyenne - $note]);
            WebtoonUserFactory::createOne(['reader' => $lecteur, 'webtoon' => $webtoon, 'rate' => $note]);
            $webtoons[$titre] = $webtoon->getId();
        }
        static::getContainer()->get('doctrine')->getManager()->flush();
        [$bravo, $alpha, $charlie] = [$webtoons['Bravo'], $webtoons['Alpha'], $webtoons['Charlie']];

        $this->assertSame([$charlie, $alpha, $bravo], $this->listing($lecteur, 'catalogue'), 'défaut : ajout décroissant');
        $this->assertSame([$bravo, $alpha, $charlie], $this->listing($lecteur, 'catalogue', ['sortBy' => 'added', 'sortOrder' => 'asc']));
        $this->assertSame([$alpha, $bravo, $charlie], $this->listing($lecteur, 'catalogue', ['sortBy' => 'title', 'sortOrder' => 'asc']));
        $this->assertSame([$alpha, $charlie, $bravo], $this->listing($lecteur, 'catalogue', ['sortBy' => 'rating']), 'note moyenne, décroissant par défaut');
        $this->assertSame([$bravo, $charlie, $alpha], $this->listing($lecteur, 'catalogue', ['sortBy' => 'user_rating']), 'note du lecteur, décroissant par défaut');
    }

    #[TestDox('Hors administration, id ne montre jamais un webtoon que le mode ne montre pas')]
    public function testFiltreIdHorsAdministration(): void
    {
        $lecteur = UserFactory::createOne();
        $depublie = WebtoonFactory::createOne()->getId();
        $publie = WebtoonFactory::new()->publie()->create()->getId();

        foreach (['catalogue', 'search', 'bibliotheque', 'ext'] as $mode) {
            $this->assertSame([], $this->listing($lecteur, $mode, ['id' => (string) $depublie]), $mode);
        }
        $this->assertSame([$publie], $this->listing($lecteur, 'catalogue', ['id' => (string) $publie]));
    }

    #[TestDox('Hors administration, publish=false ne montre aucun webtoon dépublié, même à un modérateur')]
    public function testPublishHorsAdministration(): void
    {
        $publie = WebtoonFactory::new()->publie()->create()->getId();
        WebtoonFactory::createOne();

        foreach ([UserFactory::createOne(), UserFactory::new()->moderateur()->create()] as $utilisateur) {
            foreach (['catalogue', 'search'] as $mode) {
                $this->assertSame([$publie], $this->listing($utilisateur, $mode, ['publish' => 'false']), $mode);
            }
        }
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>, string}>
     */
    public static function valeursInvalides(): iterable
    {
        yield 'mode inconnu' => [['mode' => 'inconnu'], 'mode'];
        yield 'tri inconnu' => [['mode' => 'catalogue', 'sortBy' => 'inconnu'], 'sortBy'];
        yield 'sens de tri inconnu' => [['mode' => 'catalogue', 'sortOrder' => 'inconnu'], 'sortOrder'];
        yield 'sens de tri en casse mélangée' => [['mode' => 'catalogue', 'sortOrder' => 'Asc'], 'sortOrder'];
        yield 'état inconnu dans status[]' => [['mode' => 'bibliotheque', 'status' => ['reading', 'inconnu']], 'status'];
        yield 'état inconnu dans exclude_status[]' => [['mode' => 'bibliotheque', 'exclude_status' => ['inconnu']], 'exclude_status'];
        yield 'status sans crochets' => [['mode' => 'bibliotheque', 'status' => 'reading'], 'status'];
        yield 'statut de webtoon inconnu' => [['mode' => 'catalogue', 'statusWebtoon' => 'inconnu'], 'statusWebtoon'];
        yield 'titre en tableau' => [['mode' => 'catalogue', 'title' => ['a']], 'title'];
        yield 'id qui n’est pas un entier' => [['mode' => 'admin', 'id' => 'abc'], 'id'];
        yield 'publish qui n’est pas un booléen' => [['mode' => 'admin', 'publish' => 'abc'], 'publish'];
    }

    /**
     * @param array<string, string|list<string>> $parametres
     */
    #[DataProvider('valeursInvalides')]
    #[TestDox('$_dataName : 422 sur ce paramètre')]
    public function testValeurInvalide(array $parametres, string $parametre): void
    {
        WebtoonFactory::new()->publie()->create();

        $this->client(UserFactory::new()->moderateur()->create())->request('GET', '/webtoons', ['query' => $parametres]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertJsonContains(['violations' => [['propertyPath' => $parametre]]]);
    }

    #[TestDox('Administration : un id ou un titre vide est ignoré (le champ de recherche fait d’espaces)')]
    public function testFiltresVidesIgnores(): void
    {
        $ids = [WebtoonFactory::createOne()->getId(), WebtoonFactory::createOne()->getId()];

        $this->assertMemesWebtoons($ids, $this->listing(UserFactory::new()->moderateur()->create(), 'admin', ['id' => '', 'title' => '']));
    }

    #[TestDox('Documentation OpenAPI : chaque paramètre du listing est décrit, mode obligatoire avec ses valeurs permises')]
    public function testDocumentationOpenApi(): void
    {
        $reponse = $this->client()->request('GET', '/docs', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);
        $this->assertResponseIsSuccessful();

        $parametres = [];
        foreach ($reponse->toArray()['paths']['/webtoons']['get']['parameters'] as $parametre) {
            $parametres[$parametre['name']] = $parametre;
        }

        foreach (['mode', 'title', 'status[]', 'exclude_status[]', 'statusWebtoon', 'id', 'publish', 'sortBy', 'sortOrder', 'page', 'itemsPerPage', 'pagination'] as $nom) {
            $this->assertArrayHasKey($nom, $parametres, $nom);
        }
        foreach (['mode', 'title', 'status[]', 'exclude_status[]', 'statusWebtoon', 'id', 'publish', 'sortBy', 'sortOrder'] as $nom) {
            $this->assertNotEmpty($parametres[$nom]['description'] ?? null, $nom.' sans description');
        }
        // La forme sans crochets est refusée par la validation : elle ne doit pas être documentée
        $this->assertArrayNotHasKey('status', $parametres);
        $this->assertArrayNotHasKey('exclude_status', $parametres);
        $this->assertTrue($parametres['mode']['required']);
        $this->assertSame(WebtoonProvider::MODES, $parametres['mode']['schema']['enum']);
    }
}
