<?php

declare(strict_types=1);

use App\Dto\ComplimentContext;
use App\Entity\Bitrix24Subscription;
use App\Entity\Subscription;
use App\Enum\Role;
use App\Repository\Bitrix24ComplimentHistoryRepository;
use App\Repository\ComplimentHistoryRepository;
use App\Service\Bitrix24Service;
use App\Service\ComplimentGeneratorInterface;
use App\Service\ComplimentService;
use App\Service\DayContextProvider;
use App\Service\PostcardPicker;
use App\Service\StylePicker;
use App\Service\TelegramService;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\AbstractManagerRegistry;
use DoctrineMigrations\Version20261222190000;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../migrations/Version20261222190000.php';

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
$migration = new Version20261222190000($db, $logger);
$migration->up(new Schema());
foreach ($migration->getSql() as $query) {
    $db->executeStatement((string) $query);
}

$requests = [];
$client = new MockHttpClient(static function ($method, $url, $options) use (&$requests) {
    $requests[] = str_ends_with($url, '/sendPhoto') || (is_string($options['body']) && str_contains($options['body'], 'ATTACH'));
    return new MockResponse('{"ok":true,"result":123}');
});
$tg = (new Subscription())->setTelegramChatId('17');
$b24 = (new Bitrix24Subscription())->setBitrix24UserId(17)->setPortalUrl('https://example.org');
foreach ([$tg, $b24] as $sub) {
    $sub->setWeekdayTime(new DateTime('09:47'))->setWeekendTime(new DateTime('11:11'));
    $em->persist($sub);
}
$em->flush();
$history = new ComplimentHistoryRepository($registry);
$history24 = new Bitrix24ComplimentHistoryRepository($registry);
$service = new ComplimentService(
    new class implements ComplimentGeneratorInterface {
        public function generateCompliment(ComplimentContext $context): string
        {
            return 'Привет <3';
        }
    },
    new TelegramService($client, $logger, 'fake'),
    new Bitrix24Service($client, $logger, 'https://example.org', '1', 'fake', '2', 'client'),
    $history, $history24, new DayContextProvider(), new StylePicker(), $em, $logger,
    new PostcardPicker($db, $client, $logger, dirname(__DIR__), datoolEnabled: false),
);
$service->sendToTelegram($tg);
$service->sendToBitrix24($b24);
$service->sendAdhocToTelegram('17', 'Имя', Role::Neutral);
$service->sendCustomTextToTelegram($tg, 'Текст');
$service->sendCustomTextToBitrix24($b24, 'Текст');
$service->sendToTelegram($tg, true);
$service->sendToBitrix24($b24, true);
if ($requests !== [false, false, false, false, false, true, true]
    || (int) $db->fetchOne('SELECT COUNT(*) FROM postcard_reservations') !== 2) {
    throw new RuntimeException('Открытки нужны только с плановыми комплиментами в обоих каналах');
}
foreach ([$tg, $b24] as $sub) {
    if ($sub->getWeekdayTime()->format('H:i') !== '09:47' || $sub->getWeekendTime()->format('H:i') !== '11:11') {
        throw new RuntimeException('Изменилось время отправки');
    }
}
if ($history->findRecentTexts($tg) !== ['Привет <3', 'Привет <3']
    || $history24->findRecentTexts($b24) !== ['Привет <3', 'Привет <3']) {
    throw new RuntimeException('Открытки не должны попадать в следующие промпты');
}
echo "Проверены оба плановых канала, обычные сообщения, расписание и история комплиментов.\n";
