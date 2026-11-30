<?php

declare(strict_types=1);

namespace App\SearchConsole;

use App\Project\ProjectRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:search-console:queue', description: 'Zařadí zpětný import Search Console do fronty.')]
final class QueueSearchConsoleCommand
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly SearchConsoleStore $store,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Slug projektu.')] string $project,
        #[Argument('Poslední den srovnání v pacifickém pásmu, RRRR-MM-DD.')] string $end,
    ): int {
        $record = $this->projects->findBySlug($project);
        if ($record === null || $this->store->connection($record->id) === false) {
            $io->error('Zadejte projekt s nastavenou Search Console.');

            return Command::INVALID;
        }

        try {
            $date = SearchConsolePeriod::parse($end);
        } catch (\InvalidArgumentException $error) {
            $io->error($error->getMessage());

            return Command::INVALID;
        }

        if ($date >= SearchConsolePeriod::sourceDate($this->clock->now())) {
            $io->error('Zadejte včerejší nebo starší datum podle pacifického pásma.');

            return Command::INVALID;
        }

        if (!$this->store->enqueue($record->id, $end, null, $this->bus)) {
            $io->error('Import je dočasně odložený. Zkontrolujte poslední pokus na dashboardu.');

            return Command::FAILURE;
        }

        $io->success('Import Search Console byl zařazen do fronty.');

        return Command::SUCCESS;
    }
}
