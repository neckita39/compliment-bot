<?php

declare(strict_types=1);

use App\Command\BotPollingCommand;
use App\Dto\ComplimentContext;
use App\Entity\Bitrix24Subscription;
use App\Entity\Subscription;
use App\Enum\Role;
use App\Repository\Bitrix24ComplimentHistoryRepository;
use App\Repository\Bitrix24SubscriptionRepository;
use App\Repository\ComplimentHistoryRepository;
use App\Repository\PromptTemplateRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Bitrix24Service;
use App\Service\ComplimentGeneratorInterface;
use App\Service\ComplimentService;
use App\Service\DayContextProvider;
use App\Service\DeepSeekService;
use App\Service\GigaChatService;
use App\Service\PostcardPicker;
use App\Service\PromptBuilder;
use App\Service\StylePicker;
use App\Service\TelegramService;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\AbstractManagerRegistry;
use DoctrineMigrations\Version20261222190000;
use DoctrineMigrations\Version20261222195500;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBus;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../migrations/Version20261222190000.php';
require __DIR__ . '/../migrations/Version20261222195500.php';

$config = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../src/Entity'], true);
$config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
$em = EntityManager::create(['driver' => 'pdo_sqlite', 'memory' => true], $config);
(new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
$registry = new class($em) extends AbstractManagerRegistry {
    public function __construct(private EntityManager $em)
    {
        parent::__construct('test', ['test' => 'db'], ['test' => 'em'], 'test', 'test', Doctrine\Persistence\Proxy::class);
    }

    protected function getService(string $name): object
    {
        return $name === 'em' ? $this->em : $this->em->getConnection();
    }

    protected function resetService(string $name): void
    {
        throw new LogicException();
    }
};
$db = $em->getConnection();
$logger = new NullLogger();
foreach ([new Version20261222190000($db, $logger), new Version20261222195500($db, $logger)] as $migration) {
    $migration->up(new Schema());
    foreach ($migration->getSql() as $query) {
        $db->executeStatement((string) $query);
    }
}

$requests = [];
$client = new MockHttpClient(static function ($method, $url, $options) use (&$requests) {
    if (!str_ends_with($url, '/editMessageText')) {
        $requests[] = str_ends_with($url, '/sendPhoto') || (is_string($options['body']) && str_contains($options['body'], 'ATTACH'));
    }
    return new MockResponse('{"ok":true,"result":123}');
});
$tg = (new Subscription())->setTelegramChatId('17');
$b24 = (new Bitrix24Subscription())->setBitrix24UserId(17)->setPortalUrl('https://example.org');
foreach ([$tg, $b24] as $sub) {
    $sub->setWeekdayTime(new DateTime('09:47'))->setWeekendTime(new DateTime('11:11'));
    $sub->setLastScheduledDate(new DateTime('2026-01-02'));
    $em->persist($sub);
}
$em->flush();
$history = new ComplimentHistoryRepository($registry);
$history24 = new Bitrix24ComplimentHistoryRepository($registry);
$telegram = new TelegramService($client, $logger, 'fake');
$bitrix = new Bitrix24Service($client, $logger, 'https://example.org', '1', 'fake', '2', 'client');
$calendar = new DayContextProvider();
$service = new ComplimentService(
    new class implements ComplimentGeneratorInterface {
        public function generateCompliment(ComplimentContext $context): string
        {
            return 'Привет <3';
        }
    },
    $telegram, $bitrix, $history, $history24, $calendar, new StylePicker(), $em, $logger,
    new PostcardPicker($db, $client, $logger, dirname(__DIR__), datoolEnabled: false),
);
$service->sendToTelegram($tg);
$service->sendToBitrix24($b24);
$service->sendAdhocToTelegram('17', 'Имя', Role::Neutral);
$service->sendCustomTextToTelegram($tg, 'Текст');
$service->sendCustomTextToBitrix24($b24, 'Текст');
if ($requests !== array_fill(0, 5, false)) {
    throw new RuntimeException('Массовая рассылка и обычный запрос должны остаться текстовыми');
}
$templates = new PromptTemplateRepository($registry);
$prompts = new PromptBuilder($templates);
$polling = new BotPollingCommand(
    $telegram, $service, new SubscriptionRepository($registry), $history,
    new Bitrix24SubscriptionRepository($registry), $history24, $bitrix, $templates, $prompts,
    new DeepSeekService($client, $logger, $prompts, ''), new GigaChatService($client, $logger, $prompts, '', ''),
    $calendar, $em, new MessageBus(), $logger, 'admin',
);
$sendNow = static function () use ($polling, $tg, $b24): void {
    (new ReflectionMethod($polling, 'handleB24Callback'))->invoke($polling, '1', 'b24_send_' . $b24->getId(), 42);
    (new ReflectionMethod($polling, 'handleAdminCallback'))->invoke($polling, '1', 'admin_send_' . $tg->getId(), 43);
};
$requests = [];
$sendNow();
if ($requests !== [true, true]) {
    throw new RuntimeException('«Отправить сейчас» должно прикладывать открытки в Б24 и Telegram');
}
foreach ([$tg, $b24] as $sub) {
    if ($sub->getLastScheduledDate()?->format('Y-m-d') !== '2026-01-02') {
        throw new RuntimeException('Ручная отправка не должна отменять плановую');
    }
}
$service->sendToTelegram($tg, true);
$service->sendToBitrix24($b24, true);
$sendNow();
if ($requests !== array_fill(0, 6, true)
    || (int) $db->fetchOne('SELECT COUNT(DISTINCT digest) FROM postcard_reservations') !== 6
    || (int) $db->fetchOne('SELECT COUNT(*) FROM postcard_reservations WHERE is_scheduled') !== 2) {
    throw new RuntimeException('До и после плановой отправки должны приходить разные открытки');
}
foreach ([$tg, $b24] as $sub) {
    if ($sub->getWeekdayTime()->format('H:i') !== '09:47' || $sub->getWeekendTime()->format('H:i') !== '11:11') {
        throw new RuntimeException('Изменилось время отправки');
    }
}
if ($history->findRecentTexts($tg) !== array_fill(0, 4, 'Привет <3')
    || $history24->findRecentTexts($b24) !== array_fill(0, 4, 'Привет <3')) {
    throw new RuntimeException('Открытки не должны попадать в следующие промпты');
}
echo "Проверены кнопки до и после плановой отправки, обычные сообщения, расписание и история.\n";
