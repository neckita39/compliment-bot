<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\Postcard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Одна история для двух каналов. В ней нет имён, текстов и открытых ID. */
final class PostcardPicker
{
    private const SOURCE = 'https://o.datool.ru/cards/';
    private const REPOSITORY = 'https://raw.githubusercontent.com/neckita39/compliment-bot/';
    private const MAX_BYTES = 4_000_000;
    private const RECENT_EDITIONS = 24;

    /** @var array<string,Postcard> Один файл может встречаться под разными именами. */
    private array $local = [];
    private ?string $loadedSeason = null;
    private ?string $checkedEdition = null;

    public function __construct(
        private readonly Connection $db,
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly string $projectDir,
        private readonly bool $enabled = true,
        private readonly bool $datoolEnabled = true,
        private readonly string $baseUrl = '',
    ) {
    }

    public function reserve(string $recipient, \DateTimeInterface $now, bool $scheduled = true): ?Postcard
    {
        if (!$this->enabled) {
            return null;
        }

        try {
            $day = \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone('Europe/Moscow'));
            return $this->pick(hash('sha256', $recipient), $day, $scheduled);
        } catch (\Throwable $e) {
            $this->logger->warning('Postcards unavailable, sending text only', ['error' => $e::class]);
            return null;
        }
    }

    private function pick(string $recipient, \DateTimeImmutable $day, bool $scheduled): ?Postcard
    {
        $date = $day->format('Y-m-d');
        $history = $this->db->fetchAllAssociative(
            'SELECT recipient, digest, scheduled_on, is_scheduled FROM postcard_reservations
             WHERE recipient = ? OR scheduled_on = ?',
            [$recipient, $date]
        );
        $seen = [];
        $personal = 0;
        foreach ($history as $row) {
            if ($row['recipient'] === $recipient) {
                if ($scheduled && $row['is_scheduled'] && $row['scheduled_on'] === $date) {
                    return null;
                }
                ++$personal;
            }
            $seen[$row['digest']] = true;
        }

        $local = $this->originals($day);
        $online = $this->datoolEnabled ? $this->editions($day) : [];
        // Соседним получателям начинаем подбор с разных выпусков. Иначе первые
        // в очереди каждый день разбирают все новые выпуски, а последним нечего дать.
        $today = count($history) - $personal;
        $online = $this->rotate($online, ($personal + 2 * $today) % self::RECENT_EDITIONS);
        // Начинаем со своей подборки, дальше чередуем, пока хватает обоих источников.
        $cards = $personal % 2 === 0 ? $local + $online : $online + $local;
        foreach (array_diff_key($cards, $seen) as $digest => $card) {
            // Два воркера могут прочитать одинаковую историю. Решает уникальный индекс.
            if ($this->db->executeStatement(
                'INSERT INTO postcard_reservations (recipient, digest, scheduled_on, is_scheduled)
                 VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                [$recipient, $digest, $date, $scheduled],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN]
            ) === 1) {
                return $card;
            }
        }
        $this->logger->notice('No unused postcard available, sending text only');
        return null;
    }

    /** @return array<string,Postcard> */
    private function originals(\DateTimeImmutable $day): array
    {
        $md = $day->format('m-d');
        $season = match (true) {
            $md === '12-31', $md <= '01-10' => 'new-year',
            in_array($day->format('n'), ['12', '1', '2'], true) => 'winter',
            default => 'regular',
        };
        if ($season !== $this->loadedSeason) {
            $directory = $this->projectDir . '/public/postcards/';
            $files = glob($directory . '*.jpg') ?: [];
            if ($season !== 'regular') {
                $files = array_merge($files, glob($directory . 'winter/*.jpg') ?: []);
            }
            if ($season === 'new-year') {
                $files = array_merge($files, glob($directory . 'new-year/*.jpg') ?: []);
            }
            $base = rtrim($this->baseUrl, '/');
            if ($base === '') {
                $version = trim((string) @file_get_contents($this->projectDir . '/.release'));
                $rev = preg_match('/^[0-9a-f]{40}$/D', $version) ? $version : 'main';
                $base = self::REPOSITORY . $rev . '/public/postcards';
            }
            $this->local = [];
            foreach ($files as $path) {
                $file = substr($path, strlen($directory));
                if (!preg_match('~^(?:(?:winter|new-year)/)?[a-z0-9_-]+\.jpg$~D', $file)
                    || !is_readable($path) || filesize($path) > self::MAX_BYTES
                    || (@getimagesize($path)[2] ?? null) !== IMAGETYPE_JPEG) {
                    continue;
                }
                $this->local[hash_file('sha256', $path)] = new Postcard($base . '/' . $file, $path);
            }
            $this->loadedSeason = $season;
        }
        // Сдвиг продолжается и при смене года.
        $cards = $this->rotate($this->local, intdiv($day->setTime(12, 0)->getTimestamp(), 86400));
        if ($season === 'new-year') {
            $festive = array_filter($cards, static fn (Postcard $card) => str_contains($card->localPath, '/new-year/'));
            return $festive + $cards;
        }
        return $cards;
    }

    private function rotate(array $cards, int $offset): array
    {
        $offset %= max(1, count($cards));
        return array_slice($cards, $offset) + array_slice($cards, 0, $offset);
    }

    /** @return array<string,Postcard> */
    private function editions(\DateTimeImmutable $day): array
    {
        $date = $day->format('Y-m-d');
        $editions = $this->db->fetchAllKeyValue(
            'SELECT published_on, digest FROM postcard_editions
             WHERE published_on BETWEEN ? AND ? ORDER BY published_on DESC',
            [$day->modify('-60 days')->format('Y-m-d'), $date]
        );
        if (!isset($editions[$date]) && $this->checkedEdition !== $date && (int) $day->format('G') >= 7) {
            $this->checkedEdition = $date;
            $digest = $this->fetchEdition($date);
            if ($digest !== null && $this->db->executeStatement(
                'INSERT INTO postcard_editions (published_on, digest) VALUES (?, ?) ON CONFLICT DO NOTHING',
                [$date, $digest]
            ) === 1) {
                $editions = [$date => $digest] + $editions;
            }
        }
        // Если сайт не отвечает, вчерашние внешние ссылки тоже могут не открыться.
        if (!isset($editions[$date]) && $this->checkedEdition === $date) {
            return [];
        }

        $cards = [];
        foreach ($editions as $published => $digest) {
            if ($published !== $date && DayContextProvider::isHoliday(new \DateTimeImmutable($published))) {
                continue;
            }
            $page = self::SOURCE . $published . '/7/';
            $cards[$digest] = new Postcard($page . 'download/', sourceUrl: $page);
        }
        return $cards;
    }

    private function fetchEdition(string $date): ?string
    {
        try {
            // Общедоступный утренний JPEG. В запрос не попадают данные подписчиков.
            $response = $this->httpClient->request('GET', self::SOURCE . $date . '/7/download/', [
                'max_duration' => 5,
                'max_redirects' => 0,
                'on_progress' => static function (int $received, int $size): void {
                    if (max($received, $size) > self::MAX_BYTES) {
                        throw new \RuntimeException('Oversized postcard');
                    }
                },
            ]);
            if ($response->getStatusCode() === 200) {
                $bytes = $response->getContent();
                if ((@getimagesizefromstring($bytes)[2] ?? null) === IMAGETYPE_JPEG) {
                    return hash('sha256', $bytes);
                }
            }
            $this->logger->warning('Datool did not return a JPEG');
        } catch (\Exception $e) {
            $this->logger->warning('Datool unavailable', ['error' => $e::class]);
        }
        return null;
    }
}
