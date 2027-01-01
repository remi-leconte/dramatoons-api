<?php

namespace App\Tests\Api\Webtoon;

use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use App\Entity\Webtoon;
use App\State\BlocageCouvertureProcessor;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\Factory\WebtoonTitleFactory;
use App\Tests\Factory\WebtoonUserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Vich\UploaderBundle\Handler\UploadHandlerInterface;
use Vich\UploaderBundle\Storage\StorageInterface;

#[TestDox('Couverture retirée et bloquée à la demande d’un ayant droit')]
final class WebtoonBlocageCouvertureTest extends ApiTestCase
{
    /** @var list<string> */
    private array $fichiersTemporaires = [];

    protected function tearDown(): void
    {
        foreach ($this->fichiersTemporaires as $chemin) {
            if (is_file($chemin)) {
                unlink($chemin);
            }
        }
        $this->fichiersTemporaires = [];

        parent::tearDown();
    }

    private function jpeg(): string
    {
        $chemin = tempnam(sys_get_temp_dir(), 'couverture');
        file_put_contents($chemin, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00".str_repeat("\x00", 500));
        $this->fichiersTemporaires[] = $chemin;

        return $chemin;
    }

    private function envoyer(User $utilisateur, Webtoon $webtoon): ResponseInterface
    {
        return $this->client($utilisateur)->request('POST', '/webtoons/'.$webtoon->getId().'/cover', [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['files' => ['file' => new UploadedFile($this->jpeg(), 'couverture.jpg', null, null, true)]],
        ]);
    }

    private function bloquer(?User $utilisateur, Webtoon $webtoon): ResponseInterface
    {
        return $this->client($utilisateur)->request('POST', '/webtoons/'.$webtoon->getId().'/cover/blocage');
    }

    private function debloquer(?User $utilisateur, Webtoon $webtoon): ResponseInterface
    {
        return $this->client($utilisateur)->request('DELETE', '/webtoons/'.$webtoon->getId().'/cover/blocage');
    }

    private function supprimer(User $utilisateur, Webtoon $webtoon): void
    {
        $this->client($utilisateur)->request('DELETE', '/webtoons/'.$webtoon->getId());
    }

    private function enBase(Webtoon $webtoon): ?Webtoon
    {
        static::ensureKernelShutdown();

        return WebtoonFactory::repository()->find($webtoon->getId());
    }

    private function bloque(array $champs = []): Webtoon
    {
        return WebtoonFactory::createOne(['coverBlockedAt' => new \DateTimeImmutable('2026-12-01 10:00:00')] + $champs);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function moderation(): iterable
    {
        yield 'un modérateur' => ['moderateur'];
        yield 'un administrateur' => ['administrateur'];
    }

    #[DataProvider('moderation')]
    #[TestDox('$_dataName retire la couverture : l’image est effacée du disque, la date est donnée, le webtoon et ses suivis restent')]
    public function testRetrait(string $role): void
    {
        $utilisateur = UserFactory::new()->$role()->create();
        $webtoon = WebtoonFactory::new()->publie()->create();
        WebtoonUserFactory::createOne(['webtoon' => $webtoon]);
        $image = $this->envoyer($utilisateur, $webtoon)->toArray()['image'];
        $chemin = static::getContainer()->getParameter('kernel.project_dir').'/var/test/upload/cover/'.$image;
        $this->assertFileExists($chemin);

        $reponse = $this->bloquer($utilisateur, $webtoon);

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(['coverBlockedAt'], array_values(array_filter(array_keys($reponse->toArray()), static fn (string $cle): bool => !str_starts_with($cle, '@'))));
        $this->assertFileDoesNotExist($chemin);
        $enBase = $this->enBase($webtoon);
        $this->assertNull($enBase->getImage());
        $this->assertNotNull($enBase->getCoverBlockedAt());
        $this->assertTrue($enBase->isPublish());
        $this->assertSame(1, WebtoonUserFactory::repository()->count());
    }

    #[TestDox('Un webtoon sans couverture peut être bloqué')]
    public function testBlocageSansCouverture(): void
    {
        $webtoon = WebtoonFactory::createOne();

        $this->bloquer(UserFactory::new()->moderateur()->create(), $webtoon);

        $this->assertResponseStatusCodeSame(200);
        $this->assertNotNull($this->enBase($webtoon)->getCoverBlockedAt());
    }

    #[TestDox('Un second retrait efface l’image et garde la date du premier')]
    public function testSecondRetrait(): void
    {
        $webtoon = $this->bloque(['image' => 'revenue.jpg']);

        $this->bloquer(UserFactory::new()->moderateur()->create(), $webtoon);

        $this->assertResponseStatusCodeSame(200);
        $enBase = $this->enBase($webtoon);
        $this->assertNull($enBase->getImage());
        $this->assertSame('2026-12-01 10:00:00', $enBase->getCoverBlockedAt()->format('Y-m-d H:i:s'));
    }

    // Aucune requête ne peut provoquer cet échec : les tests ont tous les droits sur le disque
    #[TestDox('Si l’image reste sur le disque, le retrait échoue et rien n’est enregistré')]
    public function testImageImpossibleAEffacer(): void
    {
        $stockage = $this->createStub(StorageInterface::class);
        $stockage->method('resolvePath')->willReturn($this->jpeg());
        $enregistrement = $this->createMock(ProcessorInterface::class);
        $enregistrement->expects($this->never())->method('process');
        $webtoon = (new Webtoon())->setImage('a.jpg');

        try {
            (new BlocageCouvertureProcessor($enregistrement, $this->createStub(UploadHandlerInterface::class), $stockage))->process($webtoon, new Post());
            $this->fail('Le retrait aurait dû échouer.');
        } catch (\RuntimeException) {
            $this->assertNull($webtoon->getCoverBlockedAt());
        }
    }

    #[TestDox('Un visiteur ne peut ni bloquer ni débloquer une couverture, ni lire les webtoons de même titre : 401')]
    public function testVisiteur(): void
    {
        $webtoon = WebtoonFactory::createOne();

        $this->bloquer(null, $webtoon);
        $this->assertResponseStatusCodeSame(401);
        $this->debloquer(null, $webtoon);
        $this->assertResponseStatusCodeSame(401);
        $this->client()->request('GET', '/webtoons/'.$webtoon->getId().'/homonymes');
        $this->assertResponseStatusCodeSame(401);
    }

    #[TestDox('Le créateur d’un webtoon ne peut ni bloquer ni débloquer sa couverture, ni lire les webtoons de même titre : 403')]
    public function testCreateur(): void
    {
        $createur = UserFactory::createOne();
        $webtoon = WebtoonFactory::createOne(['creator' => $createur]);

        $this->bloquer($createur, $webtoon);
        $this->assertResponseStatusCodeSame(403);
        $this->debloquer($createur, $webtoon);
        $this->assertResponseStatusCodeSame(403);
        $this->client($createur)->request('GET', '/webtoons/'.$webtoon->getId().'/homonymes');
        $this->assertResponseStatusCodeSame(403);
        $this->assertNull($this->enBase($webtoon)->getCoverBlockedAt());
    }

    #[DataProvider('moderation')]
    #[TestDox('Sans email validé, $_dataName ne peut ni bloquer, ni débloquer, ni supprimer un webtoon bloqué, ni lire les webtoons de même titre : 403')]
    public function testSansEmailValide(string $role): void
    {
        $utilisateur = UserFactory::new()->$role()->emailAValider()->create();
        $libre = WebtoonFactory::createOne();
        $bloque = $this->bloque();

        $this->bloquer($utilisateur, $libre);
        $this->assertResponseStatusCodeSame(403);
        $this->debloquer($utilisateur, $bloque);
        $this->assertResponseStatusCodeSame(403);
        $this->supprimer($utilisateur, $bloque);
        $this->assertResponseStatusCodeSame(403);
        $this->client($utilisateur)->request('GET', '/webtoons/'.$libre->getId().'/homonymes');
        $this->assertResponseStatusCodeSame(403);
        $this->assertNull($this->enBase($libre)->getCoverBlockedAt());
        $this->assertNotNull($this->enBase($bloque)?->getCoverBlockedAt());
    }

    #[TestDox('Le webtoon lu seul ou dans la bibliothèque donne la date du blocage')]
    public function testDateLue(): void
    {
        $createur = UserFactory::createOne();
        $webtoon = $this->bloque(['creator' => $createur]);
        WebtoonUserFactory::createOne(['webtoon' => $webtoon, 'reader' => $createur]);

        $seul = $this->client($createur)->request('GET', '/webtoons/'.$webtoon->getId())->toArray();
        $liste = $this->client($createur)->request('GET', '/webtoons?mode=bibliotheque')->toArray()['member'];

        $this->assertCount(1, $liste);
        foreach ([$seul, $liste[0]] as $lu) {
            $this->assertSame('2026-12-01 10:00:00', (new \DateTimeImmutable($lu['coverBlockedAt']))->format('Y-m-d H:i:s'));
        }
    }

    #[TestDox('Un webtoon qui n’existe pas : 404')]
    public function testWebtoonInexistant(): void
    {
        $administrateur = UserFactory::new()->administrateur()->create();

        foreach ([['POST', 'cover/blocage'], ['DELETE', 'cover/blocage'], ['GET', 'homonymes']] as [$methode, $chemin]) {
            $this->client($administrateur)->request($methode, '/webtoons/999999/'.$chemin);
            $this->assertResponseStatusCodeSame(404);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function envoyeurs(): iterable
    {
        yield 'le créateur' => ['createur'];
        yield from self::moderation();
    }

    #[DataProvider('envoyeurs')]
    #[TestDox('Couverture bloquée : $_dataName ne peut plus en envoyer une, avec la raison : 422')]
    public function testEnvoiRefuse(string $role): void
    {
        $utilisateur = 'createur' === $role ? UserFactory::createOne() : UserFactory::new()->$role()->create();
        $webtoon = $this->bloque(['creator' => $utilisateur]);

        $violations = $this->envoyer($utilisateur, $webtoon)->toArray(false)['violations'];

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame([['file', 'La couverture de ce webtoon a été retirée à la demande d\'un ayant droit. Aucune couverture ne peut être ajoutée.']], array_map(static fn (array $v): array => [$v['propertyPath'], $v['message']], $violations));
        $this->assertNull($this->enBase($webtoon)->getImage());
    }

    #[TestDox('Un administrateur lève le blocage : le webtoon reste, sans couverture, et peut de nouveau en recevoir une')]
    public function testDeblocage(): void
    {
        $administrateur = UserFactory::new()->administrateur()->create();
        $webtoon = $this->bloque();

        $this->debloquer($administrateur, $webtoon);

        $this->assertResponseStatusCodeSame(204);
        $enBase = $this->enBase($webtoon);
        $this->assertNotNull($enBase);
        $this->assertNull($enBase->getCoverBlockedAt());
        $this->assertNull($enBase->getImage());
        $this->envoyer($administrateur, $webtoon);
        $this->assertResponseStatusCodeSame(200);
    }

    #[TestDox('Un modérateur ne peut pas lever le blocage : 403')]
    public function testDeblocageParUnModerateur(): void
    {
        $webtoon = $this->bloque();

        $this->debloquer(UserFactory::new()->moderateur()->create(), $webtoon);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->enBase($webtoon)->getCoverBlockedAt());
    }

    #[TestDox('Ni le créateur ni un modérateur ne peuvent supprimer un webtoon bloqué : 403')]
    public function testSuppressionRefusee(): void
    {
        $createur = UserFactory::createOne();
        $webtoon = $this->bloque(['creator' => $createur]);

        $this->supprimer($createur, $webtoon);
        $this->assertResponseStatusCodeSame(403);
        $this->supprimer(UserFactory::new()->moderateur()->create(), $webtoon);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->enBase($webtoon));
    }

    #[TestDox('Un administrateur supprime un webtoon bloqué')]
    public function testSuppressionParUnAdministrateur(): void
    {
        $webtoon = $this->bloque();

        $this->supprimer(UserFactory::new()->administrateur()->create(), $webtoon);

        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->enBase($webtoon));
    }

    #[TestDox('Supprimer un compte supprime ses webtoons dépubliés que personne d’autre ne suit, même bloqués')]
    public function testSuppressionDuCompteDuCreateur(): void
    {
        UserFactory::createOne(['login' => User::DELETED_USER_LOGIN]);
        $createur = UserFactory::createOne();
        $webtoon = $this->bloque(['creator' => $createur]);

        $this->client(UserFactory::new()->administrateur()->create())->request('DELETE', '/users/'.$createur->getId());

        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->enBase($webtoon));
    }

