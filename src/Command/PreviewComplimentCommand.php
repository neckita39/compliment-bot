<?php

declare(strict_types=1);

namespace App\Command;

use App\Dto\ComplimentContext;
use App\Enum\Role;
use App\Service\ComplimentGeneratorInterface;
use App\Service\DayContextProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:compliment:preview',
    description: 'Сгенерировать комплимент в консоль, никому не отправляя (проверка промптов и цензора)',
)]
class PreviewComplimentCommand extends Command
{
    public function __construct(
        private ComplimentGeneratorInterface $complimentGenerator,
        private DayContextProvider $dayContextProvider
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('role', 'r', InputOption::VALUE_REQUIRED, 'Роль: neutral|wife|sister|teammate', 'neutral')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Имя адресата', null)
            ->addOption('notes', null, InputOption::VALUE_REQUIRED, 'Заметки профиля (факты о человеке)', null)
            ->addOption('count', 'c', InputOption::VALUE_REQUIRED, 'Сколько вариантов сгенерировать', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $role = Role::tryFrom((string) $input->getOption('role'));
        if (!$role) {
            $io->error('Неизвестная роль. Допустимо: neutral, wife, sister, teammate');
            return Command::FAILURE;
        }

        $count = max(1, (int) $input->getOption('count'));

        $day = $this->dayContextProvider->getContext();
        $context = new ComplimentContext(
            name: $input->getOption('name'),
            role: $role,
            profileNotes: $input->getOption('notes'),
            currentDateTime: $day->now,
            occasion: $day->occasion,
            dayFlavor: $day->flavor,
            newYearTask: $day->newYearTask,
        );

        for ($i = 1; $i <= $count; $i++) {
            $io->section("Вариант {$i} ({$role->value})");
            $io->writeln($this->complimentGenerator->generateCompliment($context));
        }

        return Command::SUCCESS;
    }
}
