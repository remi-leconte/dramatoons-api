<?php

namespace App\Tests\Api;

use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Adresse lue par la surveillance extérieure du site (workspace#257).
 */
final class SanteTest extends ApiTestCase
{
    // Aucun service n'écoute sur ce port : la connexion est refusée aussitôt
    private const INJOIGNABLE = '127.0.0.1:1';

    /** @var array<string, array{mixed, mixed}> */
    private array $reglages = [];

    protected function tearDown(): void
    {
        foreach ($this->reglages as $nom => [$env, $server]) {
            $_ENV[$nom] = $env;
            $_SERVER[$nom] = $server;
        }
        parent::tearDown();
    }

    #[TestDox('Tout répond : succès pour un visiteur, sans contenu, ni cookie, ni mise en cache')]
    #[DataProvider('methodes')]
    public function testToutRepond(string $methode): void
    {
        $reponse = $this->client()->request($methode, '/sante');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame('', $reponse->getContent());
        $this->assertArrayNotHasKey('set-cookie', $reponse->getHeaders());
        $this->assertStringContainsString('no-cache', $reponse->getHeaders()['cache-control'][0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodes(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
    }

    // DAMA garderait la connexion ouverte par les tests précédents, et la base ne serait jamais injoignable
    #[SkipDatabaseRollback]
    #[TestDox('Base ou Redis injoignable : en panne, sans aucun détail')]
    #[DataProvider('pannes')]
    public function testPanne(string $reglage, string $valeur): void
    {
        $this->regler($reglage, $valeur);

        $reponse = $this->client()->request('GET', '/sante');

        $this->assertResponseStatusCodeSame(503);
        $this->assertSame('', $reponse->getContent(false));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pannes(): iterable
    {
        yield 'base' => ['DATABASE_URL', 'mysql://essai:essai@'.self::INJOIGNABLE.'/essai?serverVersion=12.3.2-MariaDB'];
        yield 'Redis' => ['REDIS_URL', 'redis://'.self::INJOIGNABLE];
    }

    #[TestDox('Le détail des contrôles n’a pas d’adresse, et les options du bundle sont refusées')]
    #[DataProvider('adressesRefusees')]
    public function testAucunDetail(string $adresse): void
    {
        $this->client()->request('GET', $adresse);

        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adressesRefusees(): iterable
    {
        yield 'résultats détaillés' => ['/run'];
        yield 'liste des contrôles' => ['/checks'];
        yield 'groupes' => ['/groups'];
        yield 'résultat d’un contrôle' => ['/http_status_check/redis_default'];
        yield 'groupe choisi' => ['/sante?group=inconnu'];
        yield 'rapport choisi' => ['/sante?reporters[]=inconnu'];
    }

    /**
     * Remplace un réglage pour le noyau de la prochaine requête.
     */
    private function regler(string $nom, string $valeur): void
    {
        $this->reglages[$nom] = [$_ENV[$nom] ?? null, $_SERVER[$nom] ?? null];
        static::ensureKernelShutdown();
        $_ENV[$nom] = $_SERVER[$nom] = $valeur;
    }
}
