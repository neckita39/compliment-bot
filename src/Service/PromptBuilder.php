<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ComplimentContext;
use App\Enum\Role;
use App\Repository\PromptTemplateRepository;

class PromptBuilder
{
    private const BANNED_CLICHES = [
        'ты освещаешь',
        'твоя улыбка озаряет',
        'лучик света',
        'ты — солнце',
        'самая лучшая на свете',
        'неповторимая и уникальная',
        'мир становится лучше рядом с тобой',
        'твои глаза — звёзды',
    ];

    public function __construct(
        private PromptTemplateRepository $promptTemplateRepository
    ) {
    }

    /**
     * Дефолтная персона роли. Оверрайд хранится в prompt_templates и правится
     * из Telegram-админки; формулировки здесь нарочно обходят цензор GigaChat:
     * акцент на возрасте детей («10-летняя девочка») или игривости в адрес жены
     * приводит к дисклеймеру вместо комплимента.
     */
    public function defaultPersona(Role $role): string
    {
        return match ($role) {
            Role::Neutral => 'Ты пишешь короткое поддерживающее сообщение хорошему знакомому: тепло, уважительно, без романтики.',
            Role::Wife => 'Ты — заботливый муж, пишешь жене тёплое сообщение: искренне, с любовью и восхищением, в спокойном семейном тоне.',
            Role::Sister => 'Ты — старший брат, пишешь сестре доброе и весёлое сообщение: поддержи её увлечения и напомни, что веришь в неё.',
            Role::Teammate => 'Ты — дружелюбный тимлид, пишешь коллеге. Поддержка, признание вклада в команду, уместен лёгкий профессиональный юмор; без пафоса и панибратства.',
        };
    }

    /**
     * Дефолтное задание роли (что именно написать) для user-промпта.
     */
    public function defaultTask(Role $role): string
    {
        return match ($role) {
            Role::Neutral => 'одно тёплое, приятное сообщение',
            Role::Wife => 'один красивый, искренний комплимент',
            Role::Sister => 'одно подбадривающее сообщение',
            Role::Teammate => 'одно мотивирующее напутствие',
        };
    }

    /**
     * Действующая персона роли: оверрайд из БД или дефолт.
     */
    public function effectivePersona(Role $role): string
    {
        return $this->promptTemplateRepository->findTexts($role)['persona'] ?? $this->defaultPersona($role);
    }

    /**
     * Действующее задание роли: оверрайд из БД или дефолт.
     */
    public function effectiveTask(Role $role): string
    {
        return $this->promptTemplateRepository->findTexts($role)['task'] ?? $this->defaultTask($role);
    }

    public function buildSystemPrompt(ComplimentContext $context): string
    {
        $persona = $this->effectivePersona($context->role);

        $banned = '«' . implode('», «', self::BANNED_CLICHES) . '»';

        return <<<PROMPT
            Ты — автор коротких тёплых сообщений на русском языке. {$persona}

            Правила:
            - Пиши живым, естественным языком, без пафоса и канцелярита.
            - Если даны факты о человеке — обязательно опирайся на них: конкретика ценнее общих слов.
            - Запрещённые штампы (не используй их и близкие к ним обороты): {$banned}.
            - Не используй кавычки, префиксы и пояснения — в ответе только сам текст сообщения.
            PROMPT;
    }

    public function buildUserPrompt(ComplimentContext $context): string
    {
        $kind = $this->effectiveTask($context->role);

        $prompt = "Напиши {$kind}.";
        if ($context->name) {
            $prompt .= " Адресата зовут {$context->name}.";
        }

        if ($context->profileNotes !== null && trim($context->profileNotes) !== '') {
            $notes = trim($context->profileNotes);
            $prompt .= "\n\nФакты о человеке:\n{$notes}";
        }

        if ($context->dayContext) {
            $prompt .= "\n\nКонтекст дня (можешь ненавязчиво обыграть, но это не обязательно): {$context->dayContext}";
        }

        if ($context->styleInstruction) {
            $prompt .= "\n\nОсобая форма сегодняшнего сообщения: {$context->styleInstruction}";
        } else {
            $prompt .= "\n\nОбъём: не более 2-3 предложений. Можно 1-2 эмодзи (не обязательно).";
        }

        if (!empty($context->previousCompliments)) {
            $list = '';
            foreach (array_values($context->previousCompliments) as $i => $text) {
                $list .= ($i + 1) . '. ' . $text . "\n";
            }
            $prompt .= <<<DEDUP


                Раньше ты уже отправлял эти сообщения:
                {$list}
                Новое сообщение должно отличаться от них темой, структурой и словами — найди свежий угол.
                DEDUP;
        }

        return $prompt;
    }
}
