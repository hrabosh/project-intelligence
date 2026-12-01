<?php

declare(strict_types=1);

namespace App\Source;

use App\Ga4\Ga4Period;
use App\Ga4\Ga4Store;
use App\Operations\OperationsStore;
use App\Project\Project;
use App\SearchConsole\SearchConsoleClient;
use App\SearchConsole\SearchConsoleStore;
use Doctrine\DBAL\Connection;

final class SourceSettings
{
    public const array SEARCH_TYPES = ['web', 'image', 'video', 'news'];
    public const array DEVICES = ['', 'DESKTOP', 'MOBILE', 'TABLET'];

    public function __construct(
        private readonly Connection $db,
        private readonly CredentialVault $vault,
        private readonly OperationsStore $operations,
        private readonly SearchConsoleStore $search,
        private readonly Ga4Store $ga4,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->vault->isEnabled();
    }

    /** @return array<string,array{label:string,mode:string,values:array<string,string>}> */
    public function view(Project $project): array
    {
        $operations = $this->operations->configuration($project->id);
        $search = $this->search->connection($project->id);
        $filters = $search === false ? [] : json_decode($search['filters'], true, flags: JSON_THROW_ON_ERROR);
        $ga4 = $this->ga4->connection($project->id);

        return [
            SourceProvider::BetterStack->value => $this->entry(SourceProvider::BetterStack, $operations['token_env'] ?? null, [
                'monitors' => $operations === false ? '' : implode(', ', json_decode($operations['monitor_ids'], true, flags: JSON_THROW_ON_ERROR)),
            ]),
            SourceProvider::SearchConsole->value => $this->entry(SourceProvider::SearchConsole, $search['credential_env'] ?? null, [
                'property' => $search['property'] ?? '',
                'type' => $search['search_type'] ?? 'web',
                'country' => $filters['country'] ?? '',
                'device' => $filters['device'] ?? '',
            ]),
            SourceProvider::Ga4->value => $this->entry(SourceProvider::Ga4, $ga4['credential_env'] ?? null, [
                'property' => $ga4['property'] ?? '',
                'timezone' => $ga4['source_timezone'] ?? $project->timezone,
                'events' => $ga4 === false ? '' : implode(', ', json_decode($ga4['events'], true, flags: JSON_THROW_ON_ERROR)),
            ]),
        ];
    }

