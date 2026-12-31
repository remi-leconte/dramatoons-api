<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231202843 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Supprime l\'index de l\'adresse en attente, dont aucune recherche du site ne se sert plus (#310)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_8D93D6497807FE7C ON user');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE INDEX IDX_8D93D6497807FE7C ON user (pending_email)');
    }
}
