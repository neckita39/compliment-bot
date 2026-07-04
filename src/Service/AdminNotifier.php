<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;

/**
 * Отправляет алерты администратору в Telegram вместо того,
 * чтобы показывать внутренние ошибки подписчикам.
 */
class AdminNotifier
{
    private const THROTTLE_SECONDS = 600;

    /** @var array<string, int> */
    private array $lastNotifiedAt = [];

    public function __construct(
        private TelegramService $telegramService,
        private LoggerInterface $logger,
        private string $adminChatId = ''
    ) {
    }

    public function notify(string $message, ?string $throttleKey = null): void
    {
        if ($throttleKey !== null) {
            $now = time();
            if (isset($this->lastNotifiedAt[$throttleKey])
                && ($now - $this->lastNotifiedAt[$throttleKey]) < self::THROTTLE_SECONDS) {
                return;
            }
            $this->lastNotifiedAt[$throttleKey] = $now;
        }

        if ($this->adminChatId === '') {
            $this->logger->warning('Admin alert skipped: ADMIN_CHAT_ID is not set', ['message' => $message]);
            return;
        }

        // Сообщения об ошибках могут содержать '<'/'&' (HTML-тела ответов API) —
        // экранируем и укладываемся в лимит Telegram
        $text = '🚨 ' . mb_substr(TelegramService::escape($message), 0, 4000);

        if (!$this->telegramService->sendMessage($this->adminChatId, $text)) {
            $this->logger->error('Admin alert delivery failed', ['message' => $message]);
        }
    }
}
