<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Accord WhatsApp des personnes et journal des messages';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD accord_whatsapp_le DATETIME DEFAULT NULL');
        $this->addSql('CREATE TABLE message_whatsapp (id INT AUTO_INCREMENT NOT NULL, date DATE NOT NULL, texte LONGTEXT NOT NULL, identifiant VARCHAR(255) DEFAULT NULL, erreur LONGTEXT DEFAULT NULL, cree_le DATETIME NOT NULL, personne_id INT NOT NULL, INDEX IDX_F297BD2CA21BD112 (personne_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE message_whatsapp ADD CONSTRAINT FK_F297BD2CA21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE message_whatsapp');
        $this->addSql('ALTER TABLE personne DROP accord_whatsapp_le');
    }
}
