<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Review links given to people who speak a language, and the corrections they propose. */
final class Version20270102140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online review of the translations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE review_link (id INT AUTO_INCREMENT NOT NULL, language VARCHAR(5) NOT NULL, label VARCHAR(100) NOT NULL, fingerprint VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_D418D4E9FC0B754A (fingerprint), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE translation_proposal (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(10) NOT NULL, target LONGTEXT NOT NULL, previous_text LONGTEXT NOT NULL, proposed_text LONGTEXT NOT NULL, comment LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, accepted TINYINT DEFAULT NULL, review_link_id INT NOT NULL, INDEX IDX_ECF70BBB364AB686 (review_link_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE translation_proposal ADD CONSTRAINT FK_ECF70BBB364AB686 FOREIGN KEY (review_link_id) REFERENCES review_link (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE translation_proposal');
        $this->addSql('DROP TABLE review_link');
    }
}
