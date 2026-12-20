<?php

namespace App\Tests\Api\Utilisateur;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Repository\WebtoonRepository;
use App\Repository\WebtoonUserRepository;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\Factory\WebtoonUserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

#[TestDox('Suppression d’un compte (le sien avec son mot de passe actuel, celui d’un autre par DELETE /users/{id}) et compte « Utilisateur supprimé »')]
final class SuppressionCompteTest extends ApiTestCase
{
    private User $utilisateurSupprime;

    protected function setUp(): void
    {
        parent::setUp();
        $this->utilisateurSupprime = UserFactory::new()->compteUtilisateurSupprime()->create();
    }

    private function supprimer(?User $par, User $compte): void
    {
        // Son propre compte se supprime avec son mot de passe actuel
        if (null !== $par && $par->getId() === $compte->getId()) {
            $this->post($par, '/users/'.$compte->getId().'/suppression', ['currentPassword' => 'secret']);

            return;
        }

        $this->client($par)->request('DELETE', '/users/'.$compte->getId());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function quiSupprime(): iterable
    {
        yield 'l’utilisateur lui-même' => ['lui'];
        yield 'un administrateur' => ['admin'];
    }

    #[DataProvider('quiSupprime')]
    #[TestDox('Compte supprimé par $_dataName : ses suivis sont supprimés, ses webtoons dépubliés que personne d’autre ne suit aussi, les autres sont attribués à « Utilisateur supprimé »')]
    public function testSuppression(string $qui): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $autre = UserFactory::createOne();

        $suiviDUnWebtoonPublic = WebtoonUserFactory::createOne(['reader' => $utilisateur, 'webtoon' => WebtoonFactory::new()->publie()]);
        $nonSuivi = WebtoonFactory::createOne(['creator' => $utilisateur]);
        $suiviParLuiSeul = WebtoonFactory::createOne(['creator' => $utilisateur]);
        WebtoonUserFactory::createOne(['reader' => $utilisateur, 'webtoon' => $suiviParLuiSeul]);
        $publie = WebtoonFactory::new()->publie()->create(['creator' => $utilisateur]);
        $suiviParUnAutre = WebtoonFactory::createOne(['creator' => $utilisateur]);
        WebtoonUserFactory::createOne(['reader' => $autre, 'webtoon' => $suiviParUnAutre]);
        $ids = [
            'suivi' => $suiviDUnWebtoonPublic->getId(),
            'nonSuivi' => $nonSuivi->getId(),
            'suiviParLuiSeul' => $suiviParLuiSeul->getId(),
            'publie' => $publie->getId(),
            'suiviParUnAutre' => $suiviParUnAutre->getId(),
        ];

        $this->supprimer('lui' === $qui ? $utilisateur : UserFactory::new()->administrateur()->create(), $utilisateur);

        $this->assertResponseStatusCodeSame(204);
        $conteneur = static::getContainer();
        $this->assertNull($conteneur->get(UserRepository::class)->find($utilisateur->getId()));
        $this->assertNull($conteneur->get(WebtoonUserRepository::class)->find($ids['suivi']));
        $webtoons = $conteneur->get(WebtoonRepository::class);
        $this->assertNull($webtoons->find($ids['nonSuivi']));
        $this->assertNull($webtoons->find($ids['suiviParLuiSeul']));
        $this->assertSame($this->utilisateurSupprime->getId(), $webtoons->find($ids['publie'])->getCreator()->getId());
        $this->assertSame($this->utilisateurSupprime->getId(), $webtoons->find($ids['suiviParUnAutre'])->getCreator()->getId());
    }

