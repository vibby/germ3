<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Prénom et nom de famille de chaque personne, à compléter sur les fiches existantes. */
final class Version20261231100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Personne : prénom et nom de famille';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD prenom VARCHAR(100) DEFAULT NULL, ADD nom_de_famille VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE demande_inscription ADD prenom VARCHAR(100) DEFAULT NULL, ADD nom_de_famille VARCHAR(100) DEFAULT NULL, CHANGE nom nom VARCHAR(201) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne DROP prenom, DROP nom_de_famille');
        $this->addSql('ALTER TABLE demande_inscription DROP prenom, DROP nom_de_famille, CHANGE nom nom VARCHAR(100) NOT NULL');
    }
}
