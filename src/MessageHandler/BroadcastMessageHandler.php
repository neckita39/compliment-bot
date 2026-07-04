<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BroadcastMessage;
use App\Repository\Bitrix24SubscriptionRepository;
use App\Repository\SubscriptionRepository;
use App\Service\ComplimentService;
use App\Service\TelegramService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Массовая рассылка всем активным подписчикам платформы.
 * Выполняется в воркере очереди (транспорт broadcast, без ретраев),
 * по завершении шлёт отчёт инициатору-админу.
 */
#[AsMessageHandler]
class BroadcastMessageHandler
{
    private const TELEGRAM_DELAY_MICROSECONDS = 100_000;
    private const BITRIX24_DELAY_MICROSECONDS = 500_000;

    public function __construct(
        private SubscriptionRepository $subscriptionRepository,
        private Bitrix24SubscriptionRepository $b24SubscriptionRepository,
        private ComplimentService $complimentService,
        private TelegramService $telegramService,
        private LoggerInterface $logger
    ) {
    }

    public function __invoke(BroadcastMessage $message): void
    {
        $this->logger->info('Broadcast started', [
            'platform' => $message->platform,
            'mode' => $message->mode,
        ]);

        [$success, $total, $errors] = $message->platform === BroadcastMessage::PLATFORM_TELEGRAM
            ? $this->broadcastTelegram($message)
            : $this->broadcastBitrix24($message);

        $platformLabel = $message->platform === BroadcastMessage::PLATFORM_TELEGRAM ? 'Telegram' : 'Битрикс24';
        $modeLabel = $message->mode === BroadcastMessage::MODE_AI ? 'AI-комплименты' : 'свой текст';

        $report = "📢 Рассылка {$platformLabel} ({$modeLabel}) завершена: {$success}/{$total} доставлено.";
        if (!empty($errors)) {
            $errorLines = array_map([TelegramService::class, 'escape'], array_slice($errors, 0, 10));
            $report .= "\n\n❌ Ошибки:\n" . implode("\n", $errorLines);
            if (count($errors) > 10) {
                $report .= "\n… и ещё " . (count($errors) - 10);
            }
        }

        // Лимит Telegram на длину сообщения — 4096 символов
        $report = mb_substr($report, 0, 4000);

        if (!$this->telegramService->sendMessage($message->adminChatId, $report)) {
            $this->logger->error('Broadcast report delivery to admin failed', [
                'admin_chat_id' => $message->adminChatId,
            ]);
        }

        $this->logger->info('Broadcast completed', [
            'platform' => $message->platform,
            'mode' => $message->mode,
            'success' => $success,
            'total' => $total,
        ]);
    }

    /**
     * @return array{0: int, 1: int, 2: string[]}
     */
    private function broadcastTelegram(BroadcastMessage $message): array
    {
        $subscriptions = $this->subscriptionRepository->findAllActive();
        $success = 0;
        $errors = [];

        foreach ($subscriptions as $subscription) {
            try {
                if ($message->mode === BroadcastMessage::MODE_AI) {
                    $this->complimentService->sendToTelegram($subscription);
                } else {
                    $this->complimentService->sendCustomTextToTelegram($subscription, (string) $message->text);
                }
                $success++;
            } catch (\Throwable $e) {
                $name = $subscription->getTelegramFirstName() ?: ('chat ' . $subscription->getTelegramChatId());
                $errors[] = "{$name}: " . $e->getMessage();
                $this->logger->error('Broadcast delivery failed', [
                    'platform' => 'telegram',
                    'chat_id' => $subscription->getTelegramChatId(),
                    'error' => $e->getMessage(),
                ]);
            }

            usleep(self::TELEGRAM_DELAY_MICROSECONDS);
        }

        return [$success, count($subscriptions), $errors];
    }

    /**
     * @return array{0: int, 1: int, 2: string[]}
     */
    private function broadcastBitrix24(BroadcastMessage $message): array
    {
        $subscriptions = $this->b24SubscriptionRepository->findAllActive();
        $success = 0;
        $errors = [];

        foreach ($subscriptions as $subscription) {
            try {
                if ($message->mode === BroadcastMessage::MODE_AI) {
                    $this->complimentService->sendToBitrix24($subscription);
                } else {
                    $this->complimentService->sendCustomTextToBitrix24($subscription, (string) $message->text);
                }
                $success++;
            } catch (\Throwable $e) {
                $name = $subscription->getBitrix24UserName() ?: ('id ' . $subscription->getBitrix24UserId());
                $errors[] = "{$name}: " . $e->getMessage();
                $this->logger->error('Broadcast delivery failed', [
                    'platform' => 'bitrix24',
                    'b24_user_id' => $subscription->getBitrix24UserId(),
                    'error' => $e->getMessage(),
                ]);
            }

            // Rate limit: ~2 req/sec for Bitrix24
            usleep(self::BITRIX24_DELAY_MICROSECONDS);
        }

        return [$success, count($subscriptions), $errors];
    }
}
