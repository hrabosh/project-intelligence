<?php

declare(strict_types=1);

namespace App\Operations;

use App\Project\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:operations:configure', description: 'Přiřadí projektu monitory Better Stack.')]
final class ConfigureOperationsCommand
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly OperationsStore $store,
    ) {
    }

    /** @param list<string> $monitorIds */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Slug projektu.')] string $project,
        #[Argument('Proměnná prostředí s tokenem, např. BETTER_STACK_SEVER.')] string $tokenEnv,
        #[Argument('ID přiřazených monitorů.')] array $monitorIds,
    ): int {
        $record = $this->projects->findBySlug($project);
        if ($record === null || !preg_match('/\ABETTER_STACK_[A-Z0-9_]{1,65}\z/', $tokenEnv)) {
            $io->error('Zadejte existující projekt a platný název proměnné BETTER_STACK_.');

            return Command::INVALID;
        }

        if ($record->isDemo) {
            $io->error('Pro skutečný účet použijte projekt bez označení Demo.');

            return Command::INVALID;
        }

        if ($monitorIds === []) {
            $io->error('Zadejte alespoň jedno ID monitoru.');

            return Command::INVALID;
        }

        foreach ($monitorIds as $id) {
            if (!preg_match('/\A[1-9][0-9]{0,18}\z/', $id)) {
                $io->error('ID monitoru musí být kladné desetinné číslo do 19 číslic.');

                return Command::INVALID;
            }
        }

        $monitorIds = array_values(array_unique($monitorIds));
        sort($monitorIds, SORT_STRING);
        $this->store->configure($record, $monitorIds, $tokenEnv);
        $io->success('Přiřazení monitorů bylo uloženo.');

        return Command::SUCCESS;
    }
}