    #[TestDox('Le blocage ne se change pas en modifiant le webtoon, même par un administrateur')]
    public function testDateNonModifiable(): void
    {
        $webtoon = $this->bloque();

        $this->patch(UserFactory::new()->administrateur()->create(), '/webtoons/'.$webtoon->getId(), ['coverBlockedAt' => null, 'status' => 'completed']);

        $enBase = $this->enBase($webtoon);
        $this->assertSame('completed', $enBase->getStatus());
        $this->assertNotNull($enBase->getCoverBlockedAt());
    }

    /**
     * @return list<int>
     */
    private function homonymes(User $utilisateur, Webtoon $webtoon): array
    {
        $membres = $this->client($utilisateur)->request('GET', '/webtoons/'.$webtoon->getId().'/homonymes')->toArray()['member'];
        $this->assertResponseStatusCodeSame(200);

        return array_column($membres, 'id');
    }

    private function avecTitre(Webtoon $webtoon, string $titre): Webtoon
    {
        WebtoonTitleFactory::createOne(['webtoon' => $webtoon, 'title' => $titre]);

        return $webtoon;
    }

    private function creer(string $titre, bool $bloque): Webtoon
    {
        $id = $this->post(UserFactory::createOne(), '/webtoons', ['title' => ['title' => $titre], 'status' => 'ongoing'])->toArray()['id'];
        if ($bloque) {
            $this->bloquer(UserFactory::new()->moderateur()->create(), WebtoonFactory::repository()->find($id));
        }

        return WebtoonFactory::repository()->find($id);
    }

