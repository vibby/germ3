<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Adresse postale et coordonnées GPS des personnes, pour la carte. */
final class Version20261230200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adresse et coordonnées GPS des personnes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD adresse VARCHAR(255) DEFAULT NULL, ADD latitude DOUBLE PRECISION DEFAULT NULL, ADD longitude DOUBLE PRECISION DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne DROP adresse, DROP latitude, DROP longitude');
    }
}
