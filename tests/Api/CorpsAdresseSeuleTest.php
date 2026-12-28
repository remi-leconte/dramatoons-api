<?php

namespace App\Tests\Api;

use App\Entity\User;
use App\Entity\Webtoon;
use App\Entity\WebtoonTitle;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use App\Tests\Factory\WebtoonTitleFactory;
use App\Tests\Factory\WebtoonUserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

#[TestDox('Création dont le corps n’est que l’IRI d’une ressource existante')]
final class CorpsAdresseSeuleTest extends ApiTestCase
{
    /**
     * @param \Closure(User): int $creerRessource crée la ressource existante et donne son id
     */
    #[TestDox('$_dataName : refusée, 400, sans rien montrer de la ressource')]
    #[DataProvider('ressources')]
    public function testRefusee(string $url, \Closure $creerRessource, bool $connecte = true): void
    {
        $utilisateur = UserFactory::createOne();
        $id = $creerRessource($utilisateur);

        $reponse = $this->client($connecte ? $utilisateur : null)->request('POST', $url, [
            'body' => json_encode($url.'/'.$id),
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertStringNotContainsString('confidentiel', $reponse->getContent(false));
        $champsDeLaRessource = array_flip(['id', 'login', 'creator', 'webtoon', 'rate', 'state', 'bookmark']);
        $this->assertSame([], array_intersect_key($reponse->toArray(false), $champsDeLaRessource));
    }

    /**
     * @return iterable<string, array{0: string, 1: \Closure(User): int, 2?: bool}>
     */
    public static function ressources(): iterable
    {
        yield 'webtoon dépublié d’un autre' => ['/webtoons', static fn (): int => self::titreConfidentiel(WebtoonFactory::createOne())->getWebtoon()->getId()];
        yield 'titre d’un webtoon dépublié d’un autre' => ['/webtoon_titles', static fn (): int => self::titreConfidentiel(WebtoonFactory::createOne())->getId()];
        yield 'titre de son propre webtoon' => ['/webtoon_titles', static fn (User $utilisateur): int => self::titreConfidentiel(WebtoonFactory::createOne(['creator' => $utilisateur]))->getId()];
        yield 'suivi d’un autre lecteur sur un webtoon publié' => ['/webtoon_users', static fn (): int => WebtoonUserFactory::createOne([
            'webtoon' => WebtoonFactory::new()->publie(), 'rate' => 7.5, 'bookmark' => 42,
        ])->getId()];
        yield 'compte d’un autre' => ['/users', static fn (): int => UserFactory::createOne(['login' => 'confidentiel'])->getId()];
        yield 'compte existant, sans être connecté' => ['/users', static fn (): int => UserFactory::createOne(['login' => 'confidentiel'])->getId(), false];
    }

    private static function titreConfidentiel(Webtoon $webtoon): WebtoonTitle
    {
        return WebtoonTitleFactory::createOne(['webtoon' => $webtoon, 'title' => 'Titre confidentiel']);
    }
}
