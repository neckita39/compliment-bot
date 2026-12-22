<?php

declare(strict_types=1);

use App\Dto\Postcard;
use App\Service\Bitrix24Service;
use App\Service\TelegramService;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require __DIR__ . '/../vendor/autoload.php';

function expectDelivery(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$requests = [];
$responses = [];
$http = new MockHttpClient(static function ($method, $url, $options) use (&$requests, &$responses) {
    $body = $options['body'];
    if (is_callable($body)) {
        $read = $body;
        $body = '';
        while ('' !== ($chunk = $read(16384))) {
            $body .= $chunk;
        }
    }
    $requests[] = [$url, $body];
    return array_shift($responses) ?? new MockResponse('{"ok":true,"result":123}');
});
$logger = new NullLogger();
$tg = new TelegramService($http, $logger, 'fake-token');
$url = 'https://example.org/cat.jpg';
$file = __DIR__ . '/../public/postcards/frog.jpg';
$card = new Postcard($url, $file);
$caption = TelegramService::escape('Утро <3 & кофе!');
expectDelivery($tg->sendPostcard('7', $caption, $card), 'Telegram не принял открытку');
[$endpoint, $data] = array_pop($requests);
expectDelivery(str_ends_with($endpoint, '/sendPhoto') && str_contains($data, 'name="photo"; filename="frog.jpg"')
    && str_contains($data, file_get_contents($file)) && str_contains($data, $caption)
    && str_contains($data, 'name="show_caption_above_media"') && str_contains($data, 'HTML'),
    'Telegram должен получить файл и исходную подпись одним запросом');

$responses[] = new MockResponse('{"ok":false,"error_code":400}', ['http_code' => 400]);
expectDelivery($tg->sendPostcard('7', $caption, $card) && count($requests) === 2, 'Отказ Telegram от фото');
foreach ([str_repeat('я', 1025), $caption] as $i => $message) {
    $requests = [];
    $photo = $i === 0 ? $card : new Postcard($url, __DIR__ . '/missing.jpg');
    expectDelivery($tg->sendPostcard('7', $message, $photo) && count($requests) === 1, 'Нужен один текст');
    [$endpoint, $data] = $requests[0];
    parse_str($data, $params);
    expectDelivery(str_ends_with($endpoint, '/sendMessage') && $params['text'] === $message, 'Потерян текст');
}
$requests = [];
$responses[] = new MockResponse('', ['error' => 'timeout']);
expectDelivery(!$tg->sendPostcard('7', $caption, $card) && count($requests) === 1, 'Повтор после таймаута Telegram');

$page = 'https://o.datool.ru/cards/2026-12-22/7/';
$external = new Postcard($page . 'download/', sourceUrl: $page);
$requests = [];
expectDelivery($tg->sendPostcard('7', $caption, $external) && count($requests) === 1, 'Внешняя открытка в Telegram');
parse_str($requests[0][1], $photoBody);
expectDelivery($photoBody['photo'] === $external->url && str_starts_with($photoBody['caption'], $caption)
    && str_contains($photoBody['caption'], 'href="' . $page . '"'), 'В Telegram потеряна ссылка на автора открытки');

foreach ([true, false] as $bot) {
    $b24 = new Bitrix24Service($http, $logger, 'https://portal.example.org', '1', 'fake',
        $bot ? '2' : '', $bot ? 'client' : '');
    $requests = [];
    expectDelivery($b24->sendPostcard(7, 'Привет', $card) && count($requests) === 1, 'Б24 не принял открытку');
    [$endpoint, $data] = $requests[0];
    parse_str($data, $params);
    expectDelivery(str_contains($endpoint, $bot ? '/imbot.message.add.json?CLIENT_ID=client' : '/im.message.add.json')
        && ($params['BOT_ID'] ?? null) === ($bot ? '2' : null) && $params['DIALOG_ID'] === '7'
        && str_starts_with($params['MESSAGE'], "Привет\n") && str_contains($params['MESSAGE'], 'чувства настоящие')
        && $params['ATTACH']['BLOCKS'][0]['IMAGE'][0]['LINK'] === $url, 'Неверное вложение Б24');

    $requests = [];
    $responses[] = new MockResponse('{"error":"ATTACH_ERROR"}', ['http_code' => 400]);
    expectDelivery($b24->sendPostcard(7, 'Привет', $card) && count($requests) === 2, 'Отказ Б24 от вложения');
    parse_str($requests[1][1], $retry);
    expectDelivery(!isset($retry['ATTACH']) && $retry['MESSAGE'] === $params['MESSAGE'], 'Изменился текст Б24');

    $requests = [];
    $responses[] = new MockResponse('', ['error' => 'timeout']);
    expectDelivery(!$b24->sendPostcard(7, 'Привет', $card) && count($requests) === 1, 'Повтор после таймаута Б24');

    $requests = [];
    expectDelivery($b24->sendPostcard(7, 'Привет', $external) && count($requests) === 1, 'Внешняя открытка в Б24');
    parse_str($requests[0][1], $post);
    expectDelivery($post['ATTACH']['BLOCKS'][0]['IMAGE'][0]['PREVIEW'] === $external->url
        && $post['ATTACH']['BLOCKS'][1]['LINK']['LINK'] === $page, 'В Б24 потеряна ссылка на автора открытки');
}

echo "Отправка открыток и обработка ошибок проверены без обращения к мессенджерам.\n";
