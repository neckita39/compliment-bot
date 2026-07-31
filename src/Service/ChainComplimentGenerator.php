<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ComplimentContext;
use Psr\Log\LoggerInterface;

/**
 * Цепочка фоллбэков: DeepSeek → GigaChat → заготовленное сообщение.
 * Каждому настроенному провайдеру даётся по две попытки; ненастроенные
 * (например, DEEPSEEK_API_KEY ещё не задан) пропускаются молча.
 * Никогда не бросает исключений — подписчик в худшем случае получает заготовку.
 */
class ChainComplimentGenerator implements ComplimentGeneratorInterface
{
    private const ATTEMPTS_PER_PROVIDER = 2;
    private const RETRY_DELAY_MICROSECONDS = 1_000_000;

    public function __construct(
        private DeepSeekService $deepSeekService,
        private GigaChatService $gigaChatService,
        private FallbackComplimentProvider $fallbackProvider,
        private AdminNotifier $adminNotifier,
        private LoggerInterface $logger
    ) {
    }

    public function generateCompliment(ComplimentContext $context): string
    {
        $providers = [
            'DeepSeek' => $this->deepSeekService,
            'GigaChat' => $this->gigaChatService,
        ];

        $recipient = $context->recipientLabel ?? 'неизвестен';
        /** @var array<string, \Throwable> $errors последняя ошибка каждого провайдера */
        $errors = [];
        /** @var string[] $exhausted провайдеры, исчерпавшие все попытки */
        $exhausted = [];

        foreach ($providers as $name => $provider) {
            if (!$provider->isConfigured()) {
                continue;
            }

            for ($attempt = 1; $attempt <= self::ATTEMPTS_PER_PROVIDER; $attempt++) {
                try {
                    $compliment = $provider->generateCompliment($context);

                    // Предыдущий движок упал, этот спас. Причина деградации
                    // почти всегда общая для всех получателей (outage, мёртвый
                    // ключ), поэтому троттлим глобально по упавшим провайдерам —
                    // иначе рассылка на N получателей даёт залп из N алертов
                    if ($exhausted !== []) {
                        $this->adminNotifier->notify(
                            implode(', ', $exhausted) . " недоступен, ушло через {$name}.\n"
                            . "Получатель: {$recipient}\n"
                            . "Роль: {$context->role->label()}\n"
                            . $this->errorDetails($errors, $exhausted),
                            'ai_degraded:' . implode(',', $exhausted)
                        );
                    }

                    return $compliment;
                } catch (\Throwable $e) {
                    $errors[$name] = $e;
                    $this->logger->warning('AI generation attempt failed', [
                        'provider' => $name,
                        'attempt' => $attempt,
                        'error' => $e->getMessage(),
                    ]);

                    if ($attempt < self::ATTEMPTS_PER_PROVIDER) {
                        usleep(self::RETRY_DELAY_MICROSECONDS);
                    }
                }
            }

            $exhausted[] = $name;
        }

        $this->logger->error('All AI generation attempts failed, using fallback compliment', [
            'role' => $context->role->value,
            'recipient' => $recipient,
            'failedProviders' => $exhausted,
        ]);

        // Троттлим по получателю, а не глобально: отказ цензора по одному
        // подписчику не должен скрывать отказ по другому
        $this->adminNotifier->notify(
            ($exhausted !== [] ? implode(', ', $exhausted) : 'Ни один AI-провайдер не настроен')
            . " — ушла заготовка.\n"
            . "Получатель: {$recipient}\n"
            . "Роль: {$context->role->label()}\n"
            . ($exhausted !== [] ? $this->errorDetails($errors, $exhausted) : 'Ошибка: нет настроенных провайдеров'),
            'ai_down:' . $recipient
        );

        return $this->fallbackProvider->getFallback($context->role);
    }

    /**
     * Детали ошибок только по исчерпавшим попытки провайдерам — ошибка чужого
     * провайдера в алерте уводит диагностику не туда.
     *
     * @param array<string, \Throwable> $errors
     * @param string[] $exhausted
     */
    private function errorDetails(array $errors, array $exhausted): string
    {
        $lines = [];
        foreach ($exhausted as $name) {
            if (isset($errors[$name])) {
                $lines[] = "Ошибка {$name}: " . mb_substr($errors[$name]->getMessage(), 0, 300);
            }
        }

        return implode("\n", $lines);
    }
}
