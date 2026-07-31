<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SendScheduledCompliment;
use App\Repository\Bitrix24SubscriptionRepository;
use App\Repository\SubscriptionRepository;
use App\Service\AdminNotifier;
use App\Service\Bitrix24Service;
use App\Service\ComplimentService;
use App\Service\ScheduleDecider;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class SendScheduledComplimentHandler
{
    public function __construct(
        private SubscriptionRepository $subscriptionRepository,
        private Bitrix24SubscriptionRepository $b24SubscriptionRepository,
        private Bitrix24Service $bitrix24Service,
        private ComplimentService $complimentService,
        private ScheduleDecider $scheduleDecider,
        private AdminNotifier $adminNotifier,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger
    ) {
    }

    public function __invoke(SendScheduledCompliment $message): void
    {
        $now = new \DateTime('now', new \DateTimeZone('Europe/Moscow'));
        $isWeekend = in_array($now->format('N'), ['6', '7'], true);

        $errors = [];
        $errors = array_merge($errors, $this->sendTelegramCompliments($now, $isWeekend));
        $errors = array_merge($errors, $this->sendBitrix24Compliments($now, $isWeekend));

        if (!empty($errors)) {
            $this->adminNotifier->notify(
                "Плановая рассылка: ошибки (" . count($errors) . ")\n" . implode("\n", array_slice($errors, 0, 10)),
                'scheduled_errors'
            );
        }
    }

    /**
     * @return string[] описания ошибок
     */
    private function sendTelegramCompliments(\DateTime $now, bool $isWeekend): array
    {
        $errors = [];
        $successCount = 0;

        foreach ($this->subscriptionRepository->findAllActive() as $subscription) {
            $shouldSend = $this->scheduleDecider->shouldSend(
                $now,
                $isWeekend,
                $subscription->getWeekdayTime(),
                $subscription->getWeekendTime(),
                $subscription->isWeekendEnabled(),
                $subscription->getLastScheduledDate()
            );

            if (!$shouldSend) {
                continue;
            }

            try {
                // ComplimentService сам делает flush после каждого подписчика —
                // падение на N-м не откатит уже доставленные
                $this->complimentService->sendToTelegram($subscription, scheduled: true);
                $successCount++;
            } catch (\Throwable $e) {
                // Закрытый EntityManager внутри процесса не восстановить —
                // прерываем прогон, следующий минутный тик догонит корректно
                if (!$this->entityManager->isOpen()) {
                    throw $e;
                }

                $name = $subscription->getTelegramFirstName() ?: ('chat ' . $subscription->getTelegramChatId());
                $errors[] = "TG {$name}: " . $e->getMessage();
                $this->logger->error('Error sending scheduled compliment', [
                    'platform' => 'telegram',
                    'chat_id' => $subscription->getTelegramChatId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($successCount > 0 || !empty($errors)) {
            $this->logger->info('Telegram scheduled compliments completed', [
                'time' => $now->format('H:i'),
                'success' => $successCount,
                'errors' => count($errors),
            ]);
        }

        return $errors;
    }

    /**
     * @return string[] описания ошибок
     */
    private function sendBitrix24Compliments(\DateTime $now, bool $isWeekend): array
    {
        if (!$this->bitrix24Service->isConfigured()) {
            return [];
        }

        $errors = [];
        $successCount = 0;

        foreach ($this->b24SubscriptionRepository->findAllActive() as $subscription) {
            $shouldSend = $this->scheduleDecider->shouldSend(
                $now,
                $isWeekend,
                $subscription->getWeekdayTime(),
                $subscription->getWeekendTime(),
                $subscription->isWeekendEnabled(),
                $subscription->getLastScheduledDate()
            );

            if (!$shouldSend) {
                continue;
            }

            try {
                // Человеку в отпуске мотивашки не шлём. День помечаем
                // обработанным, иначе каждый минутный тик заново дергал бы
                // календарь весь день
                if ($this->bitrix24Service->isAbsentToday($subscription->getBitrix24UserId())) {
                    $subscription->setLastScheduledDate(new \DateTime($now->format('Y-m-d')));
                    $this->entityManager->flush();
                    $this->logger->info('Skipping scheduled compliment: subscriber is absent (vacation)', [
                        'b24_user_id' => $subscription->getBitrix24UserId(),
                    ]);
                    continue;
                }

                $this->complimentService->sendToBitrix24($subscription, scheduled: true);
                $successCount++;
            } catch (\Throwable $e) {
                if (!$this->entityManager->isOpen()) {
                    throw $e;
                }

                $name = $subscription->getBitrix24UserName() ?: ('id ' . $subscription->getBitrix24UserId());
                $errors[] = "Б24 {$name}: " . $e->getMessage();
                $this->logger->error('Error sending scheduled compliment', [
                    'platform' => 'bitrix24',
                    'b24_user_id' => $subscription->getBitrix24UserId(),
                    'error' => $e->getMessage(),
                ]);
            }

            // Rate limit: ~2 req/sec for Bitrix24
            usleep(500000);
        }

        if ($successCount > 0 || !empty($errors)) {
            $this->logger->info('Bitrix24 scheduled compliments completed', [
                'time' => $now->format('H:i'),
                'success' => $successCount,
                'errors' => count($errors),
            ]);
        }

        return $errors;
    }
}
