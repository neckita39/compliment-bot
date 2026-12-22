<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ComplimentContext;
use App\Entity\Bitrix24ComplimentHistory;
use App\Entity\Bitrix24Subscription;
use App\Entity\ComplimentHistory;
use App\Entity\Subscription;
use App\Enum\Role;
use App\Repository\Bitrix24ComplimentHistoryRepository;
use App\Repository\ComplimentHistoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Единая точка отправки комплиментов: контекст → генерация → доставка →
 * история → вехи. Используется планировщиком, админками и рассылкой.
 */
class ComplimentService
{
    private const TIMEZONE = 'Europe/Moscow';
    private const MILESTONES = [10, 25];
    private const MILESTONE_STEP = 50;

    public function __construct(
        private ComplimentGeneratorInterface $complimentGenerator,
        private TelegramService $telegramService,
        private Bitrix24Service $bitrix24Service,
        private ComplimentHistoryRepository $complimentHistoryRepository,
        private Bitrix24ComplimentHistoryRepository $b24ComplimentHistoryRepository,
        private DayContextProvider $dayContextProvider,
        private StylePicker $stylePicker,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private ?PostcardPicker $postcards = null,
    ) {
    }

    /**
     * Генерирует и отправляет комплимент Telegram-подписчику.
     * Возвращает текст комплимента; бросает исключение, если доставка не удалась.
     */
    public function sendToTelegram(
        Subscription $subscription,
        bool $scheduled = false,
        bool $withPostcard = false,
    ): string {
        $role = Role::tryFrom($subscription->getRole()) ?? Role::Neutral;
        $ordinal = $this->complimentHistoryRepository->countBySubscription($subscription) + 1;

        $day = $this->dayContextProvider->getContext($subscription->getBirthday());
        $compliment = $this->complimentGenerator->generateCompliment(new ComplimentContext(
            name: $subscription->getTelegramFirstName(),
            role: $role,
            previousCompliments: $this->complimentHistoryRepository->findRecentTexts(
                $subscription,
                $subscription->getHistoryContextSize()
            ),
            profileNotes: $subscription->getProfileNotes(),
            currentDateTime: $day->now,
            occasion: $day->occasion,
            dayFlavor: $day->flavor,
            newYearTask: $day->newYearTask,
            styleInstruction: $scheduled ? $this->stylePicker->pick() : null,
            recipientLabel: $this->telegramRecipientLabel($subscription),
        ));

        $message = $role->emoji() . ' ' . TelegramService::escape($compliment) . $this->milestoneSuffix($ordinal);

        $now = $this->now();

        // Отмечаем попытку ДО доставки: максимум одна плановая попытка в день,
        // иначе catch-up ретраил бы неудачную доставку (и генерацию) каждую минуту
        if ($scheduled) {
            $subscription->setLastScheduledDate(new \DateTime($now->format('Y-m-d')));
            $this->entityManager->flush();
        }

        $chatId = $subscription->getTelegramChatId();
        $card = ($scheduled || $withPostcard)
            ? $this->postcards?->reserve('telegram:' . $chatId, $now, $scheduled)
            : null;
        $sent = $card === null
            ? $this->telegramService->sendMessage($chatId, $message)
            : $this->telegramService->sendPostcard($chatId, $message, $card);
        if (!$sent) {
            throw new \RuntimeException(sprintf(
                'Не удалось отправить сообщение в Telegram (chat_id %s)',
                $subscription->getTelegramChatId()
            ));
        }

        $subscription->setLastComplimentAt($now);

        $history = new ComplimentHistory();
        $history->setSubscription($subscription);
        $history->setComplimentText($compliment);
        $history->setSentAt($now);
        $this->entityManager->persist($history);
        $this->entityManager->flush();

        $this->logger->info('Compliment sent', [
            'platform' => 'telegram',
            'chat_id' => $subscription->getTelegramChatId(),
            'scheduled' => $scheduled,
            'ordinal' => $ordinal,
        ]);

        return $compliment;
    }

    /**
     * Генерирует и отправляет комплимент подписчику Битрикс24.
     * Возвращает текст комплимента; бросает исключение, если доставка не удалась.
     */
    public function sendToBitrix24(
        Bitrix24Subscription $subscription,
        bool $scheduled = false,
        bool $withPostcard = false,
    ): string {
        $role = Role::tryFrom($subscription->getRole()) ?? Role::Teammate;
        $ordinal = $this->b24ComplimentHistoryRepository->countBySubscription($subscription) + 1;

        $day = $this->dayContextProvider->getContext($subscription->getBirthday());
        $compliment = $this->complimentGenerator->generateCompliment(new ComplimentContext(
            name: $subscription->getBitrix24UserName(),
            role: $role,
            previousCompliments: $this->b24ComplimentHistoryRepository->findRecentTexts(
                $subscription,
                $subscription->getHistoryContextSize()
            ),
            profileNotes: $subscription->getProfileNotes(),
            currentDateTime: $day->now,
            occasion: $day->occasion,
            dayFlavor: $day->flavor,
            newYearTask: $day->newYearTask,
            styleInstruction: $scheduled ? $this->stylePicker->pick() : null,
            recipientLabel: sprintf(
                'Б24: %s (id %d)',
                $subscription->getBitrix24UserName() ?: 'Без имени',
                $subscription->getBitrix24UserId()
            ),
        ));

        $message = $compliment . $this->milestoneSuffix($ordinal);

        $now = $this->now();

        // См. sendToTelegram: одна плановая попытка в день
        if ($scheduled) {
            $subscription->setLastScheduledDate(new \DateTime($now->format('Y-m-d')));
            $this->entityManager->flush();
        }

        $userId = $subscription->getBitrix24UserId();
        $card = ($scheduled || $withPostcard)
            ? $this->postcards?->reserve('bitrix24:' . $userId, $now, $scheduled)
            : null;
        $sent = $card === null
            ? $this->bitrix24Service->sendMessage($userId, $message)
            : $this->bitrix24Service->sendPostcard($userId, $message, $card);
        if (!$sent) {
            throw new \RuntimeException(sprintf(
                'Не удалось отправить сообщение в Битрикс24 (user_id %d)',
                $subscription->getBitrix24UserId()
            ));
        }

        $subscription->setLastComplimentAt($now);

        $history = new Bitrix24ComplimentHistory();
        $history->setSubscription($subscription);
        $history->setComplimentText($compliment);
        $history->setSentAt($now);
        $this->entityManager->persist($history);
        $this->entityManager->flush();

        $this->logger->info('Compliment sent', [
            'platform' => 'bitrix24',
            'b24_user_id' => $subscription->getBitrix24UserId(),
            'scheduled' => $scheduled,
            'ordinal' => $ordinal,
        ]);

        return $compliment;
    }

