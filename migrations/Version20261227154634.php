<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227154634 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Liens « mot de passe oublié »';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE jeton_mot_de_passe (id INT AUTO_INCREMENT NOT NULL, empreinte VARCHAR(64) NOT NULL, cree_le DATETIME NOT NULL, expire_le DATETIME NOT NULL, utilise_le DATETIME DEFAULT NULL, personne_id INT NOT NULL, UNIQUE INDEX UNIQ_2319F22332AF9675 (empreinte), INDEX IDX_2319F223A21BD112 (personne_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE jeton_mot_de_passe ADD CONSTRAINT FK_2319F223A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jeton_mot_de_passe DROP FOREIGN KEY FK_2319F223A21BD112');
        $this->addSql('DROP TABLE jeton_mot_de_passe');
    }
}
