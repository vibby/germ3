<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Messages WhatsApp reçus et suivi de la remise des envois';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE message_recu (id INT AUTO_INCREMENT NOT NULL, identifiant VARCHAR(255) NOT NULL, numero VARCHAR(16) DEFAULT NULL, expediteur VARCHAR(255) DEFAULT NULL, nom_profil VARCHAR(255) NOT NULL, texte LONGTEXT NOT NULL, envoye_le DATETIME NOT NULL, personne_id INT DEFAULT NULL, UNIQUE INDEX UNIQ_694498CEC90409EC (identifiant), INDEX IDX_694498CEA21BD112 (personne_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE message_recu ADD CONSTRAINT FK_694498CEA21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE message_whatsapp ADD etat VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message_whatsapp DROP etat');
        $this->addSql('DROP TABLE message_recu');
    }
}
