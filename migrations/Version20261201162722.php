<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201162722 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Famille des jetons de rafraîchissement (Gesdinet 3), vide pour les jetons existants';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE refresh_tokens ADD family VARCHAR(32) DEFAULT NULL, ADD family_valid DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_9BACE7E1A5E6215B ON refresh_tokens (family)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_9BACE7E1A5E6215B ON refresh_tokens');
        $this->addSql('ALTER TABLE refresh_tokens DROP family, DROP family_valid');
    }
}
