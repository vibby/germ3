<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Jetons API : le droit d'écriture, refusé aux jetons existants. */
final class Version20261231140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Jetons API : écriture';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jeton_api ADD ecriture TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jeton_api DROP ecriture');
    }
}
