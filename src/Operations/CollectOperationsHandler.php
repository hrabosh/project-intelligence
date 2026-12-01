<?php

declare(strict_types=1);

namespace App\Operations;

use App\Source\CredentialVault;
use App\Source\SourceProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class CollectOperationsHandler
{
    public function __construct(
        private readonly OperationsStore $store,
        private readonly BetterStackClient $client,
        private readonly ClockInterface $clock,
        private readonly CredentialVault $vault,
    ) {
    }

    public function __invoke(CollectOperations $message): void
    {
        if (!$this->store->tryLock($message->projectId)) {
            throw new \RuntimeException('A collection is already running for this project.');
        }

        try {
            $this->collect($message);
        } finally {
            $this->store->unlock($message->projectId);
        }
    }

    private function collect(CollectOperations $message): void
    {
        $run = $this->store->pendingRun($message);
        if ($run === false) {
            return;
        }

        $configuration = $this->store->configuration($message->projectId);
        $now = $this->clock->now();
        $through = new \DateTimeImmutable($run['scheduled_at']);
        if ($configuration === false || $configuration['generation'] !== $run['generation'] || $through < $now->modify('-15 minutes')) {
            $this->store->stopRun($message, 'superseded');

            return;
        }

        $attempt = $this->store->lastAttempt($message->projectId, $run['generation']);
        if ($attempt !== false && (
            new \DateTimeImmutable($attempt['scheduled_at']) > $through
            || ($attempt['retry_at'] !== null && new \DateTimeImmutable($attempt['retry_at']) > $now)
        )) {
            $this->store->stopRun($message, 'superseded');

            return;
        }

        $from = $through->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0)->modify('-6 days');
        $this->store->markStarted($message, $now, $from, $through);

        $variable = $configuration['token_env'];
        $token = $this->vault->readManaged($message->projectId, SourceProvider::BetterStack, $variable)
            ?? (preg_match('/\ABETTER_STACK_[A-Z0-9_]+\z/', $variable) ? getenv($variable) : false);
        if ($token === false || trim($token) === '') {
            $this->store->stopRun($message, 'configuration', $now->modify('+1 hour'));

            return;
        }

        /** @var non-empty-list<string> $monitorIds */
        $monitorIds = json_decode($configuration['monitor_ids'], true, flags: JSON_THROW_ON_ERROR);
        try {
            $payload = $this->client->fetch($monitorIds, trim($token), $from, $through);
        } catch (CollectionFailure $failure) {
            $retryAt = $failure->retryAt;
            if ($failure->reason === 'configuration') {
                $retryAt ??= $this->clock->now()->modify('+1 hour');
            } elseif ($failure->reason === 'rate_limited') {
                $retryAt ??= $this->clock->now()->modify('+5 minutes');
            }

            $this->store->stopRun($message, $failure->reason, $retryAt);

            return;
        }

        $this->store->saveSuccess($message, $run['generation'], $from, $through, $payload);
    }
}
