<?php

declare(strict_types=1);

use App\Service\PostcardPicker;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261222190000;
use DoctrineMigrations\Version20261222195500;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../migrations/Version20261222190000.php';
require __DIR__ . '/../migrations/Version20261222195500.php';

function expectCard(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$logger = new NullLogger();
$migration = new Version20261222190000($db, $logger);
$migration->up(new Schema());
foreach ($migration->getSql() as $query) {
    $db->executeStatement((string) $query);
}
$db->insert('postcard_reservations', [
    'recipient' => hash('sha256', 'bitrix24:previous'),
    'digest' => hash_file('sha256', __DIR__ . '/../public/postcards/frog.jpg'),
    'scheduled_on' => '2026-12-22',
]);
$upgrade = new Version20261222195500($db, $logger);
$upgrade->up(new Schema());
foreach ($upgrade->getSql() as $query) {
    $db->executeStatement((string) $query);
}
expectCard((int) $db->fetchOne('SELECT COUNT(*) FROM postcard_reservations WHERE is_scheduled') === 1,
    'Потеряна история старых плановых отправок');

$root = dirname(__DIR__);
$base = new DateTimeImmutable('2026-12-23 08:00 Europe/Moscow');
$requests = [];
$photo = file_get_contents($root . '/public/postcards/frog.jpg');
$http = new MockHttpClient(static function ($method, $url) use (&$requests, $photo) {
    expectCard($method === 'GET' && preg_match('~^https://o\.datool\.ru/cards/\d{4}-\d{2}-\d{2}/7/download/$~D', $url) === 1,
        'Внешний источник должен получать только дату выпуска');
    $requests[] = $url;
    return new MockResponse($photo . $url, ['response_headers' => ['Content-Type: image/jpeg']]);
});
$picker = new PostcardPicker($db, $http, $logger, $root);
$keys = [];
for ($i = 1; $i <= 20; ++$i) {
    $keys[] = $i <= 6 ? 'telegram:' . $i : 'bitrix24:' . ($i - 6);
}
$history = [];
$remote = 0;
$newYear = [];
for ($i = 0; $i < 90; ++$i) {
    $day = $base->modify("+$i days");
    $today = [];
    foreach ($keys as $recipient) {
        $postcard = $picker->reserve($recipient, $day);
        $label = $day->format('Y-m-d') . ' ' . $recipient;
        expectCard($postcard !== null, "Не хватило открыток на $label");
        $key = $postcard->localPath ? hash_file('sha256', $postcard->localPath) : $postcard->url;
        expectCard(!isset($today[$key]) && !isset($history[$recipient][$key]), "Повтор для $label");
        $today[$key] = $history[$recipient][$key] = true;
        if ($postcard->sourceUrl !== null) {
            ++$remote;
            expectCard($i > 0 && $postcard->url === $postcard->sourceUrl . 'download/', 'Нужна ссылка на оригинал');
            expectCard(!preg_match('~/(?:\d{4}-12-31|\d{4}-01-01)/~', $postcard->url)
                || str_contains($postcard->url, $day->format('Y-m-d')), 'Запоздалая праздничная открытка');
        } else {
            expectCard(is_file($postcard->localPath) && str_ends_with($postcard->url, basename($postcard->localPath)), 'Нет файла');
            if (str_contains($postcard->url, '/new-year/')) {
                $md = $day->format('m-d');
                expectCard($md === '12-31' || $md <= '01-10', 'Новогодняя открытка вне праздников');
                $newYear[$md] = true;
            }
        }
    }
    expectCard($picker->reserve($keys[0], $day) === null, 'Повтор в течение дня');
}
expectCard(count($requests) === 90 && $remote > 0, 'Ожидался один утренний выпуск в день');
expectCard(isset($newYear['12-31'], $newYear['01-01']), 'Праздничные открытки не попали в рассылку');
expectCard((int) $db->fetchOne('SELECT COUNT(*) FROM postcard_reservations') === 1801, 'Потеря истории');

$offline = new MockHttpClient([new MockResponse('', ['error' => 'timeout']), new MockResponse('<html>')]);
$day = $base->modify('+100 days');
$picker = new PostcardPicker($db, $offline, $logger, $root);
expectCard($picker->reserve('telegram:offline', $day)?->localPath !== null, 'Сбой источника помешал рассылке');
expectCard($picker->reserve('telegram:offline', $day->modify('+1 day'))?->localPath !== null, 'HTML вместо JPEG');
expectCard((int) $db->fetchOne('SELECT COUNT(*) FROM postcard_editions') === 90, 'В каталоге появился мусор');
$picker = new PostcardPicker($db, $http, $logger, $root, datoolEnabled: false);
$previous = $base->modify('-1 day');
expectCard($picker->reserve('bitrix24:previous', $previous) === null, 'Повтор плановой открытки после миграции');
$manual = $picker->reserve('bitrix24:previous', $previous, scheduled: false);
expectCard($manual && !str_ends_with($manual->url, 'frog.jpg'), 'Повтор ранее выданной открытки вручную');
expectCard($picker->reserve('bitrix24:previous', $previous) === null, 'Ручная выдача сбросила ограничение плановых');
$day = $day->modify('+1 month');
$size = count(glob($root . '/public/postcards/*.jpg'));
expectCard($size >= count($keys), 'Для первого дня нужны разные открытки на всех');
for ($i = 0; $i < $size; ++$i) {
    $card = $picker->reserve('telegram:one', $day->modify("+$i days"));
    expectCard($card?->localPath !== null && !str_contains($card->url, '/winter/'), 'Ожидалась внесезонная открытка');
}
expectCard($picker->reserve('telegram:one', $day->modify("+$size days")) === null, 'При пустом запасе нужен только текст');
$picker = new PostcardPicker($db, $http, $logger, $root, enabled: false);
expectCard($picker->reserve('telegram:disabled', $day) === null, 'Отключение открыток не сработало');
expectCard(count($requests) === 90, 'Отключённый источник получил запрос');
echo "Проверено 1800 назначений на 90 дней, отказы источника и исчерпание запаса.\n";
