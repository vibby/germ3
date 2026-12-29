<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Une place peut porter un texte (« Baptême », « Explorateurs »…) au lieu
 * d'une personne. Les copies des cases sont effacées : la prochaine
 * synchronisation relit chaque case avec les nouvelles règles, sans refaire
 * un premier import (les rôles ne sont pas redistribués).
 */
final class Version20261229100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notes du planning : colonne affectation.note, textes jusqu’à 255 caractères';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE affectation ADD note TINYINT(1) DEFAULT 0 NOT NULL, CHANGE nom_dans_le_sheet nom_dans_le_sheet VARCHAR(255) NOT NULL');
        $this->addSql("UPDATE cellule_synchronisee SET valeur = CONCAT(valeur, ' ⟲')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE affectation DROP note, CHANGE nom_dans_le_sheet nom_dans_le_sheet VARCHAR(100) NOT NULL');
    }
}
