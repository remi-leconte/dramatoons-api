<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224170826 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Supprime la colonne verified, déduite de l\'email depuis la version précédente (#232)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user DROP verified');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user ADD verified TINYINT DEFAULT 0');
    }
}
