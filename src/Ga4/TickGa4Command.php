<?php

declare(strict_types=1);

namespace App\Ga4;

use App\Project\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:ga4:tick', description: 'Naplánuje denní importy GA4 nebo opakování vybraného období.')]
final class TickGa4Command
{
    public function __construct(
        private readonly Ga4Store $store,
        private readonly ProjectRepository $projects,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Volitelný slug projektu s připojeným GA4.')] ?string $project = null,
        #[Option('Konec období v pásmu GA4 property (RRRR-MM-DD). Vyžaduje projekt.')] ?string $end = null,
    ): int {
        $targets = $this->store->connectedProjectIds();
        if ($project !== null) {
            $record = $this->projects->findBySlug($project);
            if ($record === null || $this->store->connection($record->id) === false) {
                $io->error('Projekt nemá přiřazenou GA4 property.');

                return Command::INVALID;
            }
            $targets = [$record->id];
        } elseif ($end !== null) {
            $io->error('Volba --end vyžaduje projekt.');

            return Command::INVALID;
        }
        $count = 0;
        try {
            if ($end !== null) {
                Ga4Period::parse($end);
            }
            foreach ($targets as $projectId) {
                $count += (int) $this->store->enqueue($projectId, $end, $this->bus);
            }
        } catch (\InvalidArgumentException $failure) {
            $io->error($failure->getMessage());

            return Command::INVALID;
        }

        $io->writeln(sprintf('Naplánované importy GA4: %d.', $count));

        return Command::SUCCESS;
    }
}
