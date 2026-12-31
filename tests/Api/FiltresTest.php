<?php

namespace App\Tests\Api;

use App\Entity\User;
use App\Entity\WebtoonUser;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\Factory\WebtoonTitleFactory;
use App\Tests\Factory\WebtoonUserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

#[TestDox('Filtres et tris des listes /users, /webtoon_users et /webtoon_titles')]
final class FiltresTest extends ApiTestCase
{
    /**
     * Ids et nombre total de la liste, avec ces paramètres.
     *
     * @param array<string, mixed> $parametres
     *
     * @return array{list<int>, int}
     */
    private function liste(User $lecteur, string $url, array $parametres): array
    {
        $reponse = $this->client($lecteur)->request('GET', $url, ['query' => $parametres]);
        $this->assertResponseIsSuccessful();
        $corps = $reponse->toArray();

        return [array_column($corps['member'], 'id'), $corps['totalItems']];
    }

    /**
     * @return array{User, User, User}
     */
    private function troisUtilisateurs(): array
    {
        return [
            UserFactory::createOne(['login' => 'filtre-bob', 'email' => 'c-filtre@dramatoons.test', 'roles' => ['ROLE_USER'], 'lastLogin' => new \DateTimeImmutable('2026-03-01')]),
            UserFactory::createOne(['login' => 'filtre-alice', 'email' => 'a-filtre@dramatoons.test', 'roles' => ['ROLE_MODO'], 'lastLogin' => null]),
            UserFactory::createOne(['login' => 'filtre-chloe', 'email' => 'b-filtre@dramatoons.test', 'roles' => ['ROLE_ADMIN'], 'lastLogin' => new \DateTimeImmutable('2026-01-01')]),
        ];
    }

    #[TestDox('Utilisateurs : id exact, login et email partiels, avec le nombre total filtré')]
    public function testRechercheUtilisateurs(): void
    {
        [$bob, $alice, $chloe] = $this->troisUtilisateurs();
        UserFactory::createOne(['login' => 'autre', 'email' => 'autre@dramatoons.test']);
        $administrateur = UserFactory::new()->administrateur()->create();

        $this->assertSame([[$alice->getId()], 1], $this->liste($administrateur, '/users', ['id' => $alice->getId()]));

        [$ids, $total] = $this->liste($administrateur, '/users', ['login' => 'filtre-']);
        $this->assertEqualsCanonicalizing([$bob->getId(), $alice->getId(), $chloe->getId()], $ids);
        $this->assertSame(3, $total);

        $this->assertSame([[$alice->getId()], 1], $this->liste($administrateur, '/users', ['email' => 'a-filtre']));
        $this->assertSame([[$chloe->getId()], 1], $this->liste($administrateur, '/users', ['login' => 'filtre-', 'email' => 'b-']));
    }

    #[TestDox('Utilisateurs : le filtre de rôle ne garde que ce rôle')]
    public function testRechercheParRole(): void
    {
        [$bob, $alice, $chloe] = $this->troisUtilisateurs();
        $administrateur = UserFactory::new()->administrateur()->create();

        $this->assertSame([[$alice->getId()], 1], $this->liste($administrateur, '/users', ['login' => 'filtre-', 'roles' => 'ROLE_MODO']));
        $this->assertSame([[$chloe->getId()], 1], $this->liste($administrateur, '/users', ['login' => 'filtre-', 'roles' => 'ROLE_ADMIN']));
        $this->assertSame([[$bob->getId()], 1], $this->liste($administrateur, '/users', ['login' => 'filtre-', 'roles' => 'ROLE_USER']));
    }

    #[TestDox('Utilisateurs : un champ qui n’est pas un filtre (mot de passe, état du compte) est ignoré')]
    public function testChampsNonFiltrables(): void
    {
        $this->troisUtilisateurs();
        $administrateur = UserFactory::new()->administrateur()->create();

        foreach (['password' => 'inutilise', 'publish' => 'false', 'verified' => 'false', 'inconnu' => 'x'] as $champ => $valeur) {
            [, $total] = $this->liste($administrateur, '/users', ['login' => 'filtre-', $champ => $valeur]);
            $this->assertSame(3, $total, 'Filtre ignoré : '.$champ);
        }
    }

