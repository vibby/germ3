<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Langue des e-mails d'une personne, et celle d'une demande d'inscription. */
final class Version20261231160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Langue des personnes et des demandes d’inscription';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD langue VARCHAR(5) DEFAULT NULL');
        $this->addSql('ALTER TABLE demande_inscription ADD langue VARCHAR(5) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne DROP langue');
        $this->addSql('ALTER TABLE demande_inscription DROP langue');
    }
}
