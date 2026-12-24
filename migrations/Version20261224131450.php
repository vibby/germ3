<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261224131450 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE affectation (id INT AUTO_INCREMENT NOT NULL, date DATE NOT NULL, role VARCHAR(30) NOT NULL, position INT NOT NULL, nom_dans_le_sheet VARCHAR(100) NOT NULL, statut VARCHAR(20) NOT NULL, modifiee_par VARCHAR(20) NOT NULL, modifiee_le DATETIME NOT NULL, trimestre_id INT NOT NULL, personne_id INT DEFAULT NULL, UNIQUE INDEX affectation_place (trimestre_id, date, role, position), INDEX IDX_F4DD61D3B9DB5D9D (trimestre_id), INDEX IDX_F4DD61D3A21BD112 (personne_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE alerte (id INT AUTO_INCREMENT NOT NULL, message LONGTEXT NOT NULL, creee_le DATETIME NOT NULL, traitee_le DATETIME DEFAULT NULL, trimestre_id INT DEFAULT NULL, INDEX IDX_3AE753AB9DB5D9D (trimestre_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE cellule_synchronisee (id INT AUTO_INCREMENT NOT NULL, role VARCHAR(30) NOT NULL, date DATE NOT NULL, valeur LONGTEXT NOT NULL, maj_le DATETIME NOT NULL, trimestre_id INT NOT NULL, UNIQUE INDEX cellule_place (trimestre_id, role, date), INDEX IDX_AD28E21BB9DB5D9D (trimestre_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE compte_google (id INT AUTO_INCREMENT NOT NULL, jeton_de_renouvellement LONGTEXT NOT NULL, connecte_le DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE personne (id INT AUTO_INCREMENT NOT NULL, nom VARCHAR(100) NOT NULL, alias JSON NOT NULL, roles JSON NOT NULL, creee_le DATETIME NOT NULL, UNIQUE INDEX UNIQ_FCEC9EF6C6E55B5 (nom), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE trimestre (id INT AUTO_INCREMENT NOT NULL, libelle VARCHAR(100) NOT NULL, spreadsheet_id VARCHAR(100) NOT NULL, programmes JSON NOT NULL, samedis JSON NOT NULL, derniere_synchro DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_5406BC48C529D0E6 (spreadsheet_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE affectation ADD CONSTRAINT FK_F4DD61D3B9DB5D9D FOREIGN KEY (trimestre_id) REFERENCES trimestre (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE affectation ADD CONSTRAINT FK_F4DD61D3A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE alerte ADD CONSTRAINT FK_3AE753AB9DB5D9D FOREIGN KEY (trimestre_id) REFERENCES trimestre (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE cellule_synchronisee ADD CONSTRAINT FK_AD28E21BB9DB5D9D FOREIGN KEY (trimestre_id) REFERENCES trimestre (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE affectation DROP FOREIGN KEY FK_F4DD61D3B9DB5D9D');
        $this->addSql('ALTER TABLE affectation DROP FOREIGN KEY FK_F4DD61D3A21BD112');
        $this->addSql('ALTER TABLE alerte DROP FOREIGN KEY FK_3AE753AB9DB5D9D');
        $this->addSql('ALTER TABLE cellule_synchronisee DROP FOREIGN KEY FK_AD28E21BB9DB5D9D');
        $this->addSql('DROP TABLE affectation');
        $this->addSql('DROP TABLE alerte');
        $this->addSql('DROP TABLE cellule_synchronisee');
        $this->addSql('DROP TABLE compte_google');
        $this->addSql('DROP TABLE personne');
        $this->addSql('DROP TABLE trimestre');
    }
}
