<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ComplimentContext;
use App\Enum\Role;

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

    public function buildSystemPrompt(ComplimentContext $context): string
    {
        $persona = match ($context->role) {
            Role::Neutral => 'Ты пишешь короткое поддерживающее сообщение хорошему знакомому: тепло, уважительно, без романтики.',
            Role::Wife => 'Ты — любящий муж, пишешь жене. Искренне, нежно, лично; можно легко и игриво.',
            // Формулировка нарочно без акцента на возраст ребёнка:
            // явное «10-летней девочке» триггерит цензор GigaChat,
            // и вместо комплимента приходит дисклеймер
            Role::Sister => 'Ты — старший брат, пишешь тёплое сообщение младшей сестре. Просто, весело и по-доброму; можно подбодрить в учёбе и увлечениях.',
            Role::Teammate => 'Ты — дружелюбный тимлид, пишешь коллеге. Поддержка, признание вклада в команду, уместен лёгкий профессиональный юмор; без пафоса и панибратства.',
        };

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
        $kind = match ($context->role) {
            Role::Neutral => 'одно тёплое, приятное сообщение',
            Role::Wife => 'один красивый, искренний комплимент',
            Role::Sister => 'одно подбадривающее сообщение',
            Role::Teammate => 'одно мотивирующее напутствие',
        };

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
