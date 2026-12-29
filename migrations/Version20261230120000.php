<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Agenda personnel : version du lien, pour pouvoir le renouveler. */
final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Version du lien d’agenda de chaque personne';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD agenda_version INT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne DROP agenda_version');
    }
}
