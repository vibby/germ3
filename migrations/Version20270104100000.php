<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** History of the schedule: who changed which slot, when and where. */
final class Version20270104100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'History of the changes of the schedule';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE schedule_change (id INT AUTO_INCREMENT NOT NULL, date DATE NOT NULL, duty_label VARCHAR(100) NOT NULL, name_before VARCHAR(255) NOT NULL, name_after VARCHAR(255) NOT NULL, status_before VARCHAR(20) DEFAULT NULL, status_after VARCHAR(20) NOT NULL, channel VARCHAR(20) NOT NULL, actor VARCHAR(255) DEFAULT NULL, changed_at DATETIME NOT NULL, quarter_id INT NOT NULL, INDEX schedule_change_at (changed_at), INDEX IDX_2276BA3FBED4A2B2 (quarter_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE schedule_change ADD CONSTRAINT FK_2276BA3FBED4A2B2 FOREIGN KEY (quarter_id) REFERENCES quarter (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE schedule_change DROP FOREIGN KEY FK_2276BA3FBED4A2B2');
        $this->addSql('DROP TABLE schedule_change');
    }
}
