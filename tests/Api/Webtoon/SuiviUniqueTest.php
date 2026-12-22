<?php

namespace App\Tests\Api\Webtoon;

use App\Entity\WebtoonUser;
use App\Tests\Api\ApiTestCase;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\WebtoonFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use DoctrineMigrations\Version20261222124300;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\AbstractLogger;

#[TestDox('Un seul suivi par lecteur et par webtoon, garanti par la base, et suppression des doublons existants')]
final class SuiviUniqueTest extends ApiTestCase
{
    #[TestDox('Deux créations simultanées du même suivi : la base refuse la seconde, qui reçoit 409 « Vous suivez déjà ce webtoon. », et un seul suivi existe')]
    public function testCreationsSimultanees(): void
    {
        $lecteur = UserFactory::createOne();
        $webtoon = WebtoonFactory::new()->publie()->create();
        $client = $this->client($lecteur);
        $connexion = static::getContainer()->get('doctrine')->getConnection();
        // L'autre création arrive juste après le contrôle de celle-ci, comme deux requêtes simultanées
        static::getContainer()->get('doctrine')->getManager()->getEventManager()->addEventListener(Events::prePersist, new class($connexion, $lecteur->getId(), $webtoon->getId()) {
            public function __construct(private readonly Connection $connexion, private readonly int $lecteur, private readonly int $webtoon) {}

            public function prePersist(PrePersistEventArgs $evenement): void
            {
                if ($evenement->getObject() instanceof WebtoonUser) {
                    $this->connexion->insert('webtoon_user', ['user_id' => $this->lecteur, 'webtoon_id' => $this->webtoon, 'state' => 'pause']);
                }
            }
        });

        $reponse = $client->request('POST', '/webtoon_users', [
            'json' => ['webtoon' => '/webtoons/'.$webtoon->getId(), 'state' => 'reading'],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);

        $this->assertSame(409, $reponse->getStatusCode());
        $this->assertSame('Vous suivez déjà ce webtoon.', $reponse->toArray(false)['detail']);
        $this->assertSame([['state' => 'pause']], $connexion->fetchAllAssociative('SELECT state FROM webtoon_user WHERE user_id = ? AND webtoon_id = ?', [$lecteur->getId(), $webtoon->getId()]));
    }

    #[TestDox('La migration garde, pour chaque webtoon suivi plusieurs fois par un lecteur, le suivi modifié le plus récemment (un suivi sans date passe après, le plus récent à égalité), recalcule les totaux des webtoons concernés seulement, laisse les autres suivis, et affiche le nombre de suivis supprimés')]
    public function testSuppressionDesDoublons(): void
    {
        $lecteur = UserFactory::createOne()->getId();
        $autreLecteur = UserFactory::createOne()->getId();
        [$avecDoublons, $doublonsAEgalite, $sansDoublon] = array_map(fn () => WebtoonFactory::new()->publie()->create()->getId(), [1, 2, 3]);
        $connexion = static::getContainer()->get('doctrine')->getConnection();
        $connexion->executeStatement('UPDATE webtoon SET average_rating = 9.9, readers_count = 7');
        // Une table temporaire du même nom masque la vraie pour cette connexion, sans son index unique : elle reçoit des
        // doublons, et sa création, contrairement à la suppression de l'index, ne valide pas la transaction du test
        $connexion->executeStatement('CREATE TEMPORARY TABLE webtoon_user AS SELECT * FROM webtoon_user WHERE 0');
        foreach ([
            [1, $lecteur, $avecDoublons, 2.0, 'reading', '2026-01-01 10:00:00'],
            [2, $lecteur, $avecDoublons, 4.0, 'reading', '2026-03-01 10:00:00'],
            [3, $lecteur, $avecDoublons, 5.0, 'pause', null],
            [4, $autreLecteur, $avecDoublons, 1.0, 'break', '2026-01-01 10:00:00'],
            [5, $lecteur, $doublonsAEgalite, 3.0, 'reading', '2026-02-01 10:00:00'],
            [6, $lecteur, $doublonsAEgalite, 1.5, 'completed', '2026-02-01 10:00:00'],
            [7, $lecteur, $sansDoublon, 2.0, 'reading', null],
        ] as [$id, $user, $webtoon, $note, $etat, $date]) {
            $connexion->insert('webtoon_user', ['id' => $id, 'user_id' => $user, 'webtoon_id' => $webtoon, 'rate' => $note, 'state' => $etat, 'updated' => $date]);
        }

        try {
            require_once \dirname(__DIR__, 3).'/migrations/Version20261222124300.php';
            $journal = new class extends AbstractLogger {
                /** @var list<string> */
                public array $messages = [];

                public function log($level, \Stringable|string $message, array $context = []): void
                {
                    $this->messages[] = (string) $message;
                }
            };
            $migration = new Version20261222124300($connexion, $journal);
            $migration->up(new Schema());
            foreach ($migration->getSql() as $requete) {
                $connexion->executeStatement($requete->getStatement(), $requete->getParameters(), $requete->getTypes());
            }

            $this->assertContains('Suivis en double supprimés : 3', $journal->messages);
            $this->assertSame([2, 4, 6, 7], array_map('intval', $connexion->fetchFirstColumn('SELECT id FROM webtoon_user ORDER BY id')));
        } finally {
            $connexion->executeStatement('DROP TEMPORARY TABLE webtoon_user');
        }

        $totaux = fn (int $webtoon) => $connexion->fetchAssociative('SELECT average_rating, readers_count FROM webtoon WHERE id = ?', [$webtoon]);
        $this->assertEquals(['average_rating' => 2.5, 'readers_count' => 1], $totaux($avecDoublons));
        $this->assertEquals(['average_rating' => 1.5, 'readers_count' => 1], $totaux($doublonsAEgalite));
        $this->assertEquals(['average_rating' => 9.9, 'readers_count' => 7], $totaux($sansDoublon));
    }
}
