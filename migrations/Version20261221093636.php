<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221093636 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adresse email en attente de validation, préparation (#221)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user ADD pending_email VARCHAR(180) DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_8D93D6497807FE7C ON user (pending_email)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_8D93D6497807FE7C ON user');
        $this->addSql('ALTER TABLE user DROP pending_email');
    }
}
