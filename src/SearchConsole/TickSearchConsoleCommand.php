<?php

declare(strict_types=1);

namespace App\SearchConsole;

use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:search-console:tick', description: 'Naplánuje denní importy Search Console.')]
final class TickSearchConsoleCommand
{
    public function __construct(
        private readonly SearchConsoleStore $store,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $day = SearchConsolePeriod::sourceDate($this->clock->now());
        $end = $day->modify('-1 day')->format('Y-m-d');
        $count = 0;
        foreach ($this->store->connectedProjectIds() as $projectId) {
            $count += (int) $this->store->enqueue($projectId, $end, $day->format('Y-m-d'), $this->bus);
        }

        $io->writeln(sprintf('Naplánované importy Search Console: %d.', $count));

        return Command::SUCCESS;
    }
}