    #[TestDox('Les webtoons attribués à « Utilisateur supprimé » restent visibles de leurs lecteurs')]
    public function testWebtoonAttribueResteVisible(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $suivi = WebtoonUserFactory::createOne(['webtoon' => WebtoonFactory::new(['creator' => $utilisateur])]);

        $this->supprimer($utilisateur, $utilisateur);
        $this->assertResponseStatusCodeSame(204);

        $this->client($suivi->getReader())->request('GET', '/webtoons/'.$suivi->getWebtoon()->getId());
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains(['creator' => ['id' => $this->utilisateurSupprime->getId()]]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rolesSansDroitSurLesComptes(): iterable
    {
        yield 'utilisateur' => ['ROLE_USER'];
        yield 'modérateur' => ['ROLE_MODO'];
    }

    #[DataProvider('rolesSansDroitSurLesComptes')]
    #[TestDox('Un $_dataName ne peut pas supprimer le compte d’un autre : 403')]
    public function testSuppressionDuCompteDUnAutre(string $role): void
    {
        $autre = UserFactory::createOne();

        $this->supprimer(UserFactory::createOne(['roles' => [$role]]), $autre);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull(static::getContainer()->get(UserRepository::class)->find($autre->getId()));
    }

    #[TestDox('Un visiteur non connecté ne peut supprimer aucun compte : 401')]
    public function testVisiteurNonConnecte(): void
    {
        $this->supprimer(null, UserFactory::createOne());

        $this->assertResponseStatusCodeSame(401);
    }

    #[TestDox('Le compte « Utilisateur supprimé » ne peut pas être supprimé, même par un administrateur : 403')]
    public function testCompteUtilisateurSupprimeIndestructible(): void
    {
        $this->supprimer(UserFactory::new()->administrateur()->create(), $this->utilisateurSupprime);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull(static::getContainer()->get(UserRepository::class)->find($this->utilisateurSupprime->getId()));
    }

    #[TestDox('Compte supprimé : ses notes retirées changent aussitôt l’ordre du tri par note chez les autres utilisateurs')]
    public function testSuppressionChangeLeTriParNote(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        $noteCinq = WebtoonFactory::new()->publie()->create();
        $noteSix = WebtoonFactory::new()->publie()->create();
        WebtoonUserFactory::createOne(['webtoon' => $noteCinq, 'rate' => 5]);
        WebtoonUserFactory::createOne(['webtoon' => $noteSix, 'rate' => 6]);
        WebtoonUserFactory::createOne(['reader' => $utilisateur, 'webtoon' => $noteCinq, 'rate' => 10]);
        $autre = UserFactory::createOne();
        $parNote = fn (): array => $this->listing($autre, 'catalogue', ['sortBy' => 'rating', 'sortOrder' => 'desc']);
        $this->assertSame([$noteCinq->getId(), $noteSix->getId()], $parNote());

        $this->supprimer($utilisateur, $utilisateur);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame([$noteSix->getId(), $noteCinq->getId()], $parNote());
    }

    #[TestDox('Compte supprimé : le cache de ses listings est vidé, même si ses suivis n’ont pas de note')]
    public function testSuppressionVideLeCacheDuLecteur(): void
    {
        $utilisateur = UserFactory::new()->avecMotDePasse('secret')->create();
        WebtoonUserFactory::createOne(['reader' => $utilisateur, 'webtoon' => WebtoonFactory::new()->publie(), 'state' => 'reading', 'rate' => null]);
        $tag = 'user_'.$utilisateur->getId();
        // Clé unique : le cache Redis de test n'est vidé qu'au lancement de composer test
        $cle = uniqid('test_suppression_');
        static::getContainer()->get(TagAwareCacheInterface::class)->get($cle, static function (ItemInterface $item) use ($tag): string {
            $item->tag([$tag]);

            return 'en cache';
        });
        $this->assertSame('en cache', static::getContainer()->get(TagAwareCacheInterface::class)->get($cle, static fn (): string => 'vidé'));

        $this->supprimer($utilisateur, $utilisateur);
        $this->assertResponseStatusCodeSame(204);

        $this->assertSame('vidé', static::getContainer()->get(TagAwareCacheInterface::class)->get($cle, static fn (): string => 'vidé'));
    }
}
