<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227171649 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Trimestre délié de son Google Sheet';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE trimestre CHANGE spreadsheet_id spreadsheet_id VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE trimestre CHANGE spreadsheet_id spreadsheet_id VARCHAR(100) NOT NULL');
    }
}
