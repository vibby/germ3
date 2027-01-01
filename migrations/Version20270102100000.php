<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** An alert's English key and values, to show it in the reader's language. */
final class Version20270102100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Alerts in the reader’s language';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE alert ADD text_key LONGTEXT DEFAULT NULL, ADD text_values JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE alert DROP text_key, DROP text_values');
    }
}
