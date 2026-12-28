<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lieux de culte et événements ; les « rôles » deviennent des « postes »
 * d'un événement. Les données sont gardées : tables et colonnes renommées.
 */
final class Version20261228100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lieux, événements, postes (anciens rôles)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE lieu (id INT AUTO_INCREMENT NOT NULL, nom VARCHAR(100) NOT NULL, par_defaut TINYINT(1) DEFAULT 0 NOT NULL, ordre INT NOT NULL, UNIQUE INDEX UNIQ_2F577D596C6E55B5 (nom), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql("INSERT INTO lieu (nom, par_defaut, ordre) VALUES ('Nantes', 1, 1), ('Nord Loire', 0, 2), ('Les Brouzils', 0, 3)");
        $this->addSql('CREATE TABLE evenement (id INT AUTO_INCREMENT NOT NULL, libelle VARCHAR(100) NOT NULL, decalage INT NOT NULL, heure VARCHAR(5) DEFAULT NULL, ordre INT NOT NULL, section VARCHAR(100) DEFAULT NULL, lieu_id INT NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        // Chaque événement se lit dans sa section du Sheet ; les cultes de Nord Loire
        // et des Brouzils ont leurs lignes en haut, avec celui de Nantes.
        $this->addSql("INSERT INTO evenement (libelle, lieu_id, decalage, heure, ordre, section) SELECT e.libelle, l.id, e.decalage, e.heure, e.ordre, e.section FROM (
            SELECT 'Culte du samedi matin' libelle, 'Nantes' lieu, 0 decalage, NULL heure, 1 ordre, NULL section
            UNION ALL SELECT 'Samedi après-midi', 'Nantes', 0, NULL, 2, 'SABBAT APRÈS-MIDI'
            UNION ALL SELECT 'Dimanche', 'Nantes', 1, NULL, 3, 'EN SEMAINE'
            UNION ALL SELECT 'Mercredi soir', 'Nantes', 4, '19:30', 4, 'MERCREDI*'
            UNION ALL SELECT 'Culte de Nord Loire', 'Nord Loire', 0, NULL, 5, NULL
            UNION ALL SELECT 'Culte des Brouzils', 'Les Brouzils', 0, NULL, 6, NULL
        ) e JOIN lieu l ON l.nom = e.lieu");
        $this->addSql('CREATE INDEX IDX_B26681E6AB213CC ON evenement (lieu_id)');
        $this->addSql('ALTER TABLE evenement ADD CONSTRAINT FK_B26681E6AB213CC FOREIGN KEY (lieu_id) REFERENCES lieu (id)');

        // Les rôles deviennent les postes du culte du samedi matin.
        $this->addSql('ALTER TABLE affectation DROP FOREIGN KEY FK_F4DD61D3D60322AC');
        $this->addSql('ALTER TABLE cellule_synchronisee DROP FOREIGN KEY FK_AD28E21BD60322AC');
        $this->addSql('ALTER TABLE personne_role DROP FOREIGN KEY FK_B724AC76D60322AC');
        $this->addSql('ALTER TABLE personne_role DROP FOREIGN KEY FK_B724AC76A21BD112');
        $this->addSql('RENAME TABLE role TO poste');
        $this->addSql('ALTER TABLE poste ADD evenement_id INT DEFAULT NULL');
        $this->addSql("UPDATE poste SET evenement_id = (SELECT id FROM evenement WHERE libelle = 'Culte du samedi matin')");
        $this->addSql('ALTER TABLE poste MODIFY evenement_id INT NOT NULL');
        $this->addSql('ALTER TABLE affectation RENAME COLUMN role_id TO poste_id');
        $this->addSql('ALTER TABLE cellule_synchronisee RENAME COLUMN role_id TO poste_id');
        $this->addSql('RENAME TABLE personne_role TO personne_poste');
        $this->addSql('ALTER TABLE personne_poste RENAME COLUMN role_id TO poste_id');

        $this->addSql('ALTER TABLE affectation RENAME COLUMN sans_role_accepte TO sans_poste_accepte');

        $this->addSql('CREATE INDEX IDX_7C890FABFD02F13 ON poste (evenement_id)');
        $this->addSql('ALTER TABLE poste ADD CONSTRAINT FK_7C890FABFD02F13 FOREIGN KEY (evenement_id) REFERENCES evenement (id)');
        $this->addSql('ALTER TABLE poste RENAME INDEX UNIQ_57698A6A41401D17 TO UNIQ_7C890FAB41401D17');
        $this->addSql('ALTER TABLE affectation RENAME INDEX IDX_F4DD61D3D60322AC TO IDX_F4DD61D3A0905086');
        $this->addSql('ALTER TABLE affectation ADD CONSTRAINT FK_F4DD61D3A0905086 FOREIGN KEY (poste_id) REFERENCES poste (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE cellule_synchronisee RENAME INDEX IDX_AD28E21BD60322AC TO IDX_AD28E21BA0905086');
        $this->addSql('ALTER TABLE cellule_synchronisee ADD CONSTRAINT FK_AD28E21BA0905086 FOREIGN KEY (poste_id) REFERENCES poste (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE personne_poste RENAME INDEX IDX_B724AC76A21BD112 TO IDX_68681EC2A21BD112');
        $this->addSql('ALTER TABLE personne_poste RENAME INDEX IDX_B724AC76D60322AC TO IDX_68681EC2A0905086');
        $this->addSql('ALTER TABLE personne_poste ADD CONSTRAINT FK_68681EC2A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE personne_poste ADD CONSTRAINT FK_68681EC2A0905086 FOREIGN KEY (poste_id) REFERENCES poste (id) ON DELETE CASCADE');

        $this->addSql('ALTER TABLE personne ADD lieu_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_FCEC9EF6AB213CC ON personne (lieu_id)');
        $this->addSql('ALTER TABLE personne ADD CONSTRAINT FK_FCEC9EF6AB213CC FOREIGN KEY (lieu_id) REFERENCES lieu (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les événements et lieux ne se défont pas automatiquement.');
    }
}
