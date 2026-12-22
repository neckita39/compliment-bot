<?php

declare(strict_types=1);

use App\Service\TelegramService;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require __DIR__ . '/../vendor/autoload.php';

// Проверяем реальные параметры HTTP-клиента без подключения к Telegram.
$requests = [];
$client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $requests[] = [$method, $query, $options];

    return match ($query['offset'] ?? null) {
        '41' => new MockResponse('{"ok":true,"result":[{"update_id":41}]}'),
        '42' => new MockResponse('{"ok":true,"result":[]}'),
        '43' => new MockResponse('{"ok":false,"error_code":409}', ['http_code' => 409]),
        default => new MockResponse('{"ok":true,"result":true}'),
    };
});
$logger = new class extends AbstractLogger {
    public array $errors = [];

    public function log($level, $message, array $context = []): void
    {
        $this->errors[] = [(string) $message, $context];
    }
};
$telegram = new TelegramService($client, $logger, 'fake-token');

if ($telegram->getUpdates(41) !== [['update_id' => 41]] || $telegram->getUpdates(42, 55) !== [] || $logger->errors) {
    throw new RuntimeException('Обновление и пустой ответ должны обрабатываться без ошибок');
}
foreach ([30, 55] as $i => $seconds) {
    [$method, $query, $options] = $requests[$i];
    if ($method !== 'GET' || (int) $query['offset'] !== 41 + $i || (int) $query['timeout'] !== $seconds) {
        throw new RuntimeException('Изменились параметры опроса на стороне Telegram');
    }
    if ((float) $options['timeout'] !== $seconds + 10.0 || (float) $options['max_duration'] !== $seconds + 15.0) {
        throw new RuntimeException('HTTP-клиент должен ждать дольше Telegram и ограничивать полную длительность запроса');
    }
}
if ($telegram->getUpdates(43) !== [] || count($logger->errors) !== 1) {
    throw new RuntimeException('Ошибка Telegram должна фиксироваться один раз');
}
$error = json_encode($logger->errors, JSON_THROW_ON_ERROR);
if (!str_contains($error, '409') || str_contains($error, 'fake-token')) {
    throw new RuntimeException('Запись об ошибке должна содержать HTTP-код без токена');
}
if (!$telegram->sendMessage('1', 'Test') || $requests[3][2]['max_duration'] > 0) {
    throw new RuntimeException('Настройки опроса повлияли на отправку');
}
echo "Опрос Telegram проверен без обращения к боту.\n";
