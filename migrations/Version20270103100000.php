<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Exchanges of services offered between volunteers. */
final class Version20270103100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Swap proposals between volunteers';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE swap_proposal (id INT AUTO_INCREMENT NOT NULL, state VARCHAR(10) NOT NULL, created_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, given_id INT NOT NULL, taken_id INT NOT NULL, requester_id INT NOT NULL, colleague_id INT NOT NULL, INDEX IDX_48A7376F6F72F50E (given_id), INDEX IDX_48A7376F11E19CE4 (taken_id), INDEX IDX_48A7376FED442CF4 (requester_id), INDEX IDX_48A7376F92482EE7 (colleague_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE swap_proposal ADD CONSTRAINT FK_48A7376F6F72F50E FOREIGN KEY (given_id) REFERENCES assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE swap_proposal ADD CONSTRAINT FK_48A7376F11E19CE4 FOREIGN KEY (taken_id) REFERENCES assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE swap_proposal ADD CONSTRAINT FK_48A7376FED442CF4 FOREIGN KEY (requester_id) REFERENCES person (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE swap_proposal ADD CONSTRAINT FK_48A7376F92482EE7 FOREIGN KEY (colleague_id) REFERENCES person (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE swap_proposal');
    }
}
