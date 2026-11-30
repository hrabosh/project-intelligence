<?php

declare(strict_types=1);

namespace App\SearchConsole;

use App\Project\ProjectRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:search-console:configure', description: 'Přiřadí projektu property v Google Search Console.')]
final class ConfigureSearchConsoleCommand
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly SearchConsoleStore $store,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Slug projektu.')] string $project,
        #[Argument('Přesná property podle Search Console.')] string $property,
        #[Argument('Proměnná prostředí s konfigurací pro čtecí OAuth.')] string $credentialEnv,
        #[Option('Typ vyhledávání web, image, video nebo news.')] string $searchType = 'web',
        #[Option('Kód země podle ISO 3166-1 alpha-3.')] ?string $country = null,
        #[Option('Zařízení DESKTOP, MOBILE nebo TABLET.')] ?string $device = null,
    ): int {
        $record = $this->projects->findBySlug($project);
        if ($record === null || $record->isDemo) {
            $io->error('Zadejte existující projekt bez označení Demo.');

            return Command::INVALID;
        }

        $searchType = strtolower($searchType);
        $country = $country === null ? null : strtoupper($country);
        $device = $device === null ? null : strtoupper($device);
        if (!self::isProperty($property)
            || !preg_match('/\ASEARCH_CONSOLE_[A-Z0-9_]{1,65}\z/', $credentialEnv)
            || !in_array($searchType, ['web', 'image', 'video', 'news'], true)
            || ($country !== null && !preg_match('/\A[A-Z]{3}\z/', $country))
            || ($device !== null && !in_array($device, ['DESKTOP', 'MOBILE', 'TABLET'], true))
        ) {
            $io->error('Zkontrolujte property, název čtecí proměnné SEARCH_CONSOLE_, typ vyhledávání a filtry.');

            return Command::INVALID;
        }

        $filters = array_filter(['country' => $country, 'device' => $device], static fn (?string $value): bool => $value !== null);
        $this->store->configure($record, $property, $credentialEnv, $searchType, $filters);
        $io->success('Nastavení Search Console bylo uloženo.');

        return Command::SUCCESS;
    }

    private static function isProperty(string $property): bool
    {
        if (strlen($property) > 2048 || preg_match('/[\x00-\x20\x7f]/', $property)) {
            return false;
        }

        if (str_starts_with($property, 'sc-domain:')) {
            return filter_var(substr($property, 10), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
        }

        $url = parse_url($property);

        return $url !== false
            && isset($url['host'], $url['scheme'])
            && in_array($url['scheme'], ['http', 'https'], true)
            && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment']);
    }
}
