<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222124400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Un seul suivi par lecteur et par webtoon, garanti par la base (#181)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE UNIQUE INDEX suivi_unique ON webtoon_user (user_id, webtoon_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX suivi_unique ON webtoon_user');
    }
}
