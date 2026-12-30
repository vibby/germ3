<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * L'adresse postale en trois champs : numéro et rue, code postal, commune.
 * Les adresses déjà saisies sont reprises : la première ligne devient la rue ;
 * une dernière ligne « 44000 Nantes » donne le code postal et la commune ;
 * sinon tout reste dans la rue.
 */
final class Version20261231090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adresse des personnes en trois champs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD rue VARCHAR(200) DEFAULT NULL, ADD code_postal VARCHAR(10) DEFAULT NULL, ADD commune VARCHAR(100) DEFAULT NULL');
        $derniere = "TRIM(SUBSTRING_INDEX(adresse, '\\n', -1))";
        $this->addSql("UPDATE personne SET
            rue = LEFT(TRIM(SUBSTRING_INDEX(adresse, '\\n', 1)), 200),
            code_postal = SUBSTRING_INDEX($derniere, ' ', 1),
            commune = LEFT(TRIM(SUBSTRING($derniere, LOCATE(' ', $derniere) + 1)), 100)
            WHERE adresse LIKE '%\\n%' AND $derniere REGEXP '^[0-9]{5} .+'");
        $this->addSql("UPDATE personne SET rue = LEFT(TRIM(REPLACE(adresse, '\\n', ', ')), 200) WHERE adresse IS NOT NULL AND rue IS NULL");
        $this->addSql('ALTER TABLE personne DROP adresse');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD adresse VARCHAR(255) DEFAULT NULL');
        $this->addSql("UPDATE personne SET adresse = NULLIF(TRIM(CONCAT_WS('\\n', rue, NULLIF(TRIM(CONCAT_WS(' ', code_postal, commune)), ''))), '')");
        $this->addSql('ALTER TABLE personne DROP rue, DROP code_postal, DROP commune');
    }
}
