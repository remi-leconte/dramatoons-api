<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101195129 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute aux webtoons la date de blocage de leur couverture (#318)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webtoon ADD cover_blocked_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webtoon DROP cover_blocked_at');
    }
}
