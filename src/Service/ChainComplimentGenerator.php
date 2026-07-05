<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ComplimentContext;
use Psr\Log\LoggerInterface;

/**
 * Цепочка фоллбэков: GigaChat (с одним повтором) → заготовленное сообщение.
 * Никогда не бросает исключений — подписчик в худшем случае получает заготовку.
 */
class ChainComplimentGenerator implements ComplimentGeneratorInterface
{
    private const ATTEMPTS = 2;
    private const RETRY_DELAY_MICROSECONDS = 1_000_000;

    public function __construct(
        private GigaChatService $gigaChatService,
        private FallbackComplimentProvider $fallbackProvider,
        private AdminNotifier $adminNotifier,
        private LoggerInterface $logger
    ) {
    }

    public function generateCompliment(ComplimentContext $context): string
    {
        $lastError = null;

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                return $this->gigaChatService->generateCompliment($context);
            } catch (\Throwable $e) {
                $lastError = $e;
                $this->logger->warning('GigaChat generation attempt failed', [
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);

                if ($attempt < self::ATTEMPTS) {
                    usleep(self::RETRY_DELAY_MICROSECONDS);
                }
            }
        }

        $this->logger->error('All AI generation attempts failed, using fallback compliment', [
            'role' => $context->role->value,
            'recipient' => $context->recipientLabel,
            'error' => $lastError?->getMessage(),
        ]);

        $recipient = $context->recipientLabel ?? 'неизвестен';

        // Троттлим по получателю, а не глобально: отказ цензора по одному
        // подписчику не должен скрывать отказ по другому
        $this->adminNotifier->notify(
            "GigaChat недоступен, ушла заготовка.\n"
            . "Получатель: {$recipient}\n"
            . "Роль: {$context->role->label()}\n"
            . 'Ошибка: ' . mb_substr($lastError?->getMessage() ?? 'unknown', 0, 500),
            'gigachat_down:' . $recipient
        );

        return $this->fallbackProvider->getFallback($context->role);
    }
}
