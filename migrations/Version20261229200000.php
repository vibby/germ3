<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Les messages écrits au bot Telegram arrivent aussi dans la page Messages. */
final class Version20261229200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Canal des messages reçus : message_recu.canal';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE message_recu ADD canal VARCHAR(10) DEFAULT 'whatsapp' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message_recu DROP canal');
    }
}
