<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227171001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Invitations : création de compte par un lien de 24 heures';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE invitation (id INT AUTO_INCREMENT NOT NULL, email VARCHAR(180) NOT NULL, invite_par VARCHAR(100) NOT NULL, empreinte VARCHAR(64) NOT NULL, cree_le DATETIME NOT NULL, expire_le DATETIME NOT NULL, utilise_le DATETIME DEFAULT NULL, personne_id INT DEFAULT NULL, UNIQUE INDEX UNIQ_F11D61A232AF9675 (empreinte), INDEX IDX_F11D61A2A21BD112 (personne_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE invitation ADD CONSTRAINT FK_F11D61A2A21BD112 FOREIGN KEY (personne_id) REFERENCES personne (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invitation DROP FOREIGN KEY FK_F11D61A2A21BD112');
        $this->addSql('DROP TABLE invitation');
    }
}
