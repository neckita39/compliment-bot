<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\DayContext;

/**
 * Собирает контекст текущего дня: точные дату и время (справка для модели),
 * особый повод (праздник, день рождения) и необязательный «колорит дня»
 * (сезон, близость выходных). Колорит попадает в результат лишь с вероятностью
 * $flavorProbability — иначе модель обыгрывает дату в каждом сообщении
 * (на проде это давало 94% «датных» текстов).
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

    // Одна деталь в день, чтобы модель не выбирала один и тот же образ из списка.
    private const NEW_YEAR_DETAILS = [
        '12-21' => 'первый огонёк на ёлке',
        '12-22' => 'запах мандарина, который только что почистили',
        '12-23' => 'шорох бумаги, в которую заворачивают подарок',
        '12-24' => 'крошечное отражение комнаты в ёлочном шаре',
        '12-25' => 'знакомая мелодия из новогоднего фильма',
        '12-26' => 'записка от руки на подарочной бирке',
        '12-27' => 'запах хвои на ладонях',
        '12-28' => 'огни гирлянд в окнах по дороге домой',
        '12-29' => 'секрет, который так и хочется выдать до вручения подарка',
        '12-30' => 'волнение, когда выбираешь, какое желание загадать завтра под бой курантов',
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

    public function __construct(
        private float $flavorProbability = 0.15
    ) {
    }

    public static function isHoliday(\DateTimeInterface $date): bool
    {
        return isset(self::HOLIDAYS[$date->format('m-d')]);
    }

    public function getContext(?\DateTimeInterface $birthday = null, ?\DateTimeInterface $now = null): DayContext
    {
        $now = $now ?? new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));

        $dayOfWeek = (int) $now->format('N');
        $month = (int) $now->format('n');

        $nowLine = sprintf(
            '%s, %d %s %d года, время %s',
            self::WEEKDAYS[$dayOfWeek],
            (int) $now->format('j'),
            self::MONTHS[$month],
            (int) $now->format('Y'),
            $now->format('H:i')
        );

        $newYearTask = $this->newYearTask($now);

        return new DayContext(
            now: $nowLine,
            occasion: $this->occasion($birthday, $now),
            flavor: $newYearTask === null ? $this->rollFlavor($dayOfWeek, $month) : null,
            newYearTask: $newYearTask,
        );
    }

    private function newYearTask(\DateTimeInterface $now): ?string
    {
        $date = $now->format('m-d');
        if (isset(self::NEW_YEAR_DETAILS[$date])) {
            $detail = self::NEW_YEAR_DETAILS[$date];

            return 'Напиши личный комплимент с предвкушением праздника. Новый год ещё впереди, с ним пока не поздравляй.'
                . " Вплети в текст одну новогоднюю деталь — {$detail}."
                . ' Свяжи её с тем, за что ценишь человека. Используй деталь как образ, не выдавай её за реальное событие.';
        }

        // Поздним и догоняющим сообщениям тоже нужно поздравление, но без «доброго утра».
        $hour = (int) $now->format('G');
        $morning = $hour >= 5 && $hour < 12;

        return match ($date) {
            '12-31' => 'Напиши короткую личную открытку ' . ($morning ? 'к последнему утру года.' : 'в канун Нового года.')
                . ' Поблагодари человека за то, что рядом с ним становится легче или радостнее, и объясни почему.'
                . ' Пожелай одной маленькой радости на новогоднюю ночь. Заверши словами «С наступающим!»',
            '01-01' => 'Новый год уже наступил. Начни поздравление словами «С Новым годом!»'
                . ($morning ? ' Передай настроение первого утра года, когда можно никуда не спешить.' : '')
                . ' Свяжи одну сильную сторону человека с личным пожеланием на год.'
                . ' Опиши радостный момент, который легко представить, без списка пожеланий.',
            default => null,
        };
    }

    private function occasion(?\DateTimeInterface $birthday, \DateTimeInterface $now): ?string
    {
        $parts = [];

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

        return $parts === [] ? null : implode('; ', $parts);
    }

    private function rollFlavor(int $dayOfWeek, int $month): ?string
    {
        if (mt_rand() / mt_getrandmax() >= $this->flavorProbability) {
            return null;
        }

        $season = match (true) {
            $month === 12, $month <= 2 => 'на дворе зима',
            $month <= 5 => 'на дворе весна',
            $month <= 8 => 'на дворе лето',
            default => 'на дворе осень',
        };

        $parts = [$season];
        if ($dayOfWeek === 5) {
            $parts[] = 'впереди выходные';
        } elseif ($dayOfWeek === 1) {
            $parts[] = 'начало новой недели';
        }

        return implode('; ', $parts);
    }
}
