<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227161601 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Disponibilités : samedis « je ne sais pas encore »';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reponse_disponibilites ADD incertain JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reponse_disponibilites DROP incertain');
    }
}
