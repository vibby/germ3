<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les postes des événements autres que le culte du samedi matin, sur les
 * lignes du modèle de Sheet. Leurs noms, repris dans les messages WhatsApp,
 * restent neutres. Un poste dont la clé existe déjà n'est pas recréé.
 */
final class Version20261228120000 extends AbstractMigration
{
    private const POSTES = [
        // clé, nom, ligne du Sheet, événement
        ['prise_de_parole_nord_loire', 'Prise de parole', 'PRÉDICATION NORD LOIRE', 'Culte de Nord Loire'],
        ['prise_de_parole_brouzils', 'Prise de parole', 'PRÉDICATION LES BROUZILS', 'Culte des Brouzils'],
        ['musique_brouzils', 'Musique', 'MUSIQUE LES BROUZILS', 'Culte des Brouzils'],
        ['apres_midi', 'Programme de l’après-midi', 'SABBAT APRÈS-MIDI', 'Samedi après-midi'],
        ['dimanche', 'Activité du dimanche', 'EN SEMAINE', 'Dimanche'],
        ['mercredi', 'Réunion du mercredi', 'MERCREDI*', 'Mercredi soir'],
    ];

    public function getDescription(): string
    {
        return 'Postes des événements autres que le culte du samedi matin';
    }

    public function up(Schema $schema): void
    {
        foreach (self::POSTES as $ordre => [$cle, $libelle, $ligne, $evenement]) {
            $this->addSql(
                'INSERT INTO poste (cle, libelle, libelle_sheet, places, ordre, evenement_id) SELECT ?, ?, ?, 1, ?, e.id FROM evenement e WHERE e.libelle = ? AND NOT EXISTS (SELECT 1 FROM poste p WHERE p.cle = ?)',
                [$cle, $libelle, $ligne, $ordre + 1, $evenement, $cle],
            );
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::POSTES as [$cle]) {
            $this->addSql('DELETE FROM poste WHERE cle = ?', [$cle]);
        }
    }
}
