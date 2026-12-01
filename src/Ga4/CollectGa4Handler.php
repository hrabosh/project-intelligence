<?php

declare(strict_types=1);

namespace App\Ga4;

use App\Google\GoogleReadFailure;
use App\Source\CredentialVault;
use App\Source\SourceProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class CollectGa4Handler
{
    public function __construct(
        private readonly Ga4Store $store,
        private readonly Ga4Client $client,
        private readonly ClockInterface $clock,
        private readonly CredentialVault $vault,
    ) {
    }

    public function __invoke(CollectGa4 $message): void
    {
        if (!$this->store->tryLock($message->projectId)) {
            throw new \RuntimeException('A GA4 import is already running for this project.');
        }

        try {
            $this->collect($message);
        } finally {
            $this->store->unlock($message->projectId);
        }
    }

    private function collect(CollectGa4 $message): void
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
            || ($run['scheduled_day'] !== null && $run['scheduled_day'] < $now->setTimezone(new \DateTimeZone($configuration['source_timezone']))->format('Y-m-d'))
        ) {
            $this->store->fail($message, 'superseded');

            return;
        }

        $this->store->start($message);
        /** @var list<string> $events */
        $events = json_decode($configuration['events'], true, flags: JSON_THROW_ON_ERROR);
        [$current, $previous] = Ga4Period::pair($run['requested_end']);

        try {
            $payload = $this->client->collect(
                $configuration['property'],
                $configuration['credential_env'],
                $configuration['source_timezone'],
                $events,
                $current,
                $previous,
                $this->vault->readManaged($message->projectId, SourceProvider::Ga4, $configuration['credential_env']),
            );
        } catch (GoogleReadFailure $failure) {
            $retryAt = $failure->retryAt;
            if ($failure->reason === 'rate_limited') {
                $retryAt ??= $this->clock->now()->modify('+1 hour');
            }
            $this->store->fail($message, $failure->reason, $retryAt);

            return;
        }

        $this->store->save($message, $configuration, $current, $previous, $payload);
    }
}
