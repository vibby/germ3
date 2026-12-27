<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227153835 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sujet des messages WhatsApp (lien des disponibilités)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message_whatsapp ADD sujet VARCHAR(20) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message_whatsapp DROP sujet');
    }
}
