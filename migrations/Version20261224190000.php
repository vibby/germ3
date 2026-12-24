<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Une personne peut être gardée à une place sans avoir le rôle';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE affectation ADD sans_role_accepte TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE affectation DROP sans_role_accepte');
    }
}
