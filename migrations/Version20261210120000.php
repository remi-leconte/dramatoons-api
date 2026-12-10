<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Coupe toutes les sessions de l\'extension (refresh tokens) ouvertes avant #187';
    }

    public function up(Schema $schema): void
    {
        // Avant #187, celles d'un login changé ou supprimé restaient en base, et un compte qui l'a déjà repris ne s'en distingue plus
        $this->addSql('DELETE FROM refresh_tokens');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les refresh tokens supprimés ne peuvent pas être recréés.');
    }
}
