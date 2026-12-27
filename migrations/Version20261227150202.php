<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227150202 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Demandes de remplacement après un désistement';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE demande_remplacement (id INT AUTO_INCREMENT NOT NULL, etat VARCHAR(16) NOT NULL, creee_le DATETIME NOT NULL, echeance DATETIME NOT NULL, terminee_le DATETIME DEFAULT NULL, place_id INT NOT NULL, absent_id INT DEFAULT NULL, remplacant_id INT DEFAULT NULL, INDEX IDX_4F259F64DA6A219 (place_id), INDEX IDX_4F259F64E1399015 (absent_id), INDEX IDX_4F259F648C9B7025 (remplacant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE demande_remplacement ADD CONSTRAINT FK_4F259F64DA6A219 FOREIGN KEY (place_id) REFERENCES affectation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE demande_remplacement ADD CONSTRAINT FK_4F259F64E1399015 FOREIGN KEY (absent_id) REFERENCES personne (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE demande_remplacement ADD CONSTRAINT FK_4F259F648C9B7025 FOREIGN KEY (remplacant_id) REFERENCES personne (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE message_whatsapp ADD demande_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE message_whatsapp ADD CONSTRAINT FK_F297BD2C80E95E18 FOREIGN KEY (demande_id) REFERENCES demande_remplacement (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_F297BD2C80E95E18 ON message_whatsapp (demande_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message_whatsapp DROP FOREIGN KEY FK_F297BD2C80E95E18');
        $this->addSql('DROP INDEX IDX_F297BD2C80E95E18 ON message_whatsapp');
        $this->addSql('ALTER TABLE message_whatsapp DROP demande_id');
        $this->addSql('ALTER TABLE demande_remplacement DROP FOREIGN KEY FK_4F259F64DA6A219');
        $this->addSql('ALTER TABLE demande_remplacement DROP FOREIGN KEY FK_4F259F64E1399015');
        $this->addSql('ALTER TABLE demande_remplacement DROP FOREIGN KEY FK_4F259F648C9B7025');
        $this->addSql('DROP TABLE demande_remplacement');
    }
}
