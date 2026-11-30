<?php

declare(strict_types=1);

namespace App\Operations;

use App\Project\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:operations:brief', description: 'Uloží denní přehled nebo vytvoří novou revizi.')]
final class WriteOperationsBriefCommand
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly OperationsScheduler $scheduler,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Slug projektu.')] string $project,
        #[Option('Místní datum ve formátu RRRR-MM-DD.')] ?string $date = null,
        #[Option('Vytvoří označenou revizi existujícího přehledu.')] bool $revise = false,
    ): int {
        $record = $this->projects->findBySlug($project);
        if ($record === null) {
            $io->error('Projekt neexistuje.');

            return Command::INVALID;
        }

        try {
            $created = $this->scheduler->writeBrief($record, $date, $revise);
        } catch (\InvalidArgumentException $error) {
            $io->error($error->getMessage());

            return Command::INVALID;
        }

        $io->writeln($created ? 'Denní přehled byl uložen.' : 'Žádný denní přehled se neuložil.');

        return Command::SUCCESS;
    }
}
