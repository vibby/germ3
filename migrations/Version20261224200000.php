<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Numéro de téléphone des personnes, pour WhatsApp';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD telephone VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne DROP telephone');
    }
}