    /** @param array<string,mixed> $fields */
    public function save(Project $project, SourceProvider $source, #[\SensitiveParameter] array $fields): void
    {
        if (!$this->vault->isEnabled()) {
            throw new \InvalidArgumentException('Nejdřív nastavte šifrovací klíč instalace.');
        }

        $secret = $source === SourceProvider::BetterStack ? self::betterStackToken($fields) : self::googleCredential($fields);
        $this->db->transactional(function () use ($project, $source, $fields, $secret): void {
            $reference = $secret === null ? $this->existingManagedReference($project, $source) : CredentialVault::newReference();
            match ($source) {
                SourceProvider::BetterStack => $this->saveBetterStack($project, $fields, $reference),
                SourceProvider::SearchConsole => $this->saveSearchConsole($project, $fields, $reference),
                SourceProvider::Ga4 => $this->saveGa4($project, $fields, $reference),
            };
            // The source store holds its worker's project lock for the enclosing transaction.
            if ($secret !== null) {
                $this->vault->save($project->id, $source, $reference, $secret);
            }
        });
    }

    private function existingManagedReference(Project $project, SourceProvider $source): string
    {
        match ($source) {
            SourceProvider::BetterStack => $this->operations->lockConfiguration($project->id),
            SourceProvider::SearchConsole => $this->search->lockConfiguration($project->id),
            SourceProvider::Ga4 => $this->ga4->lockConfiguration($project->id),
        };
        $reference = $this->currentReference($project, $source);
        if ($reference === null || $this->vault->readManaged($project->id, $source, $reference) === null) {
            throw new \InvalidArgumentException('Vyplňte přístupové údaje pro tento zdroj.');
        }

        return $reference;
    }

    private function currentReference(Project $project, SourceProvider $source): ?string
    {
        return match ($source) {
            SourceProvider::BetterStack => $this->operations->configuration($project->id)['token_env'] ?? null,
            SourceProvider::SearchConsole => $this->search->connection($project->id)['credential_env'] ?? null,
            SourceProvider::Ga4 => $this->ga4->connection($project->id)['credential_env'] ?? null,
        };
    }

    /** @param array<string,string> $values
     *  @return array{label:string,mode:string,values:array<string,string>}
     */
    private function entry(SourceProvider $source, ?string $reference, array $values): array
    {
        $mode = $reference === null ? 'missing' : (CredentialVault::isManaged($reference) ? 'managed' : 'environment');

        return ['label' => $source->label(), 'mode' => $mode, 'values' => $values];
    }

    /** @param array<string,mixed> $fields */
    private function saveBetterStack(Project $project, #[\SensitiveParameter] array $fields, string $reference): void
    {
        $monitors = self::list(self::field($fields, 'monitors', 4096));
        if ($monitors === []) {
            throw new \InvalidArgumentException('Zadejte alespoň jedno ID monitoru.');
        }
        foreach ($monitors as $id) {
            if (!preg_match('/\A[1-9][0-9]{0,18}\z/', $id)) {
                throw new \InvalidArgumentException('ID monitoru musí být kladné desetinné číslo do 19 číslic.');
            }
        }
        $this->operations->configure($project, $monitors, $reference);
    }

    /** @param array<string,mixed> $fields */
    private function saveSearchConsole(Project $project, #[\SensitiveParameter] array $fields, string $reference): void
    {
        $property = self::field($fields, 'property', 2048);
        $type = self::field($fields, 'type', 10);
        $country = strtoupper(self::field($fields, 'country', 3));
        $device = self::field($fields, 'device', 10);
        if (!SearchConsoleClient::isProperty($property) || !in_array($type, self::SEARCH_TYPES, true)
            || !in_array($device, self::DEVICES, true) || ($country !== '' && !preg_match('/\A[A-Z]{3}\z/', $country))
        ) {
            throw new \InvalidArgumentException('Zkontrolujte property, typ vyhledávání a filtry.');
        }
        $filters = array_filter(['country' => $country, 'device' => $device], static fn (string $value): bool => $value !== '');
        $this->search->configure($project, $property, $reference, $type, $filters);
    }

    /** @param array<string,mixed> $fields */
    private function saveGa4(Project $project, #[\SensitiveParameter] array $fields, string $reference): void
    {
        $property = self::field($fields, 'property', 20);
        $timezone = self::field($fields, 'timezone', 80);
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $property) || !Ga4Period::isTimezone($timezone)) {
            throw new \InvalidArgumentException('Zkontrolujte číselné ID a časové pásmo GA4 property.');
        }
        $events = self::list(self::field($fields, 'events', 512));
        if (count($events) > 10) {
            throw new \InvalidArgumentException('Projekt může sledovat nejvýše 10 klíčových událostí.');
        }
        foreach ($events as $event) {
            if (!preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,39}\z/', $event)) {
                throw new \InvalidArgumentException('Název události začíná písmenem a může obsahovat písmena, číslice a podtržítka.');
            }
        }
        $this->ga4->configure($project, $property, $reference, $timezone, $events);
    }

    /** @param array<string,mixed> $fields */
    private static function betterStackToken(#[\SensitiveParameter] array $fields): ?string
    {
        $token = self::field($fields, 'api_token', 2048);
        if ($token !== '' && !preg_match('/\A[\x21-\x7e]+\z/', $token)) {
            throw new \InvalidArgumentException('Zkontrolujte formát týmového tokenu Incidents.');
        }

        return $token !== '' ? $token : null;
    }

    /** @param array<string,mixed> $fields */
    private static function googleCredential(#[\SensitiveParameter] array $fields): ?string
    {
        $credential = [];
        foreach (['client_id', 'client_secret', 'refresh_token'] as $name) {
            $value = self::field($fields, $name, 2048);
            if ($value !== '') {
                if (!preg_match('/\A[\x21-\x7e]+\z/', $value)) {
                    throw new \InvalidArgumentException('Zkontrolujte formát přístupových údajů Google.');
                }
                $credential[$name] = $value;
            }
        }
        if ($credential === []) {
            return null;
        }
        if (count($credential) !== 3) {
            throw new \InvalidArgumentException('Zadejte všechna tři pole OAuth nebo ponechte všechna prázdná.');
        }

        return json_encode($credential, JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $fields */
    private static function field(#[\SensitiveParameter] array $fields, string $name, int $maxLength): string
    {
        $value = $fields[$name] ?? '';
        if (!is_string($value) || strlen($value) > $maxLength || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new \InvalidArgumentException('Zkontrolujte formát a délku polí.');
        }

        return trim($value);
    }

    /** @return list<string> */
    private static function list(string $field): array
    {
        $values = array_values(array_unique(preg_split('/[\s,]+/', $field, flags: PREG_SPLIT_NO_EMPTY) ?: []));
        sort($values, SORT_STRING);

        return $values;
    }
}
