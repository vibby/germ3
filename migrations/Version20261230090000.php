<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Liens personnels envoyés par le bot : réglages et prochains services. */
final class Version20261230090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Liens personnels (mon compte, mes services)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE lien_personnel (id INT AUTO_INCREMENT NOT NULL, empreinte VARCHAR(64) NOT NULL, cree_le DATETIME NOT NULL, expire_le DATETIME NOT NULL, personne_id INT NOT NULL, UNIQUE INDEX UNIQ_440C2BE632AF9675 (empreinte), INDEX IDX_440C2BE6A21BD112 (personne_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE lien_personnel ADD CONSTRAINT FK_440C2BE6A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE lien_personnel');
    }
}
