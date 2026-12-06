<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206143802 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Marques de coupure des sessions (pool cache.revocation_sessions, cache.adapter.doctrine_dbal)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE revocation_sessions (item_id VARBINARY(255) NOT NULL, item_data MEDIUMBLOB NOT NULL, item_lifetime INT UNSIGNED DEFAULT NULL, item_time INT UNSIGNED NOT NULL, PRIMARY KEY (item_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE revocation_sessions');
    }
}
