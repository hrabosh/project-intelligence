<?php

declare(strict_types=1);

namespace App\ProductMetrics;

use App\Project\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:product-metrics:rotate-token', description: 'Vydá nový přístup k datasetu a zneplatní předchozí klíč.')]
final class RotateProductMetricsTokenCommand
{
    public function __construct(private readonly ProjectRepository $projects, private readonly ProductMetricsStore $store)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        #[Argument('Slug projektu.')] string $project,
        #[Argument('Identifikátor datasetu.')] string $dataset,
    ): int {
        $record = $this->projects->findBySlug($project);
        $token = $record === null || $record->isDemo ? null : $this->store->rotateToken($record, $dataset);
        if ($token === null) {
            $io->error('Dataset nebyl nalezen.');

            return Command::INVALID;
        }

        $output->writeln($token, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
