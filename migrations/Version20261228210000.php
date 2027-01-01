<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Planning\Grid\Text;
use App\Support\Values;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * L'import du 28 décembre a créé des personnes à partir de notes du Sheet :
 * activités, groupes, morceaux de phrases. Le responsable les a relevées dans la
 * liste des personnes. Elles partent avec leurs places, si elles ont été créées
 * ce jour-là, sans téléphone ni compte.
 */
final class Version20261228210000 extends AbstractMigration
{
    private const NOTES_DU_SHEET = [
        '(LIVRE : ÉVANGILE',
        '(RENNES)',
        'AINÉS',
        'AMBASSADEURS',
        'AMEB',
        'APRÈS-MIDI',
        'ASSEMBLÉE',
        'AVENTURIERS',
        'BOURGEONS',
        'CEL',
        'COMITÉ',
        'COMPAGNONS',
        'CORPS',
        'DE JEAN)',
        'DE L\'UNION',
        'DE LA FEMME',
        'DE PRIÈRE',
        'DÉBAT',
        'DIACONAT',
        'EVANGÉLISAT°',
        'EXPLORATEURS',
        'FAMILLE',
        'FINANCIÈRE',
        'FORMATION',
        'JOURNÉE',
        'LIBRE',
        'MAH',
        'MIFEM',
        'PASTORAL',
        'PRIÈRE &',
        'RENCONTRE',
        'RÉUNION',
        'RÉUNIONS J.A.',
        'SABBAT',
        'SAINTE CÈNE',
        'SONORISATION',
    ];

    public function getDescription(): string
    {
        return 'Retire les fausses personnes créées par l\'import du 28 décembre';
    }

    public function up(Schema $schema): void
    {
        $lignes = $this->connection->fetchAllAssociative(
            "SELECT id, nom FROM personne WHERE creee_le >= '2026-12-28 00:00:00' AND telephone IS NULL AND email IS NULL AND admin = 0",
        );
        $ids = [];
        foreach ($lignes as $ligne) {
            if (\in_array(Text::key(Values::string($ligne, 'nom')), array_map(Text::key(...), self::NOTES_DU_SHEET), true)) {
                $ids[] = Values::int($ligne, 'id');
            }
        }
        if ([] === $ids) {
            $this->addSql('SELECT 1');

            return;
        }
        $liste = implode(',', $ids);
        $this->addSql("DELETE FROM affectation WHERE personne_id IN ($liste)");
        $this->addSql("DELETE FROM personne WHERE id IN ($liste)");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les fausses personnes ne reviennent pas.');
    }
}
