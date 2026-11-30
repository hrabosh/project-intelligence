<?php

declare(strict_types=1);

namespace App\Recommendation;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:recommendations:sync', description: 'Propojí hotové denní přehledy s historií doporučení.')]
final class SyncRecommendationsCommand
{
    public function __construct(private readonly RecommendationTracker $tracker)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $count = $this->tracker->sync();
        $io->writeln(sprintf('Zpracované denní přehledy pro doporučení: %d.', $count));

        return Command::SUCCESS;
    }
}
