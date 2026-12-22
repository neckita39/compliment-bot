<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222195500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Apply the daily recipient limit only to scheduled postcards';
    }

    public function up(Schema $schema): void
    {
        if ($this->platform instanceof SqlitePlatform) {
            // SQLite не умеет удалять отдельное ограничение UNIQUE.
            $this->addSql('ALTER TABLE postcard_reservations RENAME TO old_postcard_reservations');
            $this->addSql('CREATE TABLE postcard_reservations (
                recipient VARCHAR(64) NOT NULL,
                digest VARCHAR(64) NOT NULL,
                scheduled_on DATE NOT NULL,
                PRIMARY KEY (recipient, digest),
                UNIQUE (scheduled_on, digest)
            )');
            $this->addSql('INSERT INTO postcard_reservations SELECT * FROM old_postcard_reservations');
            $this->addSql('DROP TABLE old_postcard_reservations');
        } else {
            $this->addSql('ALTER TABLE postcard_reservations
                DROP CONSTRAINT postcard_reservations_scheduled_on_recipient_key');
        }
        // Все ранее выданные открытки были плановыми.
        $this->addSql('ALTER TABLE postcard_reservations ADD COLUMN is_scheduled BOOLEAN NOT NULL DEFAULT TRUE');
        $this->addSql('CREATE UNIQUE INDEX uniq_scheduled_postcard
            ON postcard_reservations (scheduled_on, recipient) WHERE is_scheduled');
    }

    public function down(Schema $schema): void
    {
        // Если уже есть несколько открыток за день, восстановить ограничение
        // без потери истории нельзя. В таком случае вся транзакция откатится.
        $this->addSql('DROP INDEX uniq_scheduled_postcard');
        $this->addSql('ALTER TABLE postcard_reservations DROP COLUMN is_scheduled');
        if ($this->platform instanceof SqlitePlatform) {
            $this->addSql('CREATE UNIQUE INDEX postcard_reservations_scheduled_on_recipient_key
                ON postcard_reservations (scheduled_on, recipient)');
        } else {
            $this->addSql('ALTER TABLE postcard_reservations ADD CONSTRAINT
                postcard_reservations_scheduled_on_recipient_key UNIQUE (scheduled_on, recipient)');
        }
    }
}
