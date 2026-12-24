<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rôles administrables : table role, reliée aux personnes, affectations et cellules';
    }

    public function isTransactional(): bool
    {
        return false; // MySQL valide chaque changement de structure tout de suite.
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE role (id INT AUTO_INCREMENT NOT NULL, cle VARCHAR(60) NOT NULL, libelle VARCHAR(100) NOT NULL, libelle_sheet VARCHAR(100) NOT NULL, places INT NOT NULL, ordre INT NOT NULL, UNIQUE INDEX UNIQ_57698A6A41401D17 (cle), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql("INSERT INTO role (cle, libelle, libelle_sheet, places, ordre) VALUES ('sonorisation', 'Sonorisation', 'SONORISATION', 2, 1), ('projection_video', 'Projection / vidéo', 'DIAPORAMA*', 2, 2)");

        $this->addSql('CREATE TABLE personne_role (personne_id INT NOT NULL, role_id INT NOT NULL, INDEX IDX_B724AC76A21BD112 (personne_id), INDEX IDX_B724AC76D60322AC (role_id), PRIMARY KEY (personne_id, role_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE personne_role ADD CONSTRAINT FK_B724AC76A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE personne_role ADD CONSTRAINT FK_B724AC76D60322AC FOREIGN KEY (role_id) REFERENCES role (id) ON DELETE CASCADE');
        $this->addSql('INSERT INTO personne_role (personne_id, role_id) SELECT p.id, r.id FROM personne p JOIN role r ON JSON_CONTAINS(p.roles, JSON_QUOTE(r.cle))');
        $this->addSql('ALTER TABLE personne DROP roles');

        foreach (['affectation' => ['affectation_place', 'trimestre_id, date, role_id, position', 'F4DD61D3D60322AC'], 'cellule_synchronisee' => ['cellule_place', 'trimestre_id, role_id, date', 'AD28E21BD60322AC']] as $table => [$unique, $colonnes, $nom]) {
            $this->addSql("ALTER TABLE $table ADD role_id INT DEFAULT NULL");
            $this->addSql("UPDATE $table t JOIN role r ON r.cle = t.role SET t.role_id = r.id");
            $this->addSql("DROP INDEX $unique ON $table");
            $this->addSql("ALTER TABLE $table DROP role, CHANGE role_id role_id INT NOT NULL");
            $this->addSql("ALTER TABLE $table ADD CONSTRAINT FK_$nom FOREIGN KEY (role_id) REFERENCES role (id) ON DELETE CASCADE");
            $this->addSql("CREATE INDEX IDX_$nom ON $table (role_id)");
            $this->addSql("CREATE UNIQUE INDEX $unique ON $table ($colonnes)");
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les rôles créés dans l’application n’existent pas dans l’ancien modèle.');
    }
}
