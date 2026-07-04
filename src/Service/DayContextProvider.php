<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Собирает контекст текущего дня (день недели, сезон, праздники, день рождения)
 * для ненавязчивого обыгрывания в сообщениях.
 */
class DayContextProvider
{
    private const TIMEZONE = 'Europe/Moscow';

    private const HOLIDAYS = [
        '01-01' => 'Новый год',
        '01-07' => 'Рождество',
        '02-14' => 'День всех влюблённых',
        '02-23' => 'День защитника Отечества',
        '03-08' => 'Международный женский день',
        '05-01' => 'Праздник весны и труда',
        '05-09' => 'День Победы',
        '06-12' => 'День России',
        '09-01' => 'День знаний',
        '11-04' => 'День народного единства',
        '12-31' => 'канун Нового года',
    ];

    private const MONTHS = [
        1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля',
        5 => 'мая', 6 => 'июня', 7 => 'июля', 8 => 'августа',
        9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
    ];

    private const WEEKDAYS = [
        1 => 'понедельник', 2 => 'вторник', 3 => 'среда', 4 => 'четверг',
        5 => 'пятница', 6 => 'суббота', 7 => 'воскресенье',
    ];

    public function getContext(?\DateTimeInterface $birthday = null, ?\DateTimeInterface $now = null): string
    {
        $now = $now ?? new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));

        $dayOfWeek = (int) $now->format('N');
        $month = (int) $now->format('n');

        $season = match (true) {
            $month === 12, $month <= 2 => 'зима',
            $month <= 5 => 'весна',
            $month <= 8 => 'лето',
            default => 'осень',
        };

        $parts = [sprintf(
            'сегодня %s, %d %s, на дворе %s',
            self::WEEKDAYS[$dayOfWeek],
            (int) $now->format('j'),
            self::MONTHS[$month],
            $season
        )];

        if ($dayOfWeek === 5) {
            $parts[] = 'впереди выходные';
        } elseif ($dayOfWeek === 1) {
            $parts[] = 'начало новой недели';
        }

        $holiday = self::HOLIDAYS[$now->format('m-d')] ?? null;
        if ($holiday) {
            $parts[] = "праздник — {$holiday}";
        }

        if ($birthday) {
            $birthdayKey = $birthday->format('m-d');
            // Рождённых 29 февраля в невисокосный год поздравляем 28-го
            if ($birthdayKey === '02-29' && !checkdate(2, 29, (int) $now->format('Y'))) {
                $birthdayKey = '02-28';
            }
            if ($birthdayKey === $now->format('m-d')) {
                $parts[] = 'у человека сегодня ДЕНЬ РОЖДЕНИЯ — обязательно тепло поздравь!';
            }
        }

        $context = implode('; ', $parts);

        return str_ends_with($context, '!') ? $context : $context . '.';
    }
}
