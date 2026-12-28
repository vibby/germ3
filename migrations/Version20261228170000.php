<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les rôles : ce qu'une personne sait faire. Un rôle par nom de poste (les
 * deux « Prise de parole » n'en font qu'un) ; chaque personne reçoit les rôles
 * des postes qu'elle avait cochés. Le poste prend désormais le nom de son rôle.
 */
final class Version20261228170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rôles des personnes ; chaque poste a un rôle';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE role (id INT AUTO_INCREMENT NOT NULL, libelle VARCHAR(100) NOT NULL, UNIQUE INDEX UNIQ_57698A6AA4D60759 (libelle), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('INSERT INTO role (libelle) SELECT MIN(libelle) FROM poste GROUP BY libelle');
        $this->addSql('ALTER TABLE poste ADD role_id INT DEFAULT NULL');
        $this->addSql('UPDATE poste p JOIN role r ON r.libelle = p.libelle SET p.role_id = r.id');
        $this->addSql('ALTER TABLE poste MODIFY role_id INT NOT NULL, DROP libelle');
        $this->addSql('CREATE INDEX IDX_7C890FABD60322AC ON poste (role_id)');
        $this->addSql('ALTER TABLE poste ADD CONSTRAINT FK_7C890FABD60322AC FOREIGN KEY (role_id) REFERENCES role (id)');

        $this->addSql('CREATE TABLE personne_role (personne_id INT NOT NULL, role_id INT NOT NULL, INDEX IDX_B724AC76A21BD112 (personne_id), INDEX IDX_B724AC76D60322AC (role_id), PRIMARY KEY (personne_id, role_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('INSERT INTO personne_role (personne_id, role_id) SELECT DISTINCT pp.personne_id, p.role_id FROM personne_poste pp JOIN poste p ON p.id = pp.poste_id');
        $this->addSql('ALTER TABLE personne_role ADD CONSTRAINT FK_B724AC76A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE personne_role ADD CONSTRAINT FK_B724AC76D60322AC FOREIGN KEY (role_id) REFERENCES role (id) ON DELETE CASCADE');
        $this->addSql('DROP TABLE personne_poste');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les rôles ne se défont pas automatiquement.');
    }
}
