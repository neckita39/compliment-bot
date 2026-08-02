<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ComplimentContext;
use App\Enum\Role;
use App\Repository\PromptTemplateRepository;

class PromptBuilder
{
    /**
     * Цензор GigaChat стохастически блокирует запросы (finish_reason=blacklist),
     * если во входном промпте встречаются эмодзи — сильнее всего «сезонные»
     * вроде 🌞, и вероятность растёт с их количеством. Поэтому весь
     * динамический контент (имя, заметки, история, оверрайды промптов из БД)
     * вставляется в промпт без эмодзи; на эмодзи в ответах модели это не влияет.
     * Extended_Pictographic покрывает эмодзи-класс целиком, не задевая
     * типографику (→, «», №); остальное — селекторы/связки/кейкапы/флаги.
     */
    private const EMOJI_PATTERN = '/[\p{Extended_Pictographic}\x{FE0F}\x{FE0E}\x{200D}\x{20E3}\x{E0020}-\x{E007F}\x{1F1E6}-\x{1F1FF}]/u';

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
        private PromptTemplateRepository $promptTemplateRepository,
        private float $profileFactsProbability = 0.5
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
     * Действующая персона роли: оверрайд из БД или дефолт. Оверрайд пишет
     * админ как есть — эмодзи из него вычищаются здесь, на чтении.
     */
    public function effectivePersona(Role $role): string
    {
        $persona = $this->promptTemplateRepository->findTexts($role)['persona'] ?? $this->defaultPersona($role);

        return $this->stripEmoji($persona) ?: $this->defaultPersona($role);
    }

    /**
     * Действующее задание роли: оверрайд из БД или дефолт. Чистится как персона.
     */
    public function effectiveTask(Role $role): string
    {
        $task = $this->promptTemplateRepository->findTexts($role)['task'] ?? $this->defaultTask($role);

        return $this->stripEmoji($task) ?: $this->defaultTask($role);
    }

    /**
     * Имя для обращения — только первое слово. У подписчиков Битрикс24 в карточке
     * лежит полное имя (так его отдаёт im.user.get и так он опознаётся в админке),
     * и модель регулярно писала «Алексей Харымов, смотрю на то, как ты...» —
     * в дружеском сообщении от тимлида это звучит как вызов на ковёр.
     */
    private function firstName(string $name): string
    {
        $clean = trim($this->stripEmoji($name));
        $parts = preg_split('/\s+/u', $clean, 2) ?: [];

        return $parts[0] ?? '';
    }

    /** Класть ли факты профиля в промпт этой генерации (см. profile_facts_probability) */
    private function useProfileFacts(): bool
    {
        return mt_rand() / mt_getrandmax() < $this->profileFactsProbability;
    }

    public function buildSystemPrompt(ComplimentContext $context): string
    {
        $persona = $this->effectivePersona($context->role);

        $banned = '«' . implode('», «', self::BANNED_CLICHES) . '»';

        return <<<PROMPT
            Ты — автор коротких тёплых сообщений на русском языке. {$persona}

            Правила:
            - Пиши живым, естественным языком, без пафоса и канцелярита.
            - Если даны факты о человеке — опирайся на ОДИН из них, а не перечисляй всё сразу: конкретика ценнее общих слов.
            - Если фактов не дано — пиши тепло и по существу роли. Не выдумывай подробностей, событий и общих воспоминаний, которых не знаешь.
            - Запрещённые штампы (не используй их и близкие к ним обороты): {$banned}.
            - Не используй кавычки, префиксы и пояснения — в ответе только сам текст сообщения.
            PROMPT;
    }

    public function buildUserPrompt(ComplimentContext $context): string
    {
        $kind = $this->effectiveTask($context->role);

        $prompt = "Напиши {$kind}.";
        $name = $context->name !== null ? $this->firstName($context->name) : null;
        if ($name) {
            $prompt .= " Адресата зовут {$name}. Обращайся по-дружески, короткой формой имени"
                . ' (Алексей — Лёша, Анна — Аня, Виктор — Витя), не полным именем и не по фамилии.'
                . ' Если привычной короткой формы у имени нет — оставь как есть.';
        }

        // Факты даём не каждый раз: с ними в промпте модель цепляется за них
        // всегда, и человек получает бесконечное «как там твоё джиу-джитсу».
        // Мягкая формулировка тут не работает — проверено на дате (94% сообщений
        // «датные» при «можешь обыграть»), помогает только не класть их в промпт
        if ($context->profileNotes !== null && $this->useProfileFacts()) {
            $notes = $this->stripEmoji(trim($context->profileNotes));
            if ($notes !== '') {
                $prompt .= "\n\nФакты о человеке:\n{$notes}";
            }
        }

        // Дату даём только как справку: формулировка «можешь обыграть» приводила
        // к тому, что модель обыгрывала дату в 94% сообщений (анализ прода 2026-07),
        // а без явного запрета на время суток — «вечер/утро» в каждом сообщении
        if ($context->currentDateTime) {
            $prompt .= "\n\nСейчас {$context->currentDateTime}. Это справка, чтобы ты не ошибся со временем года или суток."
                . ' Само сообщение пиши вневременно: НЕ упоминай и не обыгрывай дату, число, день недели,'
                . ' время суток (утро/день/вечер), сезон и погоду — если ниже не назван особый повод.';
        }

        if ($context->occasion) {
            $prompt .= "\nОсобый повод сегодня: {$context->occasion}";
        }

        if ($context->dayFlavor) {
            $prompt .= "\nСегодня можно ненавязчиво обыграть (необязательно, и не начинай с этого сообщение): {$context->dayFlavor}.";
        }

        if ($context->styleInstruction) {
            $prompt .= "\n\nОсобая форма сегодняшнего сообщения: {$context->styleInstruction}";
        } else {
            $prompt .= "\n\nОбъём: не более 2-3 предложений. Можно 1-2 эмодзи (не обязательно).";
        }

        // Дисклеймеры цензора, осевшие в истории до появления детекции, и тексты,
        // пустеющие после чистки эмодзи, в промпт не тащим
        $previous = [];
        foreach ($context->previousCompliments as $text) {
            if (CensorRefusal::looksLike($text)) {
                continue;
            }
            $clean = $this->stripEmoji($text);
            if ($clean !== '') {
                $previous[] = $clean;
            }
        }

        if (!empty($previous)) {
            $list = '';
            foreach ($previous as $i => $text) {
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

    private function stripEmoji(string $text): string
    {
        $stripped = preg_replace(self::EMOJI_PATTERN, '', $text) ?? $text;
        $collapsed = preg_replace('/[ \t]{2,}/', ' ', $stripped) ?? $stripped;

        return trim($collapsed);
    }
}
