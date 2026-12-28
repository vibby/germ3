<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le premier import du trimestre a pris pour des personnes des erreurs de
 * formule du Sheet (« #VALUE! ») et des horaires (« 15H »). germ ne les lit plus
 * comme des noms : on retire ces places et ces fausses personnes, si elles
 * n'ont ni téléphone ni compte.
 */
final class Version20261228190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retire les fausses personnes nées d\'erreurs de formule et d\'horaires';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("DELETE FROM affectation WHERE nom_dans_le_sheet LIKE '#%' OR nom_dans_le_sheet REGEXP '[0-9]'");
        $this->addSql("DELETE FROM personne WHERE (nom LIKE '#%' OR nom REGEXP '[0-9]') AND telephone IS NULL AND email IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les fausses personnes ne reviennent pas.');
    }
}
