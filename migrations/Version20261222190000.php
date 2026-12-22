<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember daily postcard editions and reserve each picture once per recipient and per day';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE postcard_editions (
            published_on DATE PRIMARY KEY,
            digest VARCHAR(64) NOT NULL UNIQUE
        )');
        $this->addSql('CREATE TABLE postcard_reservations (
            recipient VARCHAR(64) NOT NULL,
            digest VARCHAR(64) NOT NULL,
            scheduled_on DATE NOT NULL,
            PRIMARY KEY (recipient, digest),
            UNIQUE (scheduled_on, digest),
            UNIQUE (scheduled_on, recipient)
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE postcard_reservations');
        $this->addSql('DROP TABLE postcard_editions');
    }
}
