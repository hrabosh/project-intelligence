<?php

declare(strict_types=1);

namespace App\Operations;

use App\Project\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:operations:tick', description: 'Naplánuje importy a uloží splatné denní přehledy.')]
final class TickOperationsCommand
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly OperationsScheduler $scheduler,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Slug konkrétního projektu.')] ?string $project = null,
    ): int {
        $record = $project === null ? null : $this->projects->findBySlug($project);
        if ($project !== null && $record === null) {
            $io->error('Projekt neexistuje.');

            return Command::INVALID;
        }

        $count = $this->scheduler->tick($record);
        $io->writeln(sprintf('Naplánované importy: %d. Uložené denní přehledy: %d.', $count['queued'], $count['briefs']));

        return Command::SUCCESS;
    }
}
