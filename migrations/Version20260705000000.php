<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260705000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Prompt templates: per-role persona/task overrides editable from Telegram admin';
    }

    public function up(Schema $schema): void
    {
        // Пустая таблица = дефолтные промпты из кода (PromptBuilder);
        // строки появляются только после правки из админки
        $this->addSql('CREATE TABLE prompt_templates (
            id SERIAL NOT NULL,
            role VARCHAR(50) NOT NULL,
            persona TEXT DEFAULT NULL,
            task TEXT DEFAULT NULL,
            updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
            PRIMARY KEY(id)
        )');
        $this->addSql('CREATE UNIQUE INDEX uniq_prompt_templates_role ON prompt_templates (role)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE prompt_templates');
    }
}
