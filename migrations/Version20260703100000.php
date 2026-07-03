<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260703100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Personalization: profile_notes, birthday, last_scheduled_date; role for B24; history context default 10';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE subscriptions ADD COLUMN profile_notes TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE subscriptions ADD COLUMN birthday DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE subscriptions ADD COLUMN last_scheduled_date DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE subscriptions ALTER COLUMN history_context_size SET DEFAULT 10');
        $this->addSql('UPDATE subscriptions SET history_context_size = 10 WHERE history_context_size = 1');

        $this->addSql('ALTER TABLE bitrix24_subscriptions ADD COLUMN profile_notes TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE bitrix24_subscriptions ADD COLUMN birthday DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE bitrix24_subscriptions ADD COLUMN last_scheduled_date DATE DEFAULT NULL');
        $this->addSql("ALTER TABLE bitrix24_subscriptions ADD COLUMN role VARCHAR(50) NOT NULL DEFAULT 'teammate'");
        $this->addSql('ALTER TABLE bitrix24_subscriptions ALTER COLUMN history_context_size SET DEFAULT 10');
        $this->addSql('UPDATE bitrix24_subscriptions SET history_context_size = 10 WHERE history_context_size = 1');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE subscriptions DROP COLUMN profile_notes');
        $this->addSql('ALTER TABLE subscriptions DROP COLUMN birthday');
        $this->addSql('ALTER TABLE subscriptions DROP COLUMN last_scheduled_date');
        $this->addSql('ALTER TABLE subscriptions ALTER COLUMN history_context_size SET DEFAULT 1');

        $this->addSql('ALTER TABLE bitrix24_subscriptions DROP COLUMN profile_notes');
        $this->addSql('ALTER TABLE bitrix24_subscriptions DROP COLUMN birthday');
        $this->addSql('ALTER TABLE bitrix24_subscriptions DROP COLUMN last_scheduled_date');
        $this->addSql('ALTER TABLE bitrix24_subscriptions DROP COLUMN role');
        $this->addSql('ALTER TABLE bitrix24_subscriptions ALTER COLUMN history_context_size SET DEFAULT 1');
    }
}
