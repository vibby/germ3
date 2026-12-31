<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Jetons personnels d'accès à l'API. */
final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Jetons API';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE jeton_api (id INT AUTO_INCREMENT NOT NULL, personne_id INT NOT NULL, nom VARCHAR(100) NOT NULL, empreinte VARCHAR(64) NOT NULL, fin VARCHAR(4) NOT NULL, cree_le DATETIME NOT NULL, expire_le DATETIME NOT NULL, utilise_le DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_B1E22F3932AF9675 (empreinte), INDEX IDX_B1E22F39A21BD112 (personne_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE jeton_api ADD CONSTRAINT FK_B1E22F39A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE jeton_api');
    }
}