    #[TestDox('Utilisateurs : le tri n’accepte que les champs prévus, jamais le mot de passe ni l’état du compte')]
    public function testTriLimiteAuxChampsPrevus(): void
    {
        // Des valeurs toutes différentes, dans un ordre qui n'est pas celui des ids : un tri appliqué changerait l'ordre
        UserFactory::createOne(['login' => 'filtre-1', 'password' => 'b', 'publish' => true]);
        UserFactory::createOne(['login' => 'filtre-2', 'password' => 'c', 'publish' => false]);
        UserFactory::createOne(['login' => 'filtre-3', 'password' => 'a', 'publish' => true]);
        $administrateur = UserFactory::new()->administrateur()->create();

        foreach (['password', 'publish'] as $champ) {
            [$croissant] = $this->liste($administrateur, '/users', ['login' => 'filtre-', 'order' => [$champ => 'asc']]);
            [$decroissant] = $this->liste($administrateur, '/users', ['login' => 'filtre-', 'order' => [$champ => 'desc']]);
            $this->assertSame($croissant, $decroissant, 'Tri ignoré : '.$champ);
        }
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function tris(): iterable
    {
        yield 'login croissant' => ['login', 'asc', ['filtre-alice', 'filtre-bob', 'filtre-chloe']];
        yield 'login décroissant' => ['login', 'desc', ['filtre-chloe', 'filtre-bob', 'filtre-alice']];
        yield 'email croissant' => ['email', 'asc', ['filtre-alice', 'filtre-chloe', 'filtre-bob']];
        yield 'email décroissant' => ['email', 'desc', ['filtre-bob', 'filtre-chloe', 'filtre-alice']];
        yield 'rôle croissant' => ['roles', 'asc', ['filtre-chloe', 'filtre-alice', 'filtre-bob']];
        yield 'rôle décroissant' => ['roles', 'desc', ['filtre-bob', 'filtre-alice', 'filtre-chloe']];
        // Un compte jamais connecté (date vide) vient en premier dans l'ordre croissant, comme le classe MariaDB
        yield 'dernière connexion croissante' => ['lastLogin', 'asc', ['filtre-alice', 'filtre-chloe', 'filtre-bob']];
        yield 'dernière connexion décroissante' => ['lastLogin', 'desc', ['filtre-bob', 'filtre-chloe', 'filtre-alice']];
        yield 'id croissant' => ['id', 'asc', ['filtre-bob', 'filtre-alice', 'filtre-chloe']];
        yield 'id décroissant' => ['id', 'desc', ['filtre-chloe', 'filtre-alice', 'filtre-bob']];
    }

    /**
     * @param list<string> $logins
     */
    #[DataProvider('tris')]
    #[TestDox('Utilisateurs : tri par $propriete, $sens')]
    public function testTriUtilisateurs(string $propriete, string $sens, array $logins): void
    {
        $this->troisUtilisateurs();

        $reponse = $this->client(UserFactory::new()->administrateur()->create())->request('GET', '/users', [
            'query' => ['login' => 'filtre-', 'order' => [$propriete => $sens]],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSame($logins, array_column($reponse->toArray()['member'], 'login'));
    }

    #[TestDox('Suivis : par lecteur et par webtoon (IRI), et les deux ensemble')]
    public function testRechercheSuivis(): void
    {
        $webtoon = WebtoonFactory::new()->publie()->create();
        $lecteur = UserFactory::createOne();
        $suivi = WebtoonUserFactory::createOne(['webtoon' => $webtoon, 'reader' => $lecteur]);
        $memeWebtoon = WebtoonUserFactory::createOne(['webtoon' => $webtoon]);
        $memeLecteur = WebtoonUserFactory::createOne(['reader' => $lecteur]);
        WebtoonUserFactory::createOne();
        $moderateur = UserFactory::new()->moderateur()->create();

        [$ids, $total] = $this->liste($moderateur, '/webtoon_users', ['reader' => '/users/'.$lecteur->getId()]);
        $this->assertEqualsCanonicalizing([$suivi->getId(), $memeLecteur->getId()], $ids);
        $this->assertSame(2, $total);

        [$ids] = $this->liste($moderateur, '/webtoon_users', ['webtoon' => '/webtoons/'.$webtoon->getId()]);
        $this->assertEqualsCanonicalizing([$suivi->getId(), $memeWebtoon->getId()], $ids);

        $this->assertSame([[$suivi->getId()], 1], $this->liste($moderateur, '/webtoon_users', [
            'reader' => '/users/'.$lecteur->getId(),
            'webtoon' => '/webtoons/'.$webtoon->getId(),
        ]));
    }

    #[TestDox('Titres : id exact, titre partiel, webtoon (IRI)')]
    public function testRechercheTitres(): void
    {
        $webtoon = WebtoonFactory::createOne();
        $titre = WebtoonTitleFactory::createOne(['webtoon' => $webtoon, 'title' => 'Les filtres de la lune']);
        $autre = WebtoonTitleFactory::createOne(['webtoon' => $webtoon, 'title' => 'Autre nom']);
        $ailleurs = WebtoonTitleFactory::createOne(['title' => 'Un filtre ailleurs']);
        $moderateur = UserFactory::new()->moderateur()->create();

        $this->assertSame([[$titre->getId()], 1], $this->liste($moderateur, '/webtoon_titles', ['id' => $titre->getId()]));

        [$ids] = $this->liste($moderateur, '/webtoon_titles', ['title' => 'filtre']);
        $this->assertEqualsCanonicalizing([$titre->getId(), $ailleurs->getId()], $ids);

        [$ids] = $this->liste($moderateur, '/webtoon_titles', ['webtoon' => '/webtoons/'.$webtoon->getId()]);
        $this->assertContains($titre->getId(), $ids);
        $this->assertContains($autre->getId(), $ids);
        $this->assertNotContains($ailleurs->getId(), $ids);
    }

    #[TestDox('Les droits d’accès passent avant les filtres : 401 sans connexion, 403 sans le rôle, même avec un filtre valide ou invalide')]
    public function testDroitsAvantFiltres(): void
    {
        $suivi = WebtoonUserFactory::createOne();
        $iriLecteur = '/users/'.$suivi->getReader()->getId();
        $iriWebtoon = '/webtoons/'.$suivi->getWebtoon()->getId();
        $utilisateur = UserFactory::createOne();
        $moderateur = UserFactory::new()->moderateur()->create();

        $requetes = [
            ['/webtoon_users', ['reader' => 'abc'], $utilisateur],
            ['/webtoon_users', ['reader' => $iriLecteur], $utilisateur],
            ['/webtoon_users', ['webtoon' => $iriWebtoon], $utilisateur],
            ['/webtoon_titles', ['webtoon' => 'abc'], $utilisateur],
            ['/webtoon_titles', ['webtoon' => $iriWebtoon], $utilisateur],
            ['/users', ['id' => 'abc'], $moderateur],
            ['/users', ['login' => 'x', 'order' => ['login' => 'asc']], $moderateur],
        ];

        foreach ($requetes as [$url, $parametres, $sansLeRole]) {
            $this->client()->request('GET', $url, ['query' => $parametres]);
            $this->assertResponseStatusCodeSame(401, $url.' sans connexion : '.json_encode($parametres));

            $this->client($sansLeRole)->request('GET', $url, ['query' => $parametres]);
            $this->assertResponseStatusCodeSame(403, $url.' sans le rôle : '.json_encode($parametres));
        }
    }

    #[TestDox('Un id qui n’est pas un nombre ne trouve rien, sans erreur')]
    public function testIdNonNumerique(): void
    {
        UserFactory::createOne();
        WebtoonTitleFactory::createOne();

        foreach (['abc', '12abc'] as $valeur) {
            $this->assertSame([[], 0], $this->liste(UserFactory::new()->administrateur()->create(), '/users', ['id' => $valeur]), 'Utilisateurs : '.$valeur);
            $this->assertSame([[], 0], $this->liste(UserFactory::new()->moderateur()->create(), '/webtoon_titles', ['id' => $valeur]), 'Titres : '.$valeur);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function filtresVides(): iterable
    {
        foreach (['/users' => ['id', 'login', 'email', 'roles'], '/webtoon_titles' => ['id', 'title']] as $url => $filtres) {
            foreach ($filtres as $filtre) {
                yield $url.' ?'.$filtre.'=' => [$url, $filtre];
            }
        }
    }

    #[DataProvider('filtresVides')]
    #[TestDox('$url : un filtre $filtre vide est ignoré (l’administration l’envoie pour un champ fait d’espaces)')]
    public function testFiltreVideIgnore(string $url, string $filtre): void
    {
        WebtoonTitleFactory::createMany(2);
        WebtoonUserFactory::createMany(2);
        $administrateur = UserFactory::new()->administrateur()->create();

        [$tous, $total] = $this->liste($administrateur, $url, []);
        $this->assertSame([$tous, $total], $this->liste($administrateur, $url, [$filtre => '']));
        $this->assertGreaterThan(1, $total);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function relations(): iterable
    {
        foreach (['/webtoon_users' => ['reader' => '/users/', 'webtoon' => '/webtoons/'], '/webtoon_titles' => ['webtoon' => '/webtoons/']] as $url => $filtres) {
            foreach ($filtres as $filtre => $prefixe) {
                yield $url.' ?'.$filtre => [$url, $filtre, $prefixe];
            }
        }
    }

    #[DataProvider('relations')]
    #[TestDox('$url : le filtre $filtre n’accepte que l’IRI d’une ressource existante ; toute autre valeur (id seul, vide, texte) ne trouve rien, sans erreur')]
    public function testFiltreDeRelation(string $url, string $filtre, string $prefixe): void
    {
        WebtoonTitleFactory::createOne();
        $suivi = WebtoonUserFactory::createOne();
        $idExistant = (string) ('reader' === $filtre ? $suivi->getReader()->getId() : $suivi->getWebtoon()->getId());
        $moderateur = UserFactory::new()->moderateur()->create();

        foreach ([$idExistant, '', '999999999', 'abc', '/autre/12', $prefixe.'999999999', $prefixe.'abc'] as $valeur) {
            $this->assertSame([[], 0], $this->liste($moderateur, $url, [$filtre => $valeur]), 'Valeur : '.$valeur);
        }
    }

    #[TestDox('/webtoon_users : au-delà de 100 suivis d’un webtoon ou d’un lecteur, la page suivante donne le reste, sans répétition, avec le vrai total')]
    public function testSuivisPagines(): void
    {
        $webtoon = WebtoonFactory::createOne();
        $lecteur = UserFactory::createOne();
        $moderateur = UserFactory::new()->moderateur()->create();
        $attendus = [
            'webtoon=/webtoons/'.$webtoon->getId() => WebtoonUserFactory::createMany(101, ['webtoon' => $webtoon]),
            'reader=/users/'.$lecteur->getId() => WebtoonUserFactory::createMany(101, ['reader' => $lecteur]),
        ];

        foreach ($attendus as $filtre => $suivis) {
            $url = '/webtoon_users?'.$filtre;
            $page1 = $this->client($moderateur)->request('GET', $url)->toArray();
            $this->assertCount(100, $page1['member'], $filtre);
            $this->assertSame(101, $page1['totalItems'], $filtre);
            $this->assertArrayNotHasKey('previous', $page1['view'], $filtre);

            $page2 = $this->client($moderateur)->request('GET', $page1['view']['next'])->toArray();
            $this->assertCount(1, $page2['member'], $filtre);
            $this->assertSame(101, $page2['totalItems'], $filtre);
            $this->assertArrayHasKey('previous', $page2['view'], $filtre);
            $this->assertArrayNotHasKey('next', $page2['view'], $filtre);

            $ids = array_map(static fn (WebtoonUser $suivi): ?int => $suivi->getId(), $suivis);
            sort($ids);
            $this->assertSame($ids, array_column([...$page1['member'], ...$page2['member']], 'id'), $filtre);
        }
    }
}
