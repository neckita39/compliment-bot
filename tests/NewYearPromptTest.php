<?php

declare(strict_types=1);

use App\Command\PreviewComplimentCommand;
use App\Dto\ComplimentContext;
use App\Dto\DayContext;
use App\Enum\Role;
use App\Repository\PromptTemplateRepository;
use App\Service\ComplimentGeneratorInterface;
use App\Service\DayContextProvider;
use App\Service\PromptBuilder;
use Symfony\Component\Console\Tester\CommandTester;

require __DIR__ . '/../vendor/autoload.php';

// php tests/NewYearPromptTest.php — проверяем промпты без БД, AI и отправки.
$templates = new class extends PromptTemplateRepository {
    public function __construct() {}

    public function findTexts(Role $role): array
    {
        return ['persona' => null, 'task' => null];
    }
};

$generator = new class(new PromptBuilder($templates)) implements ComplimentGeneratorInterface {
    public function __construct(private PromptBuilder $builder) {}

    public function generateCompliment(ComplimentContext $context): string
    {
        return $this->builder->buildUserPrompt($context);
    }
};

$calendar = new class(0.0) extends DayContextProvider {
    public DateTimeImmutable $date;
    public ?DateTimeImmutable $birthday = null;

    public function getContext(?DateTimeInterface $birthday = null, ?DateTimeInterface $now = null): DayContext
    {
        return parent::getContext($this->birthday, $this->date);
    }
};

$preview = new CommandTester(new PreviewComplimentCommand($generator, $calendar));
foreach (Role::cases() as $role) {
    $calendar->birthday = null;
    $december = [];
    for ($day = 21; $day <= 30; ++$day) {
        $calendar->date = new DateTimeImmutable("2026-12-$day 10:25 Europe/Moscow");
        $preview->execute(['--role' => $role->value]);
        $prompt = $preview->getDisplay();
        if (!str_contains($prompt, 'новогодн') || !str_contains($prompt, 'ещё впереди')
            || str_contains($prompt, 'С наступающим') || str_contains($prompt, 'С Новым годом!')) {
            throw new RuntimeException("Нужно предвкушение праздника $day декабря / $role->value");
        }
        $december[] = $calendar->getContext()->newYearTask;
    }
    if (count(array_unique($december)) !== 10) {
        throw new RuntimeException('Образы в предновогодних комплиментах повторяются');
    }

    foreach ([
        '2026-12-20' => null,
        '2026-12-31' => 'С наступающим',
        '2027-01-01' => 'С Новым годом!',
        '2027-01-02' => null,
    ] as $date => $expected) {
        $calendar->date = new DateTimeImmutable("$date 10:25 Europe/Moscow");
        $calendar->birthday = $calendar->date->modify('-20 years');
        $preview->execute(['--role' => $role->value]);
        $prompt = $preview->getDisplay();
        if (!str_contains($prompt, 'ДЕНЬ РОЖДЕНИЯ')) {
            throw new RuntimeException("Потерялось поздравление с днём рождения $date / $role->value");
        }
        if ($expected === null) {
            if (preg_match('/новогодн|наступающим|с новым годом/iu', $prompt)) {
                throw new RuntimeException("Лишний новогодний промпт $date / $role->value");
            }
        } elseif (!str_contains($prompt, $expected) || str_contains($prompt, 'Только он, не смешивай')) {
            throw new RuntimeException("Нет однозначного задания «{$expected}» $date / $role->value");
        }
    }
}

foreach (['2026-12-31' => 'С наступающим', '2027-01-01' => 'С Новым годом!'] as $date => $greeting) {
    foreach (['10:25' => true, '17:00' => false] as $time => $morning) {
        $calendar->date = new DateTimeImmutable("$date $time Europe/Moscow");
        $task = $calendar->getContext()->newYearTask;
        if (!str_contains($task, $greeting) || str_contains($task, 'утр') !== $morning) {
            throw new RuntimeException("Поздравление не соответствует времени суток $date $time");
        }
    }
}

echo "Новогодние промпты проверены для всех ролей.\n";
