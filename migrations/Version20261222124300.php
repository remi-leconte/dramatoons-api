<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222124300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Suivis en double supprimés, en gardant le plus récemment modifié, avant leur index unique (#181)';
    }

    public function up(Schema $schema): void
    {
        $webtoons = $this->connection->fetchFirstColumn('SELECT DISTINCT webtoon_id FROM webtoon_user GROUP BY user_id, webtoon_id HAVING COUNT(*) > 1');
        $enTrop = (int) $this->connection->fetchOne('SELECT COALESCE(SUM(n - 1), 0) FROM (SELECT COUNT(*) AS n FROM webtoon_user GROUP BY user_id, webtoon_id HAVING n > 1) AS doublons');
        $this->write(sprintf('Suivis en double supprimés : %d', $enTrop));

        // Un suivi antérieur au champ updated passe après tout suivi daté ; à égalité, le plus récent l'emporte
        $this->addSql(<<<'SQL'
            DELETE suivi FROM webtoon_user suivi
            JOIN webtoon_user autre ON autre.user_id = suivi.user_id AND autre.webtoon_id = suivi.webtoon_id
                AND (COALESCE(autre.updated, '1000-01-01') > COALESCE(suivi.updated, '1000-01-01')
                    OR (COALESCE(autre.updated, '1000-01-01') = COALESCE(suivi.updated, '1000-01-01') AND autre.id > suivi.id))
            SQL);

        // Comme WebtoonUserRepository::updateWebtoonStats() ; le DECIMAL arrondit la moitié comme round() de PHP.
        // Limite acceptée : le cache du listing n'est pas vidé ; pour un webtoon qui avait des doublons, le tri par note et
        // le total de la bibliothèque peuvent rester périmés jusqu'à la prochaine écriture d'un suivi ou d'un webtoon, au
        // plus 10 jours
        foreach ($webtoons as $webtoon) {
            $this->addSql(<<<'SQL'
                UPDATE webtoon SET
                    average_rating = (SELECT ROUND(CAST(AVG(rate) AS DECIMAL(20, 10)), 1) FROM webtoon_user WHERE webtoon_id = :webtoon),
                    readers_count = (SELECT COUNT(*) FROM webtoon_user WHERE webtoon_id = :webtoon AND (state IS NULL OR state != 'break'))
                WHERE id = :webtoon
                SQL, ['webtoon' => $webtoon]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
