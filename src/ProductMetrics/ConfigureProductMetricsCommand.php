<?php

declare(strict_types=1);

namespace App\ProductMetrics;

use App\Project\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:product-metrics:configure', description: 'Přiřadí projektu dataset a definice produktových metrik.')]
final class ConfigureProductMetricsCommand
{
    public function __construct(private readonly ProjectRepository $projects, private readonly ProductMetricsStore $store)
    {
    }

    /** @param list<string> $metric */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Slug projektu.')] string $project,
        #[Argument('Identifikátor datasetu.')] string $dataset,
        #[Argument('Pásmo denních dat IANA.')] string $timezone,
        #[Argument('Kladná verze definic metrik.')] int $definitionVersion,
        #[Option('Definice metriky ve tvaru název:jednotka:agregace[:platform].')] array $metric = [],
    ): int {
        $record = $this->projects->findBySlug($project);
        if ($record === null || $record->isDemo) {
            $io->error('Zadejte existující projekt bez označení Demo.');

            return Command::INVALID;
        }
        if (!preg_match('/\A'.IntakePayload::NAME.'\z/', $dataset) || !$this->store->supportsTimezone($timezone)
            || !IntakePayload::isVersion($definitionVersion) || $metric === [] || count($metric) > 10
        ) {
            $io->error('Zadejte platný dataset, pásmo IANA, verzi a 1 až 10 definic metrik.');

            return Command::INVALID;
        }

        $definitions = [];
        foreach ($metric as $value) {
            $pattern = '/\A('.IntakePayload::NAME.'):('.IntakePayload::UNIT.'):(sum|end_of_day)(:platform)?\z/';
            if (!preg_match($pattern, $value, $parts) || isset($definitions[$parts[1]])) {
                $io->error('Definice musí mít unikátní název a tvar název:jednotka:agregace[:platform].');

                return Command::INVALID;
            }
            $definitions[$parts[1]] = [
                'unit' => $parts[2],
                'aggregation' => $parts[3] === 'sum' ? 'sum' : 'end_of_day',
                'dimensions' => isset($parts[4]) ? ['platform'] : [],
            ];
        }
        if (!$this->store->configure($record, $dataset, $timezone, $definitionVersion, $definitions)) {
            $io->error('Změna definic nebo časového pásma vyžaduje vyšší verzi.');

            return Command::INVALID;
        }

        $io->success('Dataset a jeho definice byly uloženy.');

        return Command::SUCCESS;
    }
}
