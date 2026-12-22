<?php

declare(strict_types=1);

namespace App\Command;

use App\Dto\ComplimentContext;
use App\Entity\Bitrix24Subscription;
use App\Entity\PromptTemplate;
use App\Entity\Subscription;
use App\Enum\Role;
use App\Message\BroadcastMessage;
use App\Repository\Bitrix24ComplimentHistoryRepository;
use App\Repository\Bitrix24SubscriptionRepository;
use App\Repository\ComplimentHistoryRepository;
use App\Repository\PromptTemplateRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Bitrix24Service;
use App\Service\ComplimentService;
use App\Service\DayContextProvider;
use App\Service\DeepSeekService;
use App\Service\GigaChatService;
use App\Service\PromptBuilder;
use App\Service\TelegramService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:bot:polling',
    description: 'Start Telegram bot long polling',
)]
class BotPollingCommand extends Command
{
    private array $pendingAction = [];

    /** @var array<string, array{id: int, platform: string, mode: string, text: ?string}> */
    private array $pendingBroadcast = [];

    /** @var array<string, true> чатам из этого списка reply-клавиатура админа уже отправлена */
    private array $adminKeyboardInstalled = [];

    private int $broadcastSeq = 0;

    public function __construct(
        private TelegramService $telegramService,
        private ComplimentService $complimentService,
        private SubscriptionRepository $subscriptionRepository,
        private ComplimentHistoryRepository $complimentHistoryRepository,
        private Bitrix24SubscriptionRepository $b24SubscriptionRepository,
        private Bitrix24ComplimentHistoryRepository $b24ComplimentHistoryRepository,
        private Bitrix24Service $bitrix24Service,
        private PromptTemplateRepository $promptTemplateRepository,
        private PromptBuilder $promptBuilder,
        private DeepSeekService $deepSeekService,
        private GigaChatService $gigaChatService,
        private DayContextProvider $dayContextProvider,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private string $adminUsername = ''
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Compliment Bot - Long Polling Started');
        $io->info('Press Ctrl+C to stop');

        $offset = 0;

        while (true) {
            try {
                $updates = $this->telegramService->getUpdates($offset);

                foreach ($updates as $update) {
                    try {
                        $this->processUpdate($update, $io);
                    } catch (\Throwable $e) {
                        $this->logger->error('Update processing error', [
                            'update_id' => $update['update_id'] ?? null,
                            'error' => $e->getMessage(),
                        ]);
                    } finally {
                        // Сдвигаем offset независимо от результата —
                        // «ядовитый» update не должен зациклить бота
                        $offset = $update['update_id'] + 1;
                    }

                    if (!$this->entityManager->isOpen()) {
                        $this->logger->critical('EntityManager closed, restarting process');
                        $io->error('EntityManager closed, exiting for supervisor restart');
                        return Command::FAILURE;
                    }
                }

                // Small delay to avoid hammering the API
                usleep(100000); // 0.1 second
            } catch (\Exception $e) {
                $this->logger->error('Polling error', ['error' => $e->getMessage()]);
                $io->error('Error: ' . $e->getMessage());

                // Закрытый EntityManager не восстановить внутри процесса:
                // выходим с ошибкой, Supervisor перезапустит бота чистым
                if (!$this->entityManager->isOpen()) {
                    $this->logger->critical('EntityManager closed, restarting process');
                    $io->error('EntityManager closed, exiting for supervisor restart');
                    return Command::FAILURE;
                }

                sleep(5); // Wait 5 seconds before retry
            }
        }

        return Command::SUCCESS;
    }

    private function processUpdate(array $update, SymfonyStyle $io): void
    {
        // Handle callback queries (button presses)
        if (isset($update['callback_query'])) {
            $this->handleCallbackQuery($update['callback_query'], $io);
            return;
        }

        // Handle regular messages
        if (isset($update['message'])) {
            $this->handleMessage($update['message'], $io);
            return;
        }
    }

    private function isAdmin(array $from): bool
    {
        if (empty($this->adminUsername)) {
            return false;
        }
        $username = $from['username'] ?? '';
        return strcasecmp($username, $this->adminUsername) === 0;
    }

    private function handleMessage(array $message, SymfonyStyle $io): void
    {
        $chatId = (string) $message['chat']['id'];
        $text = $message['text'] ?? '';

        $io->writeln(sprintf(
            '[%s] Message from %s: %s',
            date('H:i:s'),
            $message['from']['first_name'] ?? 'Unknown',
            $text
        ));

        // Команды и кнопка админ-клавиатуры имеют приоритет над ожиданием
        // текстового ввода: «/admin» не должен сохраниться как заметки профиля
        if (str_starts_with($text, '/') || $text === TelegramService::ADMIN_BUTTON) {
            unset($this->pendingAction[$chatId]);
        }

        // Handle pending actions (text input from admin)
        if (isset($this->pendingAction[$chatId]) && $this->isAdmin($message['from'] ?? [])) {
            $this->handlePendingAction($chatId, $text);
            return;
        }

        if ($text === '/start') {
            $this->handleStartCommand($chatId, $message);
        } elseif ($text === '/admin' || $text === TelegramService::ADMIN_BUTTON) {
            if ($this->isAdmin($message['from'] ?? [])) {
                $this->ensureAdminKeyboard($chatId);
                $this->handleAdminHome($chatId, null);
            }
        }
    }

    /**
     * Закрепляет кнопку админки под полем ввода. Отдельным сообщением: у сообщения
     * бывает либо inline-, либо reply-клавиатура, а панель и меню живут на inline.
     * Флаг в памяти — чтобы не слать это на каждый вход в админку; после рестарта
     * процесса клавиатура ставится заново одним сообщением (как и $pendingAction).
     */
    private function ensureAdminKeyboard(string $chatId): void
    {
        if (isset($this->adminKeyboardInstalled[$chatId])) {
            return;
        }

        $this->adminKeyboardInstalled[$chatId] = true;
        $this->telegramService->sendMessage(
            $chatId,
            'Кнопка админки — под полем ввода.',
            $this->telegramService->getAdminReplyKeyboard()
        );
    }

    private function handleCallbackQuery(array $callbackQuery, SymfonyStyle $io): void
    {
        $chatId = (string) $callbackQuery['message']['chat']['id'];
        $data = $callbackQuery['data'] ?? '';
        $callbackQueryId = $callbackQuery['id'];
        $messageId = $callbackQuery['message']['message_id'] ?? null;

        $io->writeln(sprintf(
            '[%s] Callback from %s: %s',
            date('H:i:s'),
            $callbackQuery['from']['first_name'] ?? 'Unknown',
            $data
        ));

        // Заглушка (номер страницы в пейджере): просто гасим «часики» на кнопке
        if ($data === 'noop') {
            $this->telegramService->answerCallbackQuery($callbackQueryId);
            return;
        }

        if (str_starts_with($data, 'admin_') || str_starts_with($data, 'b24_')) {
            if (!$this->isAdmin($callbackQuery['from'] ?? [])) {
                $this->telegramService->answerCallbackQuery($callbackQueryId, 'Нет доступа');
                return;
            }
            // Clear pending action on any button press
            unset($this->pendingAction[$chatId]);
            $this->telegramService->answerCallbackQuery($callbackQueryId);
            if (str_starts_with($data, 'admin_')) {
                $this->handleAdminCallback($chatId, $data, $messageId);
            } else {
                $this->handleB24Callback($chatId, $data, $messageId);
            }
            return;
        }

        if (str_starts_with($data, 'role_')) {
            $this->handleRoleSelect($chatId, substr($data, 5), $callbackQueryId);
            return;
        }

        match ($data) {
            'subscribe' => $this->handleSubscribe($chatId, $callbackQuery, $callbackQueryId),
            'unsubscribe' => $this->handleUnsubscribe($chatId, $callbackQueryId),
            'compliment' => $this->handleComplimentNow($chatId, $callbackQuery, $callbackQueryId),
            'choose_role' => $this->handleChooseRole($chatId, $callbackQueryId),
            'toggle_weekend' => $this->handleToggleWeekend($chatId, $callbackQueryId),
            'my_stats' => $this->handleMyStats($chatId, $callbackQueryId),
            default => null,
        };
    }

