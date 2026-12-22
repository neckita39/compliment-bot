<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\Postcard;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class Bitrix24Service
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private string $portalUrl,
        private string $webhookUserId,
        private string $webhookToken,
        private string $botId,
        private string $botClientId
    ) {
    }

    public function isConfigured(): bool
    {
        return !empty($this->portalUrl) && !empty($this->webhookUserId) && !empty($this->webhookToken);
    }

    public function getPortalUrl(): string
    {
        return $this->portalUrl;
    }

    public function sendMessage(int $userId, string $message): bool
    {
        return $this->deliver($userId, $message, null);
    }

    public function sendPostcard(int $userId, string $message, Postcard $card): bool
    {
        return $this->deliver($userId, $message, $card);
    }

    private function deliver(int $userId, string $message, ?Postcard $card): bool
    {
        $useBotApi = !empty($this->botId) && !empty($this->botClientId);
        $url = $this->buildUrl($useBotApi ? 'imbot.message.add' : 'im.message.add');
        $body = [
            'DIALOG_ID' => (string) $userId,
            'MESSAGE' => $message . "\n[size=10][i]Отправлено автоматически, но чувства настоящие[/i][/size]",
        ];
        if ($useBotApi) {
            $url .= '?CLIENT_ID=' . urlencode($this->botClientId);
            $body['BOT_ID'] = $this->botId;
        }
        if ($card !== null) {
            $blocks = [['IMAGE' => [['LINK' => $card->url, 'PREVIEW' => $card->url]]]];
            if ($card->sourceUrl !== null) {
                $blocks[] = ['LINK' => ['NAME' => 'Открытка · Datool', 'LINK' => $card->sourceUrl]];
            }
            $body['ATTACH'] = ['BLOCKS' => $blocks];
        }

        try {
            $response = $this->httpClient->request('POST', $url, ['body' => $body]);
            $data = $response->toArray(false);
            if ($card !== null && str_contains(strtoupper((string) ($data['error'] ?? '')), 'ATTACH')) {
                $this->logger->warning('Bitrix24 rejected postcard');
                return $this->sendMessage($userId, $message);
            }
            if (isset($data['error']) || $response->getStatusCode() >= 400 || empty($data['result'])) {
                $this->logger->error('Bitrix24 sendMessage error', [
                    'error' => $data['error'] ?? $response->getStatusCode(),
                    'bot_mode' => $useBotApi,
                ]);
                return false;
            }

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Bitrix24 sendMessage exception', ['error' => $e::class]);
            return false;
        }
    }

    /**
     * Есть ли у пользователя сегодня отсутствие в календаре (отпуск и т.п.).
     * Отпуском считаем только целодневное или многодневное событие: либо с
     * ACCESSIBILITY=absent (так пишет «График отсутствий»), либо с названием,
     * начинающимся с «отпуск»/«vacation». Часовое «нет на месте» (врач, встреча)
     * день не гасит; отклонённые приглашения не считаются.
     * Best-effort и fail-open: при любой ошибке API считаем, что человек
     * на месте — лучше лишнее сообщение, чем молча замолчавший бот.
     */
    public function isAbsentToday(int $userId): bool
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d');

        try {
            $response = $this->httpClient->request('POST', $this->buildUrl('calendar.event.get'), [
                'timeout' => 10,
                'max_duration' => 20,
                'body' => [
                    'type' => 'user',
                    'ownerId' => (string) $userId,
                    'from' => $today,
                    'to' => $today,
                ],
            ]);

            $data = $response->toArray();

            if (isset($data['error'])) {
                $this->logger->warning('Bitrix24 isAbsentToday error, treating as present', [
                    'error' => $data['error'],
                    'error_description' => $data['error_description'] ?? '',
                    'user_id' => $userId,
                ]);
                return false;
            }

            foreach (($data['result'] ?? []) as $event) {
                if ($this->isVacationEvent($event)) {
                    return true;
                }
            }

            return false;
        } catch (\Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface $e) {
            // 4xx (нет scope calendar, битый вебхук) прилетает исключением до
            // разбора тела — вытаскиваем его для диагностики
            $this->logger->warning('Bitrix24 isAbsentToday HTTP error, treating as present', [
                'error' => $e->getMessage(),
                'body' => mb_substr($e->getResponse()->getContent(false), 0, 300),
                'user_id' => $userId,
            ]);
            return false;
        } catch (\Exception $e) {
            $this->logger->warning('Bitrix24 isAbsentToday exception, treating as present', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);
            return false;
        }
    }

    private function isVacationEvent(array $event): bool
    {
        // Отклонённое приглашение — не отсутствие
        if (($event['MEETING_STATUS'] ?? '') === 'N') {
            return false;
        }

        // Только целодневные/многодневные события: часовое «нет на месте»
        // не должно гасить сообщение на весь день
        $isAllDay = ($event['DT_SKIP_TIME'] ?? '') === 'Y';
        $spansDays = substr((string) ($event['DATE_FROM'] ?? ''), 0, 10) !== substr((string) ($event['DATE_TO'] ?? ''), 0, 10);
        if (!$isAllDay && !$spansDays) {
            return false;
        }

        if (($event['ACCESSIBILITY'] ?? '') === 'absent') {
            return true;
        }

        $name = mb_strtolower(trim($event['NAME'] ?? ''));

        return str_starts_with($name, 'отпуск') || str_starts_with($name, 'vacation');
    }

    public function getUserInfo(int $userId): ?array
    {
        try {
            $response = $this->httpClient->request('POST', $this->buildUrl('im.user.get'), [
                'body' => [
                    'ID' => $userId,
                ],
            ]);

            $data = $response->toArray();

            if (isset($data['error'])) {
                $this->logger->error('Bitrix24 getUserInfo error', [
                    'error' => $data['error'],
                    'error_description' => $data['error_description'] ?? '',
                    'user_id' => $userId,
                ]);
                return null;
            }

            $result = $data['result'] ?? null;
            if (!$result) {
                return null;
            }

            return [
                'name' => trim(($result['name'] ?? '') ?: (($result['first_name'] ?? '') . ' ' . ($result['last_name'] ?? ''))),
                'first_name' => $result['first_name'] ?? '',
                'last_name' => $result['last_name'] ?? '',
            ];
        } catch (\Exception $e) {
            $this->logger->error('Bitrix24 getUserInfo exception', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);
            return null;
        }
    }

    private function buildUrl(string $method): string
    {
        $portal = rtrim($this->portalUrl, '/');
        if (!str_starts_with($portal, 'https://') && !str_starts_with($portal, 'http://')) {
            $portal = 'https://' . $portal;
        }

        return "{$portal}/rest/{$this->webhookUserId}/{$this->webhookToken}/{$method}.json";
    }
}
