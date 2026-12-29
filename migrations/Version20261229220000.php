<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Inscription libre : les demandes en attente de validation par un admin. */
final class Version20261229220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Demandes d’inscription libre';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE demande_inscription (id INT AUTO_INCREMENT NOT NULL, nom VARCHAR(100) NOT NULL, email VARCHAR(180) NOT NULL, cree_le DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE demande_inscription');
    }
}