    private function handleStartCommand(string $chatId, array $message): void
    {
        $firstName = TelegramService::escape($message['from']['first_name'] ?? 'друг');

        $welcomeText = <<<TEXT
Привет, {$firstName}! 👋

Я бот, который будет радовать тебя тёплыми словами каждый день! 💌

✨ Каждый день в установленное время ты получишь приятное сообщение — комплимент, поддержку или мотивацию!

Используй кнопки ниже для управления подпиской.
TEXT;

        $subscription = $this->subscriptionRepository->findOneByChatId($chatId);
        $weekendEnabled = $subscription?->isWeekendEnabled();

        $keyboard = $this->telegramService->getMainMenuKeyboard($weekendEnabled);

        if ($this->isAdmin($message['from'] ?? [])) {
            $keyboard['inline_keyboard'][] = [['text' => '🔧 Панель админа', 'callback_data' => 'admin_home']];
        }

        $this->telegramService->sendMessage(
            $chatId,
            $welcomeText,
            $keyboard
        );

        if ($this->isAdmin($message['from'] ?? [])) {
            $this->ensureAdminKeyboard($chatId);
        }
    }

    private function handleSubscribe(string $chatId, array $callbackQuery, string $callbackQueryId): void
    {
        $user = $callbackQuery['from'];

        // Check if already subscribed
        $subscription = $this->subscriptionRepository->findOneByChatId($chatId);

        if ($subscription && $subscription->isActive()) {
            $this->telegramService->answerCallbackQuery(
                $callbackQueryId,
                'Ты уже подписан! 💝'
            );
            return;
        }

        // Create or reactivate subscription
        if (!$subscription) {
            $subscription = new Subscription();
            $subscription->setTelegramChatId($chatId);
            $subscription->setTelegramUsername($user['username'] ?? null);
            $subscription->setTelegramFirstName($user['first_name'] ?? null);
        } else {
            $subscription->setIsActive(true);
            // Плановый отсчёт с завтрашнего дня, иначе catch-up пришлёт
            // «плановый» комплимент сразу после реактивации
            $subscription->setLastScheduledDate($this->todayMoscow());
        }

        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        $this->telegramService->answerCallbackQuery(
            $callbackQueryId,
            'Отлично! Теперь ты будешь получать приятные сообщения! 💌'
        );

        $this->telegramService->sendMessage(
            $chatId,
            "✅ Подписка активирована!\n\nБуду радовать тебя каждый день! 💕"
        );
    }

    private function handleUnsubscribe(string $chatId, string $callbackQueryId): void
    {
        $subscription = $this->subscriptionRepository->findOneByChatId($chatId);

        if (!$subscription || !$subscription->isActive()) {
            $this->telegramService->answerCallbackQuery(
                $callbackQueryId,
                'Ты и так не подписан.'
            );
            return;
        }

        $subscription->setIsActive(false);
        $this->entityManager->flush();

        $this->telegramService->answerCallbackQuery(
            $callbackQueryId,
            'Подписка отменена 😢'
        );

        $this->telegramService->sendMessage(
            $chatId,
            "❌ Подписка отменена.\n\nБуду скучать! Возвращайся, когда захочешь! 💔"
        );
    }

