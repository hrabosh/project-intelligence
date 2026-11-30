<?php

declare(strict_types=1);

namespace App\Ga4;

use App\Project\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:ga4:configure', description: 'Přiřadí čtecí GA4 property a její klíčové události projektu.')]
final class ConfigureGa4Command
{
    public function __construct(private readonly ProjectRepository $projects, private readonly Ga4Store $store)
    {
    }

    /** @param list<string> $event */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Slug projektu.')] string $project,
        #[Argument('Číselné ID GA4 property.')] string $property,
        #[Argument('Časové pásmo GA4 property.')] string $timezone,
        #[Argument('Název proměnné prostředí s OAuth údaji.')] string $credentials,
        #[Option('Název klíčové události. Volbu lze opakovat.')] array $event = [],
    ): int {
        $record = $this->projects->findBySlug($project);
        if ($record === null || $record->isDemo) {
            $io->error('Zadejte existující projekt bez označení Demo.');

            return Command::INVALID;
        }
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $property)
            || !preg_match('/\AGA4_[A-Z0-9_]{1,76}\z/', $credentials)
            || !in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)
        ) {
            $io->error('Zkontrolujte ID property, její časové pásmo IANA a název proměnné GA4_.');

            return Command::INVALID;
        }

        $event = array_values(array_unique($event));
        if (count($event) > 10) {
            $io->error('Projekt může sledovat nejvýše 10 klíčových událostí.');

            return Command::INVALID;
        }
        foreach ($event as $name) {
            if (!preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,39}\z/', $name)) {
                $io->error('Název události má nejvýše 40 znaků a začíná písmenem. Dále může obsahovat písmena, číslice a podtržítka.');

                return Command::INVALID;
            }
        }

        sort($event, SORT_STRING);
        $this->store->configure($record, $property, $credentials, $timezone, $event);
        $io->success('Přiřazení GA4 bylo uloženo.');

        return Command::SUCCESS;
    }
}
