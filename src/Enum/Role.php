<?php

declare(strict_types=1);

namespace App\Enum;

enum Role: string
{
    case Neutral = 'neutral';
    case Wife = 'wife';
    case Sister = 'sister';
    case Teammate = 'teammate';
    case Drive = 'drive';

    public function label(): string
    {
        return match ($this) {
            self::Neutral => '🌟 Нейтральная',
            self::Wife => '💝 Жена',
            self::Sister => '✨ Сестра',
            self::Teammate => '🤝 Тиммейт',
            self::Drive => '🔥 Драйв',
        };
    }

    public function emoji(): string
    {
        return match ($this) {
            self::Neutral => '🌟',
            self::Wife => '💝',
            self::Sister => '✨',
            self::Teammate => '🤝',
            self::Drive => '🔥',
        };
    }
}