    /**
     * Разовый комплимент без подписки (кнопка «Получить комплимент» у неподписанного).
     * Ничего не сохраняет.
     */
    public function sendAdhocToTelegram(string $chatId, ?string $name, Role $role): void
    {
        $day = $this->dayContextProvider->getContext();
        $compliment = $this->complimentGenerator->generateCompliment(new ComplimentContext(
            name: $name,
            role: $role,
            currentDateTime: $day->now,
            occasion: $day->occasion,
            dayFlavor: $day->flavor,
            newYearTask: $day->newYearTask,
            recipientLabel: sprintf('Telegram (без подписки): %s (chat %s)', $name ?: 'Без имени', $chatId),
        ));

        if (!$this->telegramService->sendMessage($chatId, $role->emoji() . ' ' . TelegramService::escape($compliment))) {
            throw new \RuntimeException('Не удалось отправить сообщение в Telegram');
        }
    }

    public function sendCustomTextToTelegram(Subscription $subscription, string $text): void
    {
        if (!$this->telegramService->sendMessage($subscription->getTelegramChatId(), TelegramService::escape($text))) {
            throw new \RuntimeException(sprintf(
                'Не удалось отправить сообщение в Telegram (chat_id %s)',
                $subscription->getTelegramChatId()
            ));
        }
    }

    public function sendCustomTextToBitrix24(Bitrix24Subscription $subscription, string $text): void
    {
        if (!$this->bitrix24Service->sendMessage($subscription->getBitrix24UserId(), $text)) {
            throw new \RuntimeException(sprintf(
                'Не удалось отправить сообщение в Битрикс24 (user_id %d)',
                $subscription->getBitrix24UserId()
            ));
        }
    }

    /**
     * @return array{count: int, days: int, streak: int}
     */
    public function getTelegramStats(Subscription $subscription): array
    {
        $count = $this->complimentHistoryRepository->countBySubscription($subscription);

        $createdAt = $subscription->getCreatedAt();
        $days = $createdAt ? (int) $createdAt->diff($this->now())->format('%a') : 0;

        $dates = $this->complimentHistoryRepository->findRecentSentDates($subscription);
        $streak = $this->computeStreak($dates);

        return ['count' => $count, 'days' => $days, 'streak' => $streak];
    }

    /**
     * Считает текущий стрик: сколько дней подряд (заканчивая сегодня или вчера)
     * человек получал хотя бы одно сообщение.
     *
     * @param string[] $dates уникальные даты 'Y-m-d' по убыванию
     */
    private function computeStreak(array $dates): int
    {
        if (empty($dates)) {
            return 0;
        }

        $cursor = new \DateTimeImmutable('today', new \DateTimeZone(self::TIMEZONE));
        if ($dates[0] !== $cursor->format('Y-m-d')) {
            $cursor = $cursor->modify('-1 day');
            if ($dates[0] !== $cursor->format('Y-m-d')) {
                return 0;
            }
        }

        $streak = 0;
        foreach ($dates as $date) {
            if ($date !== $cursor->format('Y-m-d')) {
                break;
            }
            $streak++;
            $cursor = $cursor->modify('-1 day');
        }

        return $streak;
    }

    private function telegramRecipientLabel(Subscription $subscription): string
    {
        $username = $subscription->getTelegramUsername();

        return sprintf(
            'Telegram: %s%s (chat %s)',
            $subscription->getTelegramFirstName() ?: 'Без имени',
            $username ? " @{$username}" : '',
            $subscription->getTelegramChatId()
        );
    }

    private function milestoneSuffix(int $ordinal): string
    {
        $isMilestone = in_array($ordinal, self::MILESTONES, true)
            || ($ordinal > 0 && $ordinal % self::MILESTONE_STEP === 0);

        return $isMilestone
            ? "\n\n🎉 Кстати, это уже {$ordinal}-е тёплое сообщение для тебя!"
            : '';
    }

    private function now(): \DateTime
    {
        return new \DateTime('now', new \DateTimeZone(self::TIMEZONE));
    }
}
