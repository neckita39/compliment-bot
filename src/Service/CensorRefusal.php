<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Распознавание отказа/дисклеймера цензора GigaChat: такой текст — не комплимент.
 * Используется и при генерации (GigaChatService), и при сборке промпта
 * (PromptBuilder): дисклеймеры, случайно отправленные до появления детекции,
 * осели в истории сообщений и не должны возвращаться в промпт.
 */
final class CensorRefusal
{
    private const MARKERS = [
        'языковая модель',
        'языковые модели',
        'нейросетевой модел',
        'нейросетевая модель',
        'не обладает собственным мнением',
        'мнение своих разработчиков',
        'обученной на открытых данных',
        'основанные на открытых источниках',
        'временно ограничен',
        'благодарим за понимание',
    ];

    public static function looksLike(string $text): bool
    {
        $lower = mb_strtolower($text);

        foreach (self::MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                return true;
            }
        }

        return false;
    }
}
