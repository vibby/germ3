<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Suppression, une seule fois, de tous les trimestres, à la demande du
 * responsable, avant de les relier à nouveau. Partent avec eux (ON DELETE
 * CASCADE) : affectations, copies des cellules, alertes, demandes de
 * remplacement. Restent : personnes, lieux, événements, postes, réglages,
 * messages WhatsApp, disponibilités, et les Google Sheets eux-mêmes.
 */
final class Version20261228150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Supprime tous les trimestres et leur planning';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DELETE FROM trimestre');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les trimestres supprimés ne reviennent pas.');
    }
}
