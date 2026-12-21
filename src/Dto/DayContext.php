<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Контекст текущего дня, разобранный по назначению в промпте:
 * - now — справка «который сейчас час/число» (всегда в промпте, упоминать запрещено);
 * - occasion — особый повод (праздник, день рождения), можно обыгрывать;
 * - newYearTask — обязательное задание на предновогодние дни и Новый год;
 * - flavor — необязательный колорит (сезон, «впереди выходные»), попадает
 *   в промпт лишь изредка, иначе модель обыгрывает дату в каждом сообщении.
 */
final class DayContext
{
    public function __construct(
        public readonly string $now,
        public readonly ?string $occasion = null,
        public readonly ?string $flavor = null,
        public readonly ?string $newYearTask = null,
    ) {
    }
}
