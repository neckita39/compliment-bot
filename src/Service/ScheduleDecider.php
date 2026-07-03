<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Решает, пора ли слать плановое сообщение подписчику.
 *
 * Вместо строгого совпадения минут («now == 10:25») действует правило
 * «время наступило И сегодня по расписанию ещё не отправляли»:
 * это даёт идемпотентность (максимум одна плановая отправка в день)
 * и догоняющую отправку в пределах дня после простоя воркера.
 */
class ScheduleDecider
{
    public function shouldSend(
        \DateTimeInterface $now,
        bool $isWeekend,
        ?\DateTimeInterface $weekdayTime,
        ?\DateTimeInterface $weekendTime,
        bool $weekendEnabled,
        ?\DateTimeInterface $lastScheduledDate
    ): bool {
        if ($isWeekend && !$weekendEnabled) {
            return false;
        }

        $targetTime = $isWeekend ? $weekendTime : $weekdayTime;
        if ($targetTime === null) {
            return false;
        }

        // Строки 'H:i' с ведущими нулями сравниваются лексикографически корректно
        if ($now->format('H:i') < $targetTime->format('H:i')) {
            return false;
        }

        if ($lastScheduledDate !== null && $lastScheduledDate->format('Y-m-d') === $now->format('Y-m-d')) {
            return false;
        }

        return true;
    }
}
