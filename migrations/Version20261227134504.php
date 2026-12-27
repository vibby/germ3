<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227134504 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Liens personnels et réponses de disponibilités';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE lien_disponibilites (id INT AUTO_INCREMENT NOT NULL, periode VARCHAR(7) NOT NULL, empreinte VARCHAR(64) NOT NULL, cree_le DATETIME NOT NULL, expire_le DATETIME NOT NULL, revoque_le DATETIME DEFAULT NULL, personne_id INT NOT NULL, UNIQUE INDEX UNIQ_6B5445D332AF9675 (empreinte), INDEX IDX_6B5445D3A21BD112 (personne_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE reponse_disponibilites (id INT AUTO_INCREMENT NOT NULL, periode VARCHAR(7) NOT NULL, indisponible JSON NOT NULL, repondu_le DATETIME NOT NULL, personne_id INT NOT NULL, UNIQUE INDEX reponse_unique (personne_id, periode), INDEX IDX_550D32A8A21BD112 (personne_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE lien_disponibilites ADD CONSTRAINT FK_6B5445D3A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE reponse_disponibilites ADD CONSTRAINT FK_550D32A8A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lien_disponibilites DROP FOREIGN KEY FK_6B5445D3A21BD112');
        $this->addSql('ALTER TABLE reponse_disponibilites DROP FOREIGN KEY FK_550D32A8A21BD112');
        $this->addSql('DROP TABLE lien_disponibilites');
        $this->addSql('DROP TABLE reponse_disponibilites');
    }
}
