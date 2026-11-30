<?php

declare(strict_types=1);

namespace App\Brief;

use App\Project\ProjectRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:brief:tick', description: 'Naplánuje poslední denní přehled pro každý připojený projekt.')]
final class TickDailyBriefCommand
{
    public function __construct(
        private readonly DailyBriefStore $store,
        private readonly ProjectRepository $projects,
        private readonly ClockInterface $clock,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Volitelný slug projektu.')] ?string $project = null,
    ): int {
        $projects = $this->store->connectedProjects();
        if ($project !== null) {
            $record = $this->projects->findBySlug($project);
            if ($record === null) {
                $io->error('Projekt neexistuje.');

                return Command::INVALID;
            }
            $projects = [['id' => $record->id, 'timezone' => $record->timezone]];
        }

        $this->store->expire();
        $count = 0;
        $now = $this->clock->now();
        foreach ($projects as $configured) {
            $localNow = $now->setTimezone(new \DateTimeZone($configured['timezone']));
            $cutoff = $localNow->setTime(8, 10);
            if ($localNow < $cutoff) {
                $cutoff = $cutoff->modify('-1 day');
            }
            $count += (int) $this->store->enqueue($configured['id'], $cutoff, $this->bus);
        }

        $io->writeln(sprintf('Naplánované denní přehledy: %d.', $count));

        return Command::SUCCESS;
    }
}
