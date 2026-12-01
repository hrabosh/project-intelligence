<?php

declare(strict_types=1);

namespace App\SearchConsole;

use App\Source\CredentialVault;
use App\Source\SourceProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class CollectSearchConsoleHandler
{
    public function __construct(
        private readonly SearchConsoleStore $store,
        private readonly SearchConsoleImport $import,
        private readonly ClockInterface $clock,
        private readonly CredentialVault $vault,
    ) {
    }

    public function __invoke(CollectSearchConsole $message): void
    {
        if (!$this->store->tryLock($message->projectId)) {
            throw new \RuntimeException('A Search Console import is already running for this project.');
        }

        try {
            $this->collect($message);
        } finally {
            $this->store->unlock($message->projectId);
        }
    }

    private function collect(CollectSearchConsole $message): void
    {
        $run = $this->store->pending($message);
        if ($run === false) {
            return;
        }

        $configuration = $this->store->connection($message->projectId);
        $now = $this->clock->now();
        if ($configuration === false
            || $configuration['generation'] !== $run['generation']
            || $this->store->isDeferred($message->projectId, $run['generation'])
            || ($run['scheduled_day'] !== null && $run['scheduled_day'] < SearchConsolePeriod::sourceDate($now)->format('Y-m-d'))
        ) {
            $this->store->fail($message, 'superseded');

            return;
        }

        $this->store->start($message);
        /** @var array<string,string> $filters */
        $filters = json_decode($configuration['filters'], true, flags: JSON_THROW_ON_ERROR);

        try {
            $result = $this->import->fetch(
                $configuration['property'],
                $configuration['credential_env'],
                $configuration['search_type'],
                $filters,
                $run['requested_end'],
                $run['scheduled_day'] === null,
                $this->vault->readManaged($message->projectId, SourceProvider::SearchConsole, $configuration['credential_env']),
            );
        } catch (SearchConsoleFailure $failure) {
            $retryAt = $failure->retryAt;
            if ($failure->reason === 'rate_limited') {
                $retryAt ??= $this->clock->now()->modify('+1 hour');
            }
            $this->store->fail($message, $failure->reason, $retryAt);

            return;
        }

        $this->store->save($message, $configuration, $result['current'], $result['previous'], $result['payload']);
    }
}
