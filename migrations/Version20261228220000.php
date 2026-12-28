<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les lignes EN SEMAINE et MERCREDI du Sheet portent des horaires et des
 * activités, pas des bénévoles : à la demande du responsable, leurs postes
 * partent, avec leurs places (ON DELETE CASCADE) et les rôles que plus aucun
 * poste ne demande. Les événements restent.
 */
final class Version20261228220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Supprime les postes « Activité du dimanche » et « Réunion du mercredi »';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("DELETE FROM poste WHERE cle IN ('dimanche', 'mercredi')");
        $this->addSql('DELETE FROM role WHERE id NOT IN (SELECT role_id FROM poste)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les postes supprimés ne reviennent pas.');
    }
}
