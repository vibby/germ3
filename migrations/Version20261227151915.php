<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227151915 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Groupe admin : e-mail et mot de passe des personnes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD `admin` TINYINT DEFAULT 0 NOT NULL, ADD email VARCHAR(180) DEFAULT NULL, ADD mot_de_passe VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FCEC9EFE7927C74 ON personne (email)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_FCEC9EFE7927C74 ON personne');
        $this->addSql('ALTER TABLE personne DROP `admin`, DROP email, DROP mot_de_passe');
    }
}
