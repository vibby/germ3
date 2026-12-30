<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Départements : des postes, et les responsables qui les remplissent. */
final class Version20261230150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Départements des postes, des responsables et des invitations ; poste des alertes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE departement (id INT AUTO_INCREMENT NOT NULL, nom VARCHAR(60) NOT NULL, UNIQUE INDEX UNIQ_C1765B636C6E55B5 (nom), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE poste ADD departement_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE poste ADD CONSTRAINT FK_7C890FABCCF9E01E FOREIGN KEY (departement_id) REFERENCES departement (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_7C890FABCCF9E01E ON poste (departement_id)');
        $this->addSql('ALTER TABLE alerte ADD poste_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE alerte ADD CONSTRAINT FK_3AE753AA0905086 FOREIGN KEY (poste_id) REFERENCES poste (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_3AE753AA0905086 ON alerte (poste_id)');
        $this->addSql('ALTER TABLE personne ADD departement_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE personne ADD CONSTRAINT FK_FCEC9EFCCF9E01E FOREIGN KEY (departement_id) REFERENCES departement (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX IDX_FCEC9EFCCF9E01E ON personne (departement_id)');
        $this->addSql('ALTER TABLE invitation ADD departement_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE invitation ADD CONSTRAINT FK_F11D61A2CCF9E01E FOREIGN KEY (departement_id) REFERENCES departement (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_F11D61A2CCF9E01E ON invitation (departement_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invitation DROP FOREIGN KEY FK_F11D61A2CCF9E01E');
        $this->addSql('DROP INDEX IDX_F11D61A2CCF9E01E ON invitation');
        $this->addSql('ALTER TABLE invitation DROP departement_id');
        $this->addSql('ALTER TABLE personne DROP FOREIGN KEY FK_FCEC9EFCCF9E01E');
        $this->addSql('DROP INDEX IDX_FCEC9EFCCF9E01E ON personne');
        $this->addSql('ALTER TABLE personne DROP departement_id');
        $this->addSql('ALTER TABLE alerte DROP FOREIGN KEY FK_3AE753AA0905086');
        $this->addSql('DROP INDEX IDX_3AE753AA0905086 ON alerte');
        $this->addSql('ALTER TABLE alerte DROP poste_id');
        $this->addSql('ALTER TABLE poste DROP FOREIGN KEY FK_7C890FABCCF9E01E');
        $this->addSql('DROP INDEX IDX_7C890FABCCF9E01E ON poste');
        $this->addSql('ALTER TABLE poste DROP departement_id');
        $this->addSql('DROP TABLE departement');
    }
}