    private function handleComplimentNow(string $chatId, array $callbackQuery, string $callbackQueryId): void
    {
        $this->telegramService->answerCallbackQuery($callbackQueryId);

        $subscription = $this->subscriptionRepository->findOneByChatId($chatId);

        try {
            if ($subscription) {
                $this->complimentService->sendToTelegram($subscription);
            } else {
                $firstName = $callbackQuery['from']['first_name'] ?? null;
                $this->complimentService->sendAdhocToTelegram($chatId, $firstName, Role::Neutral);
            }
        } catch (\Throwable $e) {
            // Генерация не бросает исключений (есть фоллбэк) — сюда попадает
            // только неудачная доставка в этот же чат, слать туда ошибку смысла нет
            $this->logger->error('Compliment-now failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }

    private function handleMyStats(string $chatId, string $callbackQueryId): void
    {
        $subscription = $this->subscriptionRepository->findOneByChatId($chatId);

        if (!$subscription) {
            $this->telegramService->answerCallbackQuery($callbackQueryId, 'Сначала подпишись! 💝');
            return;
        }

        $this->telegramService->answerCallbackQuery($callbackQueryId);

        $stats = $this->complimentService->getTelegramStats($subscription);
        $since = $subscription->getCreatedAt()?->format('d.m.Y') ?? '—';

        $streakLine = $stats['streak'] >= 2
            ? "🔥 Стрик: {$stats['streak']} дн. подряд\n"
            : '';

        $this->telegramService->sendMessage(
            $chatId,
            "📊 Твоя статистика:\n\n"
            . "💌 Получено сообщений: {$stats['count']}\n"
            . "📅 Вместе с ботом: {$stats['days']} дн. (с {$since})\n"
            . $streakLine
        );
    }

    private function handleChooseRole(string $chatId, string $callbackQueryId): void
    {
        $this->telegramService->answerCallbackQuery($callbackQueryId);

        $subscription = $this->subscriptionRepository->findOneByChatId($chatId);
        $currentRole = $subscription?->getRole();

        $this->telegramService->sendMessage(
            $chatId,
            "🎭 Выбери роль для сообщений:",
            $this->telegramService->getRoleKeyboard($currentRole)
        );
    }

    private function handleToggleWeekend(string $chatId, string $callbackQueryId): void
    {
        $subscription = $this->subscriptionRepository->findOneByChatId($chatId);

        if (!$subscription) {
            $this->telegramService->answerCallbackQuery(
                $callbackQueryId,
                'Сначала подпишись! 💝'
            );
            return;
        }

        $subscription->setWeekendEnabled(!$subscription->isWeekendEnabled());
        $this->entityManager->flush();

        $status = $subscription->isWeekendEnabled() ? 'включены' : 'отключены';
        $this->telegramService->answerCallbackQuery(
            $callbackQueryId,
            "Выходные {$status}!"
        );

        $statusEmoji = $subscription->isWeekendEnabled() ? '✅' : '❌';
        $this->telegramService->sendMessage(
            $chatId,
            "{$statusEmoji} Комплименты по выходным {$status}.",
            $this->telegramService->getMainMenuKeyboard($subscription->isWeekendEnabled())
        );
    }

    private function handleRoleSelect(string $chatId, string $roleValue, string $callbackQueryId): void
    {
        $role = Role::tryFrom($roleValue);
        if (!$role) {
            $this->telegramService->answerCallbackQuery($callbackQueryId, 'Неизвестная роль');
            return;
        }

        $subscription = $this->subscriptionRepository->findOneByChatId($chatId);
        if (!$subscription) {
            $this->telegramService->answerCallbackQuery(
                $callbackQueryId,
                'Сначала подпишись! 💝'
            );
            return;
        }

        $subscription->setRole($role->value);
        $this->entityManager->flush();

        $this->telegramService->answerCallbackQuery(
            $callbackQueryId,
            "Роль изменена: {$role->label()}"
        );

        $this->telegramService->sendMessage(
            $chatId,
            "✅ Роль изменена на {$role->label()}\n\nТеперь сообщения будут в этом стиле!"
        );
    }

    // ─── Pending action handler ────────────────────────────────

    private function handlePendingAction(string $chatId, string $text): void
    {
        $action = $this->pendingAction[$chatId];
        unset($this->pendingAction[$chatId]);

        if ($action === 'b24_add') {
            $this->handleB24AddUser($chatId, $text);
            return;
        }

        // Prompt override input
        if (preg_match('/^set_prompt_([a-z]+)_(persona|task)$/', $action, $m)) {
            $role = Role::tryFrom($m[1]);
            if ($role) {
                $this->handlePromptInput($chatId, $role, $m[2], $text);
            }
            return;
        }

        // Broadcast text input
        if (preg_match('/^bc_text_(tg|b24)$/', $action, $m)) {
            $platform = $m[1] === 'tg' ? BroadcastMessage::PLATFORM_TELEGRAM : BroadcastMessage::PLATFORM_BITRIX24;
            $this->handleBroadcastTextInput($chatId, $platform, $text);
            return;
        }

        // Time setting for TG subscribers
        if (preg_match('/^set_(weekday|weekend)_time_(\d+)$/', $action, $m)) {
            $this->handleSetTimeInput($chatId, (int) $m[2], $m[1], $text, 'telegram');
            return;
        }

        // Time setting for B24 subscribers
        if (preg_match('/^b24_set_(weekday|weekend)_time_(\d+)$/', $action, $m)) {
            $this->handleSetTimeInput($chatId, (int) $m[2], $m[1], $text, 'bitrix24');
            return;
        }

        // Profile notes
        if (preg_match('/^set_profile_notes_(\d+)$/', $action, $m)) {
            $this->handleProfileNotesInput($chatId, (int) $m[1], $text, 'telegram');
            return;
        }

        if (preg_match('/^b24_set_profile_notes_(\d+)$/', $action, $m)) {
            $this->handleProfileNotesInput($chatId, (int) $m[1], $text, 'bitrix24');
            return;
        }

        // Birthday
        if (preg_match('/^set_birthday_(\d+)$/', $action, $m)) {
            $this->handleBirthdayInput($chatId, (int) $m[1], $text, 'telegram');
            return;
        }

        if (preg_match('/^b24_set_birthday_(\d+)$/', $action, $m)) {
            $this->handleBirthdayInput($chatId, (int) $m[1], $text, 'bitrix24');
            return;
        }
    }

    private function handleProfileNotesInput(string $chatId, int $subscriptionId, string $text, string $platform): void
    {
        $notes = trim($text) === '-' ? null : trim($text);

        if ($platform === 'bitrix24') {
            $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        } else {
            $subscription = $this->subscriptionRepository->find($subscriptionId);
        }

        if (!$subscription) {
            return;
        }

        $subscription->setProfileNotes($notes);
        $this->entityManager->flush();

        if ($platform === 'bitrix24') {
            $this->handleB24Profile($chatId, $subscriptionId, null);
        } else {
            $this->handleAdminProfile($chatId, $subscriptionId, null);
        }
    }

    private function handleBirthdayInput(string $chatId, int $subscriptionId, string $text, string $platform): void
    {
        $text = trim($text);
        $prefix = $platform === 'bitrix24' ? 'b24_' : '';

        if ($text === '-') {
            $birthday = null;
        } else {
            if (!preg_match('/^(\d{1,2})\.(\d{1,2})(?:\.(\d{4}))?$/', $text, $m)) {
                $this->telegramService->sendMessage($chatId, "❌ Неверный формат. Введите дату как ДД.ММ или ДД.ММ.ГГГГ (или «-», чтобы очистить).");
                $this->pendingAction[$chatId] = "{$prefix}set_birthday_{$subscriptionId}";
                return;
            }

            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = isset($m[3]) ? (int) $m[3] : 2000;

            if (!checkdate($month, $day, $year)) {
                $this->telegramService->sendMessage($chatId, "❌ Такой даты не существует. Попробуйте ещё раз.");
                $this->pendingAction[$chatId] = "{$prefix}set_birthday_{$subscriptionId}";
                return;
            }

            $birthday = new \DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
        }

        if ($platform === 'bitrix24') {
            $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        } else {
            $subscription = $this->subscriptionRepository->find($subscriptionId);
        }

        if (!$subscription) {
            return;
        }

        $subscription->setBirthday($birthday);
        $this->entityManager->flush();

        if ($platform === 'bitrix24') {
            $this->handleB24Profile($chatId, $subscriptionId, null);
        } else {
            $this->handleAdminProfile($chatId, $subscriptionId, null);
        }
    }

    private function handleB24AddUser(string $chatId, string $text): void
    {
        $userId = (int) trim($text);
        if ($userId <= 0) {
            $this->telegramService->sendMessage($chatId, "❌ Введите числовой ID пользователя.");
            return;
        }

        if (!$this->bitrix24Service->isConfigured()) {
            $this->telegramService->sendMessage($chatId, "❌ Битрикс24 не настроен. Заполните BITRIX24_* в .env");
            return;
        }

        // Check if already exists
        $existing = $this->b24SubscriptionRepository->findByBitrix24UserId($userId);
        if ($existing) {
            $existingName = TelegramService::escape($existing->getBitrix24UserName() ?? '');
            $this->telegramService->sendMessage(
                $chatId,
                "⚠️ Пользователь уже добавлен: {$existingName} ({$userId})",
                ['inline_keyboard' => [[['text' => '◀️ Главное меню', 'callback_data' => 'admin_home']]]]
            );
            return;
        }

        $userInfo = $this->bitrix24Service->getUserInfo($userId);

        $subscription = new Bitrix24Subscription();
        $subscription->setBitrix24UserId($userId);
        $subscription->setPortalUrl($this->bitrix24Service->getPortalUrl());

        if ($userInfo) {
            $subscription->setBitrix24UserName($userInfo['name'] ?: null);
        }

        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        $name = TelegramService::escape($subscription->getBitrix24UserName() ?: 'ID ' . $userId);
        $portal = TelegramService::escape($subscription->getPortalUrl() ?? '');
        $this->telegramService->sendMessage(
            $chatId,
            "✅ Добавлен: {$name} ({$userId}/{$portal})",
            ['inline_keyboard' => [[['text' => '◀️ Главное меню', 'callback_data' => 'admin_home']]]]
        );
    }

    private function handleSetTimeInput(string $chatId, int $subscriptionId, string $type, string $text, string $platform): void
    {
        $text = trim($text);

        if (!preg_match('/^\d{1,2}:\d{2}$/', $text)) {
            $this->telegramService->sendMessage($chatId, "❌ Неверный формат. Введите время в формате HH:MM");
            // Re-set pending action for retry
            $prefix = $platform === 'bitrix24' ? 'b24_set_' : 'set_';
            $this->pendingAction[$chatId] = "{$prefix}{$type}_time_{$subscriptionId}";
            return;
        }

        $dateTime = \DateTime::createFromFormat('H:i', $text);
        if (!$dateTime) {
            $this->telegramService->sendMessage($chatId, "❌ Неверный формат. Введите время в формате HH:MM");
            $prefix = $platform === 'bitrix24' ? 'b24_set_' : 'set_';
            $this->pendingAction[$chatId] = "{$prefix}{$type}_time_{$subscriptionId}";
            return;
        }

        if ($platform === 'bitrix24') {
            $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
            if (!$subscription) {
                return;
            }

            if ($type === 'weekday') {
                $subscription->setWeekdayTime($dateTime);
            } else {
                $subscription->setWeekendTime($dateTime);
            }
            $this->entityManager->flush();

            $this->handleB24SubscriberDetail($chatId, $subscriptionId, null);
        } else {
            $subscription = $this->subscriptionRepository->find($subscriptionId);
            if (!$subscription) {
                return;
            }

            if ($type === 'weekday') {
                $subscription->setWeekdayTime($dateTime);
            } else {
                $subscription->setWeekendTime($dateTime);
            }
            $this->entityManager->flush();

            $this->handleAdminSubscriberDetail($chatId, $subscriptionId, null);
        }
    }

    // ─── Admin handlers ────────────────────────────────────────

    private function handleAdminHome(string $chatId, ?int $messageId): void
    {
        $tgCount = count($this->subscriptionRepository->findBy([], ['id' => 'ASC']));
        $b24Count = count($this->b24SubscriptionRepository->findBy([], ['id' => 'ASC']));

        $text = "🔧 Панель управления";
        $keyboard = $this->telegramService->getAdminHomeKeyboard($tgCount, $b24Count);

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function handleAdminCallback(string $chatId, string $data, ?int $messageId): void
    {
        if ($data === 'admin_home') {
            unset($this->pendingBroadcast[$chatId]);
            $this->handleAdminHome($chatId, $messageId);
            return;
        }

        if ($data === 'admin_list') {
            $this->handleAdminList($chatId, 0, $messageId);
            return;
        }

        if (preg_match('/^admin_page_(\d+)$/', $data, $m)) {
            $this->handleAdminList($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^admin_sub_(\d+)$/', $data, $m)) {
            $this->handleAdminSubscriberDetail($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^admin_toggle_(\d+)$/', $data, $m)) {
            $this->handleAdminToggle($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^admin_send_(\d+)$/', $data, $m)) {
            $this->handleAdminSendCompliment($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^admin_hist_(\d+)_(\d+)$/', $data, $m)) {
            $this->handleAdminHistory($chatId, (int) $m[1], (int) $m[2], $messageId);
            return;
        }

        if (preg_match('/^admin_hist_(\d+)$/', $data, $m)) {
            $this->handleAdminHistory($chatId, (int) $m[1], 0, $messageId);
            return;
        }

        if (preg_match('/^admin_chwdt_(\d+)$/', $data, $m)) {
            $this->handleAdminTimePrompt($chatId, (int) $m[1], 'weekday', $messageId);
            return;
        }

        if (preg_match('/^admin_chwet_(\d+)$/', $data, $m)) {
            $this->handleAdminTimePrompt($chatId, (int) $m[1], 'weekend', $messageId);
            return;
        }

        if (preg_match('/^admin_prof_(\d+)$/', $data, $m)) {
            $this->handleAdminProfile($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^admin_pnotes_(\d+)$/', $data, $m)) {
            $this->handleProfileNotesPrompt($chatId, (int) $m[1], $messageId, 'telegram');
            return;
        }

        if (preg_match('/^admin_pbday_(\d+)$/', $data, $m)) {
            $this->handleBirthdayPrompt($chatId, (int) $m[1], $messageId, 'telegram');
            return;
        }

        // ─── Prompts ───
        if ($data === 'admin_prompts') {
            $this->handlePromptsMenu($chatId, $messageId);
            return;
        }

        if (preg_match('/^admin_pre_([a-z]+)_(persona|task)$/', $data, $m)) {
            $role = Role::tryFrom($m[1]);
            if ($role) {
                $this->handlePromptEditPrompt($chatId, $role, $m[2], $messageId);
            }
            return;
        }

        if (preg_match('/^admin_prr_([a-z]+)$/', $data, $m)) {
            $role = Role::tryFrom($m[1]);
            if ($role) {
                $this->handlePromptReset($chatId, $role, $messageId);
            }
            return;
        }

        if (preg_match('/^admin_prt_([a-z]+)(?:_(ds|gc))?$/', $data, $m)) {
            $role = Role::tryFrom($m[1]);
            if ($role) {
                $this->handlePromptTest($chatId, $role, $messageId, $m[2] ?? null);
            }
            return;
        }

        if (preg_match('/^admin_pr_([a-z]+)$/', $data, $m)) {
            $role = Role::tryFrom($m[1]);
            if ($role) {
                $this->handlePromptCard($chatId, $role, $messageId);
            }
            return;
        }

        // ─── Broadcast ───
        if ($data === 'admin_bc') {
            unset($this->pendingBroadcast[$chatId]);
            $this->handleBroadcastMenu($chatId, $messageId);
            return;
        }

        if (preg_match('/^admin_bc_p_(tg|b24)$/', $data, $m)) {
            $this->handleBroadcastModeMenu($chatId, $m[1], $messageId);
            return;
        }

        if (preg_match('/^admin_bc_m_(tg|b24)_(text|ai)$/', $data, $m)) {
            $this->handleBroadcastModeSelected($chatId, $m[1], $m[2], $messageId);
            return;
        }

        if (preg_match('/^admin_bc_go_(\d+)$/', $data, $m)) {
            $this->handleBroadcastGo($chatId, (int) $m[1], $messageId);
            return;
        }
    }

    // ─── Prompt handlers ───────────────────────────────────────

    private function handlePromptsMenu(string $chatId, ?int $messageId): void
    {
        $buttons = [];
        foreach (Role::cases() as $role) {
            $texts = $this->promptTemplateRepository->findTexts($role);
            $marker = ($texts['persona'] !== null || $texts['task'] !== null) ? ' ✏️' : '';
            $buttons[] = [['text' => $role->label() . $marker, 'callback_data' => 'admin_pr_' . $role->value]];
        }
        $buttons[] = [['text' => '◀️ Главное меню', 'callback_data' => 'admin_home']];

        $text = "🧠 Промпты ролей\n\n"
            . "✏️ — промпт изменён (не дефолтный).\n"
            . "Правки применяются сразу ко всем отправкам, деплой не нужен.";

        $this->editOrSend($chatId, $messageId, $text, ['inline_keyboard' => $buttons]);
    }

    private function handlePromptCard(string $chatId, Role $role, ?int $messageId): void
    {
        $texts = $this->promptTemplateRepository->findTexts($role);
        $personaMark = $texts['persona'] !== null ? '✏️ изменена' : 'по умолчанию';
        $taskMark = $texts['task'] !== null ? '✏️ изменено' : 'по умолчанию';
        $persona = TelegramService::escape($this->promptBuilder->effectivePersona($role));
        $task = TelegramService::escape($this->promptBuilder->effectiveTask($role));

        $text = "🧠 {$role->label()}\n\n"
            . "Персона — {$personaMark}:\n{$persona}\n\n"
            . "Задание — {$taskMark}:\n«Напиши {$task}.»";

        // Промпт общий для обоих движков, а цензор — только у GigaChat,
        // поэтому даём протестировать каждый настроенный движок отдельно
        $testButtons = [];
        if ($this->deepSeekService->isConfigured()) {
            $testButtons[] = ['text' => '🧪 Тест DeepSeek', 'callback_data' => "admin_prt_{$role->value}_ds"];
        }
        if ($this->gigaChatService->isConfigured()) {
            $testButtons[] = ['text' => '🧪 Тест GigaChat', 'callback_data' => "admin_prt_{$role->value}_gc"];
        }

        $rows = [
            [
                ['text' => '✏️ Персона', 'callback_data' => "admin_pre_{$role->value}_persona"],
                ['text' => '✏️ Задание', 'callback_data' => "admin_pre_{$role->value}_task"],
            ],
        ];
        if ($testButtons !== []) {
            $rows[] = $testButtons;
        }
        $rows[] = [['text' => '↩️ Сбросить к дефолту', 'callback_data' => 'admin_prr_' . $role->value]];
        $rows[] = [['text' => '◀️ Назад', 'callback_data' => 'admin_prompts']];

        $keyboard = ['inline_keyboard' => $rows];

        $this->editOrSend($chatId, $messageId, $text, $keyboard);
    }

    private function handlePromptEditPrompt(string $chatId, Role $role, string $field, ?int $messageId): void
    {
        $this->pendingAction[$chatId] = "set_prompt_{$role->value}_{$field}";

        if ($field === 'persona') {
            $text = "✏️ Введите новую персону для роли {$role->label()}.\n"
                . "Это system-промпт: кто пишет и в каком тоне.\n\n"
                . 'Дефолт: ' . TelegramService::escape($this->promptBuilder->defaultPersona($role));
        } else {
            $text = "✏️ Введите новое задание для роли {$role->label()}.\n"
                . "Это продолжение фразы «Напиши …» в user-промпте.\n\n"
                . 'Дефолт: ' . TelegramService::escape($this->promptBuilder->defaultTask($role));
        }
        $text .= "\n\nОтправьте «-», чтобы вернуть дефолт.";

        $this->editOrSend(
            $chatId,
            $messageId,
            $text,
            ['inline_keyboard' => [[['text' => '◀️ Отмена', 'callback_data' => 'admin_pr_' . $role->value]]]]
        );
    }

    private function handlePromptInput(string $chatId, Role $role, string $field, string $text): void
    {
        $value = trim($text) === '-' ? null : trim($text);
        if ($value === '') {
            $this->telegramService->sendMessage($chatId, '❌ Пустой текст. Введите промпт или «-», чтобы вернуть дефолт.');
            $this->pendingAction[$chatId] = "set_prompt_{$role->value}_{$field}";
            return;
        }

        // Иначе карточка промпта не влезет в лимит сообщения Telegram (4096)
        if ($value !== null && mb_strlen($value) > 1000) {
            $this->telegramService->sendMessage($chatId, '❌ Слишком длинно (больше 1000 символов). Сократите текст.');
            $this->pendingAction[$chatId] = "set_prompt_{$role->value}_{$field}";
            return;
        }

        $template = $this->promptTemplateRepository->findOneByRole($role) ?? new PromptTemplate($role->value);

        if ($field === 'persona') {
            $template->setPersona($value);
        } else {
            $template->setTask($value);
        }

        // Строка без оверрайдов не нужна — эквивалентна дефолтам
        if ($template->isEmpty()) {
            if ($template->getId() !== null) {
                $this->entityManager->remove($template);
            }
        } else {
            $this->entityManager->persist($template);
        }
        $this->entityManager->flush();

        $this->handlePromptCard($chatId, $role, null);
    }

    private function handlePromptReset(string $chatId, Role $role, ?int $messageId): void
    {
        $template = $this->promptTemplateRepository->findOneByRole($role);
        if ($template) {
            $this->entityManager->remove($template);
            $this->entityManager->flush();
        }

        $this->handlePromptCard($chatId, $role, $messageId);
    }

    private function handlePromptTest(string $chatId, Role $role, ?int $messageId, ?string $engineCode = null): void
    {
        // Нарочно мимо фоллбэк-цепочки: админу нужен сырой ответ конкретного
        // движка (или отказ цензора), а не тихая подстановка заготовки
        $provider = match ($engineCode) {
            'ds' => $this->deepSeekService,
            'gc' => $this->gigaChatService,
            default => $this->deepSeekService->isConfigured() ? $this->deepSeekService : $this->gigaChatService,
        };
        $engine = $provider instanceof DeepSeekService ? 'DeepSeek' : 'GigaChat';

        $this->editOrSend($chatId, $messageId, "⏳ Генерирую тест ({$engine}) для роли {$role->label()}…");

        $backKeyboard = ['inline_keyboard' => [[['text' => '◀️ К промпту', 'callback_data' => 'admin_pr_' . $role->value]]]];

        try {
            $day = $this->dayContextProvider->getContext();
            $compliment = $provider->generateCompliment(new ComplimentContext(
                name: null,
                role: $role,
                currentDateTime: $day->now,
                occasion: $day->occasion,
                dayFlavor: $day->flavor,
                newYearTask: $day->newYearTask,
            ));
            $this->telegramService->sendMessage(
                $chatId,
                "✅ {$engine} ответил:\n\n" . TelegramService::escape($compliment),
                $backKeyboard
            );
        } catch (\Throwable $e) {
            $this->telegramService->sendMessage(
                $chatId,
                "❌ Генерация не удалась:\n" . TelegramService::escape(mb_substr($e->getMessage(), 0, 900)),
                $backKeyboard
            );
        }
    }

    // ─── Broadcast handlers ────────────────────────────────────

    private function handleBroadcastMenu(string $chatId, ?int $messageId): void
    {
        $tgCount = count($this->subscriptionRepository->findAllActive());
        $b24Count = count($this->b24SubscriptionRepository->findAllActive());

        $text = "📢 Массовая рассылка\n\nВыберите платформу:";
        $keyboard = ['inline_keyboard' => [
            [['text' => "📱 Telegram ({$tgCount} активных)", 'callback_data' => 'admin_bc_p_tg']],
            [['text' => "💼 Битрикс24 ({$b24Count} активных)", 'callback_data' => 'admin_bc_p_b24']],
            [['text' => '◀️ Главное меню', 'callback_data' => 'admin_home']],
        ]];

        $this->editOrSend($chatId, $messageId, $text, $keyboard);
    }

    private function handleBroadcastModeMenu(string $chatId, string $platform, ?int $messageId): void
    {
        $platformLabel = $platform === 'tg' ? 'Telegram' : 'Битрикс24';

        $text = "📢 Рассылка → {$platformLabel}\n\nЧто отправляем?";
        $keyboard = ['inline_keyboard' => [
            [['text' => '✍️ Свой текст', 'callback_data' => "admin_bc_m_{$platform}_text"]],
            [['text' => '🤖 AI-комплимент каждому', 'callback_data' => "admin_bc_m_{$platform}_ai"]],
            [['text' => '◀️ Назад', 'callback_data' => 'admin_bc']],
        ]];

        $this->editOrSend($chatId, $messageId, $text, $keyboard);
    }

    private function handleBroadcastModeSelected(string $chatId, string $platform, string $mode, ?int $messageId): void
    {
        if ($mode === 'text') {
            $this->pendingAction[$chatId] = "bc_text_{$platform}";
            $platformLabel = $platform === 'tg' ? 'Telegram' : 'Битрикс24';

            $this->editOrSend(
                $chatId,
                $messageId,
                "✍️ Введите текст рассылки для {$platformLabel} (уйдёт всем активным подписчикам как есть):",
                ['inline_keyboard' => [[['text' => '◀️ Отмена', 'callback_data' => 'admin_bc']]]]
            );
            return;
        }

        $this->pendingBroadcast[$chatId] = [
            'id' => ++$this->broadcastSeq,
            'platform' => $platform === 'tg' ? BroadcastMessage::PLATFORM_TELEGRAM : BroadcastMessage::PLATFORM_BITRIX24,
            'mode' => BroadcastMessage::MODE_AI,
            'text' => null,
        ];

        $this->showBroadcastConfirmation($chatId, $messageId);
    }

    private function handleBroadcastTextInput(string $chatId, string $platform, string $text): void
    {
        $text = trim($text);
        if ($text === '') {
            $this->telegramService->sendMessage($chatId, "❌ Пустой текст. Начните заново: /admin → Рассылка.");
            return;
        }

        $this->pendingBroadcast[$chatId] = [
            'id' => ++$this->broadcastSeq,
            'platform' => $platform,
            'mode' => BroadcastMessage::MODE_TEXT,
            'text' => $text,
        ];

        $this->showBroadcastConfirmation($chatId, null);
    }

    private function showBroadcastConfirmation(string $chatId, ?int $messageId): void
    {
        $draft = $this->pendingBroadcast[$chatId] ?? null;
        if (!$draft) {
            return;
        }

        $isTelegram = $draft['platform'] === BroadcastMessage::PLATFORM_TELEGRAM;
        $platformLabel = $isTelegram ? 'Telegram' : 'Битрикс24';
        $count = $isTelegram
            ? count($this->subscriptionRepository->findAllActive())
            : count($this->b24SubscriptionRepository->findAllActive());

        if ($draft['mode'] === BroadcastMessage::MODE_AI) {
            $what = 'Каждому будет сгенерирован персональный AI-комплимент (с учётом его роли, профиля и истории).';
        } else {
            // Экран подтверждения уходит с parse_mode=HTML — экранируем пользовательский текст
            $preview = htmlspecialchars(mb_substr($draft['text'], 0, 1000), ENT_QUOTES, 'UTF-8');
            $what = "Текст:\n———\n{$preview}\n———";
        }

        $text = "📢 Подтверждение рассылки\n\n"
            . "Платформа: {$platformLabel}\n"
            . "Получателей: {$count} (активные)\n\n"
            . $what;

        $keyboard = ['inline_keyboard' => [
            [['text' => "✅ Отправить ({$count})", 'callback_data' => 'admin_bc_go_' . $draft['id']]],
            [['text' => '◀️ Отмена', 'callback_data' => 'admin_bc']],
        ]];

        $this->editOrSend($chatId, $messageId, $text, $keyboard);
    }

    private function handleBroadcastGo(string $chatId, int $draftId, ?int $messageId): void
    {
        $draft = $this->pendingBroadcast[$chatId] ?? null;

        // Сверяем id: кнопка «Отправить» на устаревшем сообщении-подтверждении
        // не должна запускать другой (текущий) черновик
        if (!$draft || $draft['id'] !== $draftId) {
            $this->editOrSend(
                $chatId,
                $messageId,
                "⚠️ Этот черновик рассылки устарел (возможно, бот перезапускался или готовится другая рассылка). Начните заново.",
                ['inline_keyboard' => [[['text' => '📢 К рассылке', 'callback_data' => 'admin_bc']]]]
            );
            return;
        }

        unset($this->pendingBroadcast[$chatId]);

        $this->bus->dispatch(new BroadcastMessage(
            platform: $draft['platform'],
            mode: $draft['mode'],
            text: $draft['text'],
            adminChatId: $chatId,
        ));

        $this->logger->info('Broadcast dispatched', ['platform' => $draft['platform'], 'mode' => $draft['mode']]);

        $this->editOrSend(
            $chatId,
            $messageId,
            "🚀 Рассылка запущена! Отчёт о доставке придёт сюда, когда всё разойдётся.",
            ['inline_keyboard' => [[['text' => '◀️ Главное меню', 'callback_data' => 'admin_home']]]]
        );
    }

    // ─── Profile handlers ──────────────────────────────────────

    private function handleAdminProfile(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->subscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $name = TelegramService::escape($subscription->getTelegramFirstName() ?: 'Без имени');
        $notes = TelegramService::escape($subscription->getProfileNotes() ?: '—');
        $birthday = $subscription->getBirthday()?->format('d.m') ?? '—';

        $text = "👤 Профиль: {$name}\n\n"
            . "🎂 День рождения: {$birthday}\n\n"
            . "📝 Заметки (интересы, профессия, стиль — их видит AI):\n{$notes}";

        $keyboard = ['inline_keyboard' => [
            [['text' => '✏️ Заметки', 'callback_data' => 'admin_pnotes_' . $subscriptionId]],
            [['text' => '🎂 День рождения', 'callback_data' => 'admin_pbday_' . $subscriptionId]],
            [['text' => '◀️ Назад', 'callback_data' => 'admin_sub_' . $subscriptionId]],
        ]];

        $this->editOrSend($chatId, $messageId, $text, $keyboard);
    }

    private function handleB24Profile(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $name = TelegramService::escape($subscription->getBitrix24UserName() ?: 'Без имени');
        $notes = TelegramService::escape($subscription->getProfileNotes() ?: '—');
        $birthday = $subscription->getBirthday()?->format('d.m') ?? '—';
        $role = Role::tryFrom($subscription->getRole());
        $roleLabel = $role ? $role->label() : TelegramService::escape($subscription->getRole());

        $text = "👤 Профиль: {$name} (Б24)\n\n"
            . "🎭 Роль: {$roleLabel}\n"
            . "🎂 День рождения: {$birthday}\n\n"
            . "📝 Заметки (интересы, профессия, стиль — их видит AI):\n{$notes}";

        $keyboard = ['inline_keyboard' => [
            [['text' => '✏️ Заметки', 'callback_data' => 'b24_pnotes_' . $subscriptionId]],
            [['text' => '🎂 День рождения', 'callback_data' => 'b24_pbday_' . $subscriptionId]],
            [['text' => '🎭 Роль', 'callback_data' => 'b24_prole_' . $subscriptionId]],
            [['text' => '◀️ Назад', 'callback_data' => 'b24_sub_' . $subscriptionId]],
        ]];

        $this->editOrSend($chatId, $messageId, $text, $keyboard);
    }

    private function handleProfileNotesPrompt(string $chatId, int $subscriptionId, ?int $messageId, string $platform): void
    {
        $isB24 = $platform === 'bitrix24';
        $this->pendingAction[$chatId] = ($isB24 ? 'b24_' : '') . "set_profile_notes_{$subscriptionId}";
        $backData = ($isB24 ? 'b24_prof_' : 'admin_prof_') . $subscriptionId;

        $this->editOrSend(
            $chatId,
            $messageId,
            "📝 Введите заметки о человеке: интересы, профессия, что любит, стиль общения.\n"
            . "AI будет опираться на эти факты.\n\nОтправьте «-», чтобы очистить.",
            ['inline_keyboard' => [[['text' => '◀️ Отмена', 'callback_data' => $backData]]]]
        );
    }

    private function handleBirthdayPrompt(string $chatId, int $subscriptionId, ?int $messageId, string $platform): void
    {
        $isB24 = $platform === 'bitrix24';
        $this->pendingAction[$chatId] = ($isB24 ? 'b24_' : '') . "set_birthday_{$subscriptionId}";
        $backData = ($isB24 ? 'b24_prof_' : 'admin_prof_') . $subscriptionId;

        $this->editOrSend(
            $chatId,
            $messageId,
            "🎂 Введите день рождения в формате ДД.ММ или ДД.ММ.ГГГГ.\nОтправьте «-», чтобы очистить.",
            ['inline_keyboard' => [[['text' => '◀️ Отмена', 'callback_data' => $backData]]]]
        );
    }

    private function editOrSend(string $chatId, ?int $messageId, string $text, ?array $keyboard = null): void
    {
        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function todayMoscow(): \DateTime
    {
        return new \DateTime('today', new \DateTimeZone('Europe/Moscow'));
    }

    private function handleAdminList(string $chatId, int $page, ?int $messageId): void
    {
        $subscriptions = $this->subscriptionRepository->findBy([], ['id' => 'ASC']);
        $total = count($subscriptions);
        $active = count(array_filter($subscriptions, fn ($s) => $s->isActive()));

        $text = "🔧 Админка › 📱 Telegram\n\nПодписчиков: {$total} (активных {$active})";
        $keyboard = $this->telegramService->getAdminListKeyboard($subscriptions, $page);

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function handleAdminSubscriberDetail(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->subscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $name = TelegramService::escape($subscription->getTelegramFirstName() ?: 'Без имени');
        $username = $subscription->getTelegramUsername() ? ' (@' . TelegramService::escape($subscription->getTelegramUsername()) . ')' : '';
        $status = $subscription->isActive() ? '✅ Активна' : '❌ Неактивна';
        $role = Role::tryFrom($subscription->getRole());
        $roleLabel = $role ? $role->label() : $subscription->getRole();
        $weekdayTime = $subscription->getWeekdayTime()?->format('H:i') ?? '—';
        $weekendTime = $subscription->getWeekendTime()?->format('H:i') ?? '—';
        $lastCompliment = $subscription->getLastComplimentAt()?->format('d.m.Y') ?? 'нет';

        $text = <<<TEXT
👤 {$name}{$username}
Статус: {$status}
Роль: {$roleLabel}
Будни: {$weekdayTime} (МСК) | Выходные: {$weekendTime} (МСК)
Последний комплимент: {$lastCompliment}
TEXT;

        $keyboard = $this->telegramService->getAdminSubscriberKeyboard($subscriptionId, $subscription->isActive());

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function handleAdminToggle(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->subscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $subscription->setIsActive(!$subscription->isActive());
        if ($subscription->isActive()) {
            $subscription->setLastScheduledDate($this->todayMoscow());
        }
        $this->entityManager->flush();

        $this->handleAdminSubscriberDetail($chatId, $subscriptionId, $messageId);
    }

    private function handleAdminSendCompliment(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->subscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $backKeyboard = ['inline_keyboard' => [[['text' => '◀️ Назад', 'callback_data' => 'admin_sub_' . $subscriptionId]]]];

        try {
            $compliment = TelegramService::escape($this->complimentService->sendToTelegram($subscription, withPostcard: true));

            $emoji = Role::tryFrom($subscription->getRole())?->emoji() ?? '💬';
            $name = TelegramService::escape($subscription->getTelegramFirstName() ?: 'подписчику');
            $this->editOrSend(
                $chatId,
                $messageId,
                "✅ Комплимент отправлен {$name}!\n\n{$emoji} {$compliment}",
                $backKeyboard
            );
        } catch (\Throwable $e) {
            $this->logger->error('Admin send compliment failed', ['error' => $e->getMessage()]);
            $this->editOrSend($chatId, $messageId, "❌ Ошибка отправки: " . TelegramService::escape($e->getMessage()), $backKeyboard);
        }
    }

    private function handleAdminHistory(string $chatId, int $subscriptionId, int $offset, ?int $messageId): void
    {
        $subscription = $this->subscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $limit = 5;
        $total = $this->complimentHistoryRepository->countBySubscription($subscription);
        $entries = $this->complimentHistoryRepository->findPaginated($subscription, $offset, $limit);
        $name = TelegramService::escape($subscription->getTelegramFirstName() ?: 'Без имени');

        $text = "📜 История: {$name} ({$total} комплиментов)\n";

        if (empty($entries)) {
            $text .= "\nИстория пуста.";
        } else {
            foreach ($entries as $entry) {
                $date = $entry->getSentAt()?->format('d.m.Y H:i') ?? '—';
                $snippet = mb_substr($entry->getComplimentText(), 0, 100);
                if (mb_strlen($entry->getComplimentText()) > 100) {
                    $snippet .= '...';
                }
                $snippet = TelegramService::escape($snippet);
                $text .= "\n📅 {$date}\n{$snippet}\n";
            }
        }

        $hasMore = ($offset + $limit) < $total;
        $keyboard = $this->telegramService->getAdminHistoryKeyboard($subscriptionId, $offset + $limit, $hasMore);

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function handleAdminTimePrompt(string $chatId, int $subscriptionId, string $type, ?int $messageId): void
    {
        $subscription = $this->subscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $name = TelegramService::escape($subscription->getTelegramFirstName() ?: 'Без имени');
        $typeLabel = $type === 'weekday' ? 'будни' : 'выходные';
        $currentTime = $type === 'weekday'
            ? $subscription->getWeekdayTime()?->format('H:i')
            : $subscription->getWeekendTime()?->format('H:i');

        $this->pendingAction[$chatId] = "set_{$type}_time_{$subscriptionId}";

        $text = "⏰ Время ({$typeLabel}) для {$name}:\nТекущее: {$currentTime} (МСК)\n\nВведите время в формате HH:MM (МСК):";
        $keyboard = ['inline_keyboard' => [[['text' => '◀️ Отмена', 'callback_data' => 'admin_sub_' . $subscriptionId]]]];

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    // ─── Bitrix24 admin handlers ───────────────────────────────

    private function handleB24Callback(string $chatId, string $data, ?int $messageId): void
    {
        if ($data === 'b24_list') {
            $this->handleB24List($chatId, 0, $messageId);
            return;
        }

        if ($data === 'b24_add') {
            $this->handleB24AddPrompt($chatId, $messageId);
            return;
        }

        if (preg_match('/^b24_page_(\d+)$/', $data, $m)) {
            $this->handleB24List($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^b24_sub_(\d+)$/', $data, $m)) {
            $this->handleB24SubscriberDetail($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^b24_toggle_(\d+)$/', $data, $m)) {
            $this->handleB24Toggle($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^b24_send_(\d+)$/', $data, $m)) {
            $this->handleB24SendCompliment($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^b24_hist_(\d+)_(\d+)$/', $data, $m)) {
            $this->handleB24History($chatId, (int) $m[1], (int) $m[2], $messageId);
            return;
        }

        if (preg_match('/^b24_hist_(\d+)$/', $data, $m)) {
            $this->handleB24History($chatId, (int) $m[1], 0, $messageId);
            return;
        }

        if (preg_match('/^b24_chwdt_(\d+)$/', $data, $m)) {
            $this->handleB24TimePrompt($chatId, (int) $m[1], 'weekday', $messageId);
            return;
        }

        if (preg_match('/^b24_chwet_(\d+)$/', $data, $m)) {
            $this->handleB24TimePrompt($chatId, (int) $m[1], 'weekend', $messageId);
            return;
        }

        if (preg_match('/^b24_delete_(\d+)$/', $data, $m)) {
            $this->handleB24Delete($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^b24_prof_(\d+)$/', $data, $m)) {
            $this->handleB24Profile($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^b24_pnotes_(\d+)$/', $data, $m)) {
            $this->handleProfileNotesPrompt($chatId, (int) $m[1], $messageId, 'bitrix24');
            return;
        }

        if (preg_match('/^b24_pbday_(\d+)$/', $data, $m)) {
            $this->handleBirthdayPrompt($chatId, (int) $m[1], $messageId, 'bitrix24');
            return;
        }

        if (preg_match('/^b24_prole_(\d+)$/', $data, $m)) {
            $this->handleB24RolePrompt($chatId, (int) $m[1], $messageId);
            return;
        }

        if (preg_match('/^b24_setrole_(\d+)_([a-z]+)$/', $data, $m)) {
            $this->handleB24RoleSelect($chatId, (int) $m[1], $m[2], $messageId);
            return;
        }
    }

    private function handleB24RolePrompt(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $buttons = [];
        foreach (Role::cases() as $role) {
            $label = $role->label();
            if ($subscription->getRole() === $role->value) {
                $label = '✓ ' . $label;
            }
            $buttons[] = [['text' => $label, 'callback_data' => "b24_setrole_{$subscriptionId}_{$role->value}"]];
        }
        $buttons[] = [['text' => '◀️ Назад', 'callback_data' => 'b24_prof_' . $subscriptionId]];

        $name = TelegramService::escape($subscription->getBitrix24UserName() ?: 'Без имени');
        $this->editOrSend($chatId, $messageId, "🎭 Роль для {$name}:", ['inline_keyboard' => $buttons]);
    }

    private function handleB24RoleSelect(string $chatId, int $subscriptionId, string $roleValue, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        $role = Role::tryFrom($roleValue);
        if (!$subscription || !$role) {
            return;
        }

        $subscription->setRole($role->value);
        $this->entityManager->flush();

        $this->handleB24Profile($chatId, $subscriptionId, $messageId);
    }

    private function handleB24List(string $chatId, int $page, ?int $messageId): void
    {
        $subscriptions = $this->b24SubscriptionRepository->findBy([], ['id' => 'ASC']);
        $total = count($subscriptions);
        $active = count(array_filter($subscriptions, fn ($s) => $s->isActive()));

        $text = "🔧 Админка › 💼 Битрикс24\n\nПодписчиков: {$total} (активных {$active})";
        $keyboard = $this->telegramService->getB24ListKeyboard($subscriptions, $page);

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function handleB24AddPrompt(string $chatId, ?int $messageId): void
    {
        if (!$this->bitrix24Service->isConfigured()) {
            $text = "❌ Битрикс24 не настроен. Заполните BITRIX24_* в .env";
            $keyboard = ['inline_keyboard' => [[['text' => '◀️ Главное меню', 'callback_data' => 'admin_home']]]];

            if ($messageId) {
                $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
            } else {
                $this->telegramService->sendMessage($chatId, $text, $keyboard);
            }
            return;
        }

        $this->pendingAction[$chatId] = 'b24_add';

        $this->telegramService->sendMessage(
            $chatId,
            "Введите ID пользователя Битрикс24:",
            ['inline_keyboard' => [[['text' => '◀️ Отмена', 'callback_data' => 'admin_home']]]]
        );
    }

    private function handleB24SubscriberDetail(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $name = TelegramService::escape($subscription->getBitrix24UserName() ?: 'Без имени');
        $b24Id = $subscription->getBitrix24UserId();
        $portal = TelegramService::escape($subscription->getPortalUrl() ?? '');
        $status = $subscription->isActive() ? '✅ Активна' : '❌ Неактивна';
        $weekdayTime = $subscription->getWeekdayTime()?->format('H:i') ?? '—';
        $weekendTime = $subscription->getWeekendTime()?->format('H:i') ?? '—';
        $lastCompliment = $subscription->getLastComplimentAt()?->format('d.m.Y') ?? 'нет';

        $text = <<<TEXT
💼 {$name}
Б24 ID: {$b24Id} | {$portal}
Статус: {$status}
Будни: {$weekdayTime} (МСК) | Выходные: {$weekendTime} (МСК)
Последний комплимент: {$lastCompliment}
TEXT;

        $keyboard = $this->telegramService->getB24SubscriberKeyboard($subscriptionId, $subscription->isActive());

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function handleB24Toggle(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $subscription->setIsActive(!$subscription->isActive());
        if ($subscription->isActive()) {
            $subscription->setLastScheduledDate($this->todayMoscow());
        }
        $this->entityManager->flush();

        $this->handleB24SubscriberDetail($chatId, $subscriptionId, $messageId);
    }

    private function handleB24SendCompliment(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        if (!$this->bitrix24Service->isConfigured()) {
            if ($messageId) {
                $this->telegramService->editMessageText(
                    $chatId,
                    $messageId,
                    "❌ Битрикс24 не настроен",
                    ['inline_keyboard' => [[['text' => '◀️ Назад', 'callback_data' => 'b24_sub_' . $subscriptionId]]]]
                );
            }
            return;
        }

        $backKeyboard = ['inline_keyboard' => [[['text' => '◀️ Назад', 'callback_data' => 'b24_sub_' . $subscriptionId]]]];

        try {
            $compliment = TelegramService::escape($this->complimentService->sendToBitrix24($subscription, withPostcard: true));

            $name = TelegramService::escape($subscription->getBitrix24UserName() ?: 'подписчику');
            $emoji = Role::tryFrom($subscription->getRole())?->emoji() ?? '🤝';
            $this->editOrSend(
                $chatId,
                $messageId,
                "✅ Комплимент отправлен {$name} в Б24!\n\n{$emoji} {$compliment}",
                $backKeyboard
            );
        } catch (\Throwable $e) {
            $this->logger->error('B24 send compliment failed', ['error' => $e->getMessage()]);
            $this->editOrSend($chatId, $messageId, "❌ Ошибка отправки: " . TelegramService::escape($e->getMessage()), $backKeyboard);
        }
    }

    private function handleB24History(string $chatId, int $subscriptionId, int $offset, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $limit = 5;
        $total = $this->b24ComplimentHistoryRepository->countBySubscription($subscription);
        $entries = $this->b24ComplimentHistoryRepository->findPaginated($subscription, $offset, $limit);
        $name = TelegramService::escape($subscription->getBitrix24UserName() ?: 'Без имени');

        $text = "📜 История: {$name} ({$total} комплиментов)\n";

        if (empty($entries)) {
            $text .= "\nИстория пуста.";
        } else {
            foreach ($entries as $entry) {
                $date = $entry->getSentAt()?->format('d.m.Y H:i') ?? '—';
                $snippet = mb_substr($entry->getComplimentText(), 0, 100);
                if (mb_strlen($entry->getComplimentText()) > 100) {
                    $snippet .= '...';
                }
                $snippet = TelegramService::escape($snippet);
                $text .= "\n📅 {$date}\n{$snippet}\n";
            }
        }

        $hasMore = ($offset + $limit) < $total;
        $keyboard = $this->telegramService->getB24HistoryKeyboard($subscriptionId, $offset + $limit, $hasMore);

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function handleB24TimePrompt(string $chatId, int $subscriptionId, string $type, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $name = TelegramService::escape($subscription->getBitrix24UserName() ?: 'Без имени');
        $typeLabel = $type === 'weekday' ? 'будни' : 'выходные';
        $currentTime = $type === 'weekday'
            ? $subscription->getWeekdayTime()?->format('H:i')
            : $subscription->getWeekendTime()?->format('H:i');

        $this->pendingAction[$chatId] = "b24_set_{$type}_time_{$subscriptionId}";

        $text = "⏰ Время ({$typeLabel}) для {$name}:\nТекущее: {$currentTime} (МСК)\n\nВведите время в формате HH:MM (МСК):";
        $keyboard = ['inline_keyboard' => [[['text' => '◀️ Отмена', 'callback_data' => 'b24_sub_' . $subscriptionId]]]];

        if ($messageId) {
            $this->telegramService->editMessageText($chatId, $messageId, $text, $keyboard);
        } else {
            $this->telegramService->sendMessage($chatId, $text, $keyboard);
        }
    }

    private function handleB24Delete(string $chatId, int $subscriptionId, ?int $messageId): void
    {
        $subscription = $this->b24SubscriptionRepository->find($subscriptionId);
        if (!$subscription) {
            return;
        }

        $this->entityManager->remove($subscription);
        $this->entityManager->flush();

        $this->handleB24List($chatId, 0, $messageId);
    }
}
