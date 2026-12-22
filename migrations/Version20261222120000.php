<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Email non validé mis en attente de validation : l\'email d\'un compte n\'est plus qu\'une adresse validée (#222)';
    }

    public function up(Schema $schema): void
    {
        // Une adresse déjà en attente l'emporte : c'est la dernière saisie
        $this->addSql('UPDATE user SET pending_email = COALESCE(pending_email, email), email = NULL WHERE email IS NOT NULL AND (verified IS NULL OR verified = 0)');
    }

    public function down(Schema $schema): void
    {
        // Remettre ces adresses en email pourrait en faire deux identiques : la version précédente sait lire ces données
        $this->throwIrreversibleMigrationException();
    }
}
