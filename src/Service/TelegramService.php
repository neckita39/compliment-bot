<?php

namespace App\Service;

use App\Dto\Postcard;
use App\Enum\Role;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class TelegramService
{
    private const API_URL = 'https://api.telegram.org/bot';

    /** Текст кнопки постоянной клавиатуры админа; он же приходит как обычное сообщение */
    public const ADMIN_BUTTON = '🔧 Админка';

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private string $botToken
    ) {
    }

    /**
     * Экранирование пользовательских/AI-данных для текстов, уходящих с parse_mode=HTML:
     * сырой '<' или '&' иначе валит отправку ошибкой «can't parse entities».
     */
    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function getUpdates(int $offset = 0, int $timeout = 30): array
    {
        try {
            $response = $this->httpClient->request('GET', $this->getApiUrl('getUpdates'), [
                'query' => [
                    'offset' => $offset,
                    'timeout' => $timeout,
                ],
                // Telegram держит пустой запрос до $timeout секунд. Даём запас на сеть.
                'timeout' => $timeout + 10,
                'max_duration' => $timeout + 15,
            ]);

            $data = $response->toArray();

            if (!($data['ok'] ?? false)) {
                $this->logger->error('Telegram getUpdates error', ['code' => $data['error_code'] ?? null]);
                return [];
            }

            return $data['result'] ?? [];
        } catch (\Exception $e) {
            // URL в сообщении исключения содержит токен бота.
            $reason = $e instanceof HttpExceptionInterface
                ? 'HTTP ' . $e->getResponse()->getStatusCode()
                : $e::class;
            $this->logger->error('Telegram getUpdates exception: ' . $reason);
            return [];
        }
    }

    public function sendMessage(string $chatId, string $text, ?array $replyMarkup = null): bool
    {
        try {
            $params = [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
            ];

            if ($replyMarkup) {
                $params['reply_markup'] = json_encode($replyMarkup);
            }

            $response = $this->httpClient->request('POST', $this->getApiUrl('sendMessage'), [
                'body' => $params,
            ]);

            $data = $response->toArray();

            if (!$data['ok']) {
                $this->logger->error('Telegram sendMessage error', ['code' => $data['error_code'] ?? null]);
                return false;
            }

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Telegram sendMessage exception', ['error' => $e::class]);
            return false;
        }
    }

    public function sendPostcard(string $chatId, string $text, Postcard $card): bool
    {
        $caption = $text;
        if ($card->sourceUrl !== null) {
            $caption .= "\n" . '<a href="' . self::escape($card->sourceUrl) . '">Открытка · Datool</a>';
        }
        if (mb_strlen($caption) > 1024) {
            return $this->sendMessage($chatId, $text);
        }

        $photo = $card->url;
        if ($card->localPath !== null) {
            $context = stream_context_create(['http' => ['content_type' => 'image/jpeg']]);
            $photo = @fopen($card->localPath, 'rb', false, $context);
            if ($photo === false) {
                return $this->sendMessage($chatId, $text);
            }
        }

        try {
            $response = $this->httpClient->request('POST', $this->getApiUrl('sendPhoto'), [
                'body' => [
                    'chat_id' => $chatId,
                    'photo' => $photo,
                    'caption' => $caption,
                    'show_caption_above_media' => 'true',
                    'parse_mode' => 'HTML',
                ],
                'max_duration' => 25,
            ]);
            $data = $response->toArray(false);
            if (($data['ok'] ?? false) === true) {
                return true;
            }
            $code = $data['error_code'] ?? $response->getStatusCode();
            $this->logger->warning('Telegram rejected postcard', ['code' => $code]);
            // При таймауте сообщение могло уйти. Повторяем только при явном отказе.
            if (($data['ok'] ?? null) === false && in_array($code, [400, 413], true)) {
                return $this->sendMessage($chatId, $text);
            }
            return false;
        } catch (\Exception $e) {
            $this->logger->error('Telegram sendPhoto exception', ['error' => $e::class]);
            return false;
        } finally {
            if (is_resource($photo)) {
                fclose($photo);
            }
        }
    }

    public function sendMessageWithResult(string $chatId, string $text, ?array $replyMarkup = null): ?array
    {
        try {
            $params = [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
            ];

            if ($replyMarkup) {
                $params['reply_markup'] = json_encode($replyMarkup);
            }

            $response = $this->httpClient->request('POST', $this->getApiUrl('sendMessage'), [
                'body' => $params,
            ]);

            $data = $response->toArray();

            if (!$data['ok']) {
                $this->logger->error('Telegram sendMessageWithResult error', ['response' => $data]);
                return null;
            }

            return $data['result'] ?? null;
        } catch (\Exception $e) {
            $this->logger->error('Telegram sendMessageWithResult exception', ['error' => $e->getMessage()]);
            return null;
        }
    }

    public function editMessageText(string $chatId, int $messageId, string $text, ?array $replyMarkup = null): bool
    {
        try {
            $params = [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text,
                'parse_mode' => 'HTML',
            ];

            if ($replyMarkup) {
                $params['reply_markup'] = json_encode($replyMarkup);
            }

            $response = $this->httpClient->request('POST', $this->getApiUrl('editMessageText'), [
                'body' => $params,
            ]);

            $data = $response->toArray();

            if (!$data['ok']) {
                $this->logger->error('Telegram editMessageText error', ['response' => $data]);
                return false;
            }

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Telegram editMessageText exception', ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null): bool
    {
        try {
            $params = [
                'callback_query_id' => $callbackQueryId,
            ];

            if ($text) {
                $params['text'] = $text;
            }

            $response = $this->httpClient->request('POST', $this->getApiUrl('answerCallbackQuery'), [
                'body' => $params,
            ]);

            $data = $response->toArray();

            return $data['ok'] ?? false;
        } catch (\Exception $e) {
            $this->logger->error('Telegram answerCallbackQuery exception', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Постоянная клавиатура под полем ввода — вход в админку одной кнопкой,
     * без набора /admin. Ставится только админу и живёт в чате, пока не убрать.
     */
    public function getAdminReplyKeyboard(): array
    {
        return [
            'keyboard' => [
                [['text' => self::ADMIN_BUTTON]],
            ],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    public function getMainMenuKeyboard(?bool $weekendEnabled = null): array
    {
        $weekendLabel = $weekendEnabled === false
            ? '📅 Выходные: ВЫКЛ'
            : '📅 Выходные: ВКЛ';

        return [
            'inline_keyboard' => [
                [
                    ['text' => '💝 Подписаться', 'callback_data' => 'subscribe'],
                    ['text' => '🚫 Отписаться', 'callback_data' => 'unsubscribe'],
                ],
                [
                    ['text' => '💌 Получить комплимент', 'callback_data' => 'compliment'],
                ],
                [
                    ['text' => '🎭 Выбрать роль', 'callback_data' => 'choose_role'],
                ],
                [
                    ['text' => $weekendLabel, 'callback_data' => 'toggle_weekend'],
                ],
                [
                    ['text' => '📊 Моя статистика', 'callback_data' => 'my_stats'],
                ],
            ],
        ];
    }

    public function getRoleKeyboard(?string $currentRole = null): array
    {
        $buttons = [];
        foreach (Role::cases() as $role) {
            $label = $role->label();
            if ($currentRole === $role->value) {
                $label = '✓ ' . $label;
            }
            $buttons[] = [['text' => $label, 'callback_data' => 'role_' . $role->value]];
        }

        return ['inline_keyboard' => $buttons];
    }

    /**
     * @param \App\Entity\Subscription[] $subscriptions
     */
    public function getAdminListKeyboard(array $subscriptions, int $page = 0, int $perPage = 10): array
    {
        $slice = array_slice($subscriptions, $page * $perPage, $perPage);

        $buttons = [];
        foreach ($slice as $sub) {
            $status = $sub->isActive() ? '✅' : '❌';
            $name = $sub->getTelegramFirstName() ?: 'ID ' . $sub->getTelegramChatId();
            $username = $sub->getTelegramUsername() ? ' (@' . $sub->getTelegramUsername() . ')' : '';
            $buttons[] = [['text' => "{$status} {$name}{$username}", 'callback_data' => 'admin_sub_' . $sub->getId()]];
        }

        $this->appendPager($buttons, count($subscriptions), $page, $perPage, 'admin_page_');
        $buttons[] = [['text' => '🏠 Меню админа', 'callback_data' => 'admin_home']];

        return ['inline_keyboard' => $buttons];
    }

    public function getAdminSubscriberKeyboard(int $id, bool $isActive): array
    {
        $toggleText = $isActive ? '⏸ Пауза' : '▶️ Включить';

        return [
            'inline_keyboard' => [
                [
                    ['text' => '💌 Отправить сейчас', 'callback_data' => 'admin_send_' . $id],
                    ['text' => $toggleText, 'callback_data' => 'admin_toggle_' . $id],
                ],
                [
                    ['text' => '⏰ Будни', 'callback_data' => 'admin_chwdt_' . $id],
                    ['text' => '⏰ Выходные', 'callback_data' => 'admin_chwet_' . $id],
                ],
                [
                    ['text' => '👤 Профиль', 'callback_data' => 'admin_prof_' . $id],
                    ['text' => '📜 История', 'callback_data' => 'admin_hist_' . $id],
                ],
                [
                    ['text' => '◀️ К списку', 'callback_data' => 'admin_list'],
                    ['text' => '🏠 Меню', 'callback_data' => 'admin_home'],
                ],
            ],
        ];
    }

    public function getAdminHistoryKeyboard(int $id, int $offset, bool $hasMore): array
    {
        $buttons = [];
        if ($hasMore) {
            $buttons[] = [['text' => '📜 Показать ещё', 'callback_data' => "admin_hist_{$id}_{$offset}"]];
        }
        $buttons[] = [
            ['text' => '◀️ К карточке', 'callback_data' => 'admin_sub_' . $id],
            ['text' => '🏠 Меню', 'callback_data' => 'admin_home'],
        ];

        return ['inline_keyboard' => $buttons];
    }

    /**
     * Строка пейджера «⬅️ | Стр. X/Y | ➡️». Кнопка с номером — заглушка (noop):
     * тап по ней просто гасит «часики» на кнопке.
     */
    private function appendPager(array &$buttons, int $total, int $page, int $perPage, string $callbackPrefix): void
    {
        $pages = (int) ceil($total / $perPage);
        if ($pages <= 1) {
            return;
        }

        $nav = [];
        if ($page > 0) {
            $nav[] = ['text' => '⬅️', 'callback_data' => $callbackPrefix . ($page - 1)];
        }
        $nav[] = ['text' => sprintf('Стр. %d/%d', $page + 1, $pages), 'callback_data' => 'noop'];
        if ($page < $pages - 1) {
            $nav[] = ['text' => '➡️', 'callback_data' => $callbackPrefix . ($page + 1)];
        }
        $buttons[] = $nav;
    }

    public function getAdminHomeKeyboard(int $tgCount, int $b24Count): array
    {
        return [
            'inline_keyboard' => [
                [['text' => "📱 Telegram ({$tgCount})", 'callback_data' => 'admin_list']],
                [['text' => "💼 Битрикс24 ({$b24Count})", 'callback_data' => 'b24_list']],
                [['text' => '➕ Добавить Б24 подписчика', 'callback_data' => 'b24_add']],
                [['text' => '📢 Массовая рассылка', 'callback_data' => 'admin_bc']],
                [['text' => '🧠 Промпты', 'callback_data' => 'admin_prompts']],
            ],
        ];
    }

    /**
     * @param \App\Entity\Bitrix24Subscription[] $subscriptions
     */
    public function getB24ListKeyboard(array $subscriptions, int $page = 0, int $perPage = 10): array
    {
        $buttons = [];
        foreach (array_slice($subscriptions, $page * $perPage, $perPage) as $sub) {
            $status = $sub->isActive() ? '✅' : '❌';
            $name = $sub->getBitrix24UserName() ?: 'ID ' . $sub->getBitrix24UserId();
            $buttons[] = [['text' => "{$status} {$name}", 'callback_data' => 'b24_sub_' . $sub->getId()]];
        }

        $this->appendPager($buttons, count($subscriptions), $page, $perPage, 'b24_page_');
        $buttons[] = [['text' => '🏠 Меню админа', 'callback_data' => 'admin_home']];

        return ['inline_keyboard' => $buttons];
    }

    public function getB24SubscriberKeyboard(int $id, bool $isActive): array
    {
        $toggleText = $isActive ? '⏸ Пауза' : '▶️ Включить';

        return [
            'inline_keyboard' => [
                [
                    ['text' => '💌 Отправить сейчас', 'callback_data' => 'b24_send_' . $id],
                    ['text' => $toggleText, 'callback_data' => 'b24_toggle_' . $id],
                ],
                [
                    ['text' => '⏰ Будни', 'callback_data' => 'b24_chwdt_' . $id],
                    ['text' => '⏰ Выходные', 'callback_data' => 'b24_chwet_' . $id],
                ],
                [
                    ['text' => '👤 Профиль', 'callback_data' => 'b24_prof_' . $id],
                    ['text' => '📜 История', 'callback_data' => 'b24_hist_' . $id],
                ],
                [['text' => '🗑 Удалить подписчика', 'callback_data' => 'b24_delete_' . $id]],
                [
                    ['text' => '◀️ К списку', 'callback_data' => 'b24_list'],
                    ['text' => '🏠 Меню', 'callback_data' => 'admin_home'],
                ],
            ],
        ];
    }

    public function getB24HistoryKeyboard(int $id, int $offset, bool $hasMore): array
    {
        $buttons = [];
        if ($hasMore) {
            $buttons[] = [['text' => '📜 Показать ещё', 'callback_data' => "b24_hist_{$id}_{$offset}"]];
        }
        $buttons[] = [
            ['text' => '◀️ К карточке', 'callback_data' => 'b24_sub_' . $id],
            ['text' => '🏠 Меню', 'callback_data' => 'admin_home'],
        ];

        return ['inline_keyboard' => $buttons];
    }

    private function getApiUrl(string $method): string
    {
        return self::API_URL . $this->botToken . '/' . $method;
    }
}