    #[TestDox('Deux webtoons de même titre principal, aux majuscules et aux accents près, dont un seul est bloqué : chacun signale l’autre, avec son titre')]
    public function testHomonymes(): void
    {
        $moderateur = UserFactory::new()->moderateur()->create();
        $bloque = $this->creer('L’Épée du roi', true);
        $libre = $this->creer('l’epee du Roi', false);
        $this->creer('Un autre titre', false);

        $this->assertSame([$libre->getId()], $this->homonymes($moderateur, $bloque));
        $this->assertSame([$bloque->getId()], $this->homonymes($moderateur, $libre));
        $membre = $this->client($moderateur)->request('GET', '/webtoons/'.$libre->getId().'/homonymes')->toArray()['member'][0];
        $this->assertSame('L’Épée du roi', $membre['title']['title']);
        $this->assertSame(['id', 'title'], array_values(array_filter(array_keys($membre), static fn (string $cle): bool => !str_starts_with($cle, '@'))));
    }

    #[TestDox('Un titre secondaire en commun suffit, et un webtoon n’est signalé qu’une fois')]
    public function testHomonymesParTitreSecondaire(): void
    {
        $moderateur = UserFactory::new()->moderateur()->create();
        $bloque = $this->avecTitre($this->avecTitre($this->bloque(), 'Solo Leveling'), 'Na Honjaman Level Up');
        $libre = $this->avecTitre($this->avecTitre(WebtoonFactory::createOne(), 'Solo Leveling'), 'Na Honjaman Level Up');

        $this->assertSame([$libre->getId()], $this->homonymes($moderateur, $bloque));
        $this->assertSame([$bloque->getId()], $this->homonymes($moderateur, $libre));
        $membre = $this->client($moderateur)->request('GET', '/webtoons/'.$libre->getId().'/homonymes')->toArray()['member'][0];
        $this->assertSame($bloque->getTitle()->getTitle(), $membre['title']['title']);
    }

    #[TestDox('Deux webtoons de même titre tous deux bloqués, ou tous deux non bloqués, ne se signalent pas')]
    public function testHomonymesDeMemeEtat(): void
    {
        $moderateur = UserFactory::new()->moderateur()->create();
        $bloque = $this->avecTitre($this->bloque(), 'Solo Leveling');
        $this->avecTitre($this->bloque(), 'Solo Leveling');
        $libre = $this->avecTitre(WebtoonFactory::createOne(), 'Tower of God');
        $this->avecTitre(WebtoonFactory::createOne(), 'Tower of God');

        $this->assertSame([], $this->homonymes($moderateur, $bloque));
        $this->assertSame([], $this->homonymes($moderateur, $libre));
    }
}
