<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Invitation par e-mail à choisir comment recevoir les messages du planning. */
final class Version20261229180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Invitation à choisir ses messages : jeton, dates d’invitation et de réponse sur personne';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE personne ADD inscription_jeton VARCHAR(64) DEFAULT NULL, ADD inscription_expire_le DATETIME DEFAULT NULL, ADD invitee_le DATETIME DEFAULT NULL, ADD inscrite_le DATETIME DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FCEC9EF50863036 ON personne (inscription_jeton)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_FCEC9EF50863036 ON personne');
        $this->addSql('ALTER TABLE personne DROP inscription_jeton, DROP inscription_expire_le, DROP invitee_le, DROP inscrite_le');
    }
}
