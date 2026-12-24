<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Réponse comprise dans un message WhatsApp reçu';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message_recu ADD reponse VARCHAR(20) DEFAULT NULL, ADD jour DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE message_recu DROP reponse, DROP jour');
    }
}
