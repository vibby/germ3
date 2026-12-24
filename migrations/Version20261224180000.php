<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sépare le rôle Projection / vidéo en Diaporama et Vidéo, qui partagent la même case du Sheet';
    }

    public function up(Schema $schema): void
    {
        // Sans effet si le rôle a été supprimé entre-temps.
        $this->addSql("UPDATE role r JOIN role p ON p.cle = 'projection_video' SET r.ordre = r.ordre + 1 WHERE r.ordre > p.ordre");
        $this->addSql("INSERT INTO role (cle, libelle, libelle_sheet, places, ordre) SELECT 'video', 'Vidéo', libelle_sheet, GREATEST(places - 1, 1), ordre + 1 FROM role WHERE cle = 'projection_video'");

        $roles = "JOIN role p ON p.id = t.role_id AND p.cle = 'projection_video' JOIN role v ON v.cle = 'video'";
        // On ne sait pas qui fait quoi : chacun garde les deux tâches, à ajuster dans la page Personnes.
        $this->addSql("INSERT INTO personne_role (personne_id, role_id) SELECT t.personne_id, v.id FROM personne_role t $roles");
        $this->addSql("INSERT INTO cellule_synchronisee (trimestre_id, role_id, date, valeur, maj_le) SELECT t.trimestre_id, v.id, t.date, t.valeur, t.maj_le FROM cellule_synchronisee t $roles");
        // Le premier nom de la case reste au diaporama, les suivants passent à la vidéo.
        $this->addSql("UPDATE affectation t $roles SET t.role_id = v.id, t.position = t.position - 1 WHERE t.position >= 1");

        $this->addSql("UPDATE role SET cle = 'diaporama', libelle = 'Diaporama', places = 1 WHERE cle = 'projection_video'");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les rôles se réunissent depuis la page Rôles.');
    }
}
