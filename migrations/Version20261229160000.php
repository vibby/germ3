<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Telegram : la conversation de chaque personne avec le bot, et son lien d'inscription. */
final class Version20261229160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Canal Telegram : conversation et jeton d’inscription sur personne';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD telegram_chat VARCHAR(32) DEFAULT NULL, ADD telegram_reli_le DATETIME DEFAULT NULL, ADD telegram_jeton VARCHAR(64) DEFAULT NULL, ADD telegram_jeton_expire_le DATETIME DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FCEC9EF1F046739 ON personne (telegram_jeton)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_FCEC9EF1F046739 ON personne');
        $this->addSql('ALTER TABLE personne DROP telegram_chat, DROP telegram_reli_le, DROP telegram_jeton, DROP telegram_jeton_expire_le');
    }
}
