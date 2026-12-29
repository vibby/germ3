<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Chaque personne choisit son canal (WhatsApp ou e-mail) ; le journal des envois note le canal. */
final class Version20261229140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Canal des messages : personne.canal, message_whatsapp.canal et jeton de réponse';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE personne ADD canal VARCHAR(10) DEFAULT 'whatsapp' NOT NULL");
        $this->addSql("ALTER TABLE message_whatsapp ADD canal VARCHAR(10) DEFAULT 'whatsapp' NOT NULL, ADD jeton_reponse VARCHAR(64) DEFAULT NULL");
        $this->addSql('CREATE UNIQUE INDEX UNIQ_F297BD2C3F43258B ON message_whatsapp (jeton_reponse)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_F297BD2C3F43258B ON message_whatsapp');
        $this->addSql('ALTER TABLE message_whatsapp DROP canal, DROP jeton_reponse');
        $this->addSql('ALTER TABLE personne DROP canal');
    }
}
