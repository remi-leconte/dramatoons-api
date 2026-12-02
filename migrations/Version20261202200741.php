<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202200741 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Vérification de l\'email par lien signé (symfonycasts/verify-email-bundle) : suppression de resetToken et resetTokenExpiration';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user DROP resetTokenExpiration, DROP resetToken');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user ADD resetTokenExpiration DATETIME DEFAULT NULL, ADD resetToken VARCHAR(255) DEFAULT NULL');
    }
}
