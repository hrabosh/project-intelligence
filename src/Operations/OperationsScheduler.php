<?php

declare(strict_types=1);

namespace App\Operations;

use App\Project\Project;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class OperationsScheduler
{
    public function __construct(
        private readonly OperationsStore $store,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return array{queued:int,briefs:int} */
    public function tick(?Project $project = null): array
    {
        $projects = $project !== null ? [$project] : array_map(
            static fn (array $row): Project => new Project(
                $row['id'],
                $row['slug'],
                $row['name'],
                $row['timezone'],
                (bool) $row['is_demo'],
            ),
            $this->store->connectedProjects(),
        );

        $now = $this->clock->now();
        $slot = $now->setTimestamp(intdiv($now->getTimestamp(), 300) * 300);
        $queued = 0;
        $briefs = 0;
        foreach ($projects as $item) {
            $queued += (int) $this->store->enqueue($item, $slot, $this->bus);
            $briefs += (int) $this->writeBrief($item);
        }

        return ['queued' => $queued, 'briefs' => $briefs];
    }

    public function writeBrief(Project $project, ?string $date = null, bool $revise = false): bool
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone($project->timezone));
        $latestDue = $now < $now->setTime(8, 0) ? $now->modify('-1 day') : $now;
        $date ??= $latestDue->format('Y-m-d');
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $now->getTimezone());
        if ($day === false || $day->format('Y-m-d') !== $date || $day > $latestDue->setTime(0, 0)) {
            throw new \InvalidArgumentException('Zadejte platné místní datum souhrnu, nejvýše poslední splatný den.');
        }

        $deadline = $day->setTime(8, 5);
        $latestEvidenceAt = $revise ? $day->modify('tomorrow')->modify('-1 microsecond') : $deadline;
        $cutoff = min($now, $latestEvidenceAt);

        return $this->store->saveBrief($project, $date, $revise, function () use ($project, $deadline, $cutoff): ?array {
            $configuration = $this->store->configuration($project->id);
            if ($configuration === false || new \DateTimeImmutable($configuration['configured_at']) > $cutoff) {
                return null;
            }

            $snapshot = $this->store->latestSuccess($project->id, $configuration['generation'], $cutoff);
            $attempt = $this->store->lastAttempt($project->id, $configuration['generation'], $cutoff);
            $latestFailed = $attempt !== false && $attempt['outcome'] !== 'success';
            $fresh = $snapshot !== null && !$latestFailed
                && new \DateTimeImmutable($snapshot['window_end']) >= $cutoff->modify('-15 minutes');

            if (!$fresh && $cutoff < $deadline) {
                return null;
            }

            if (!$fresh) {
                return [
                    'outcome' => 'partial',
                    'snapshot_id' => $snapshot['id'] ?? null,
                    'observations' => [$latestFailed
                        ? 'Poslední pokus o import selhal. Úplné podklady z tohoto pokusu chybí.'
                        : 'V době sestavení chyběl čerstvý úplný import.'],
                ];
            }

            /** @var list<array{status:string}> $monitors */
            $monitors = $snapshot['payload']['monitors'];
            $down = count(array_filter($monitors, static fn (array $monitor): bool => $monitor['status'] === 'down'));

            return [
                'outcome' => 'complete',
                'snapshot_id' => $snapshot['id'],
                'observations' => [
                    sprintf('Podklady uvádějí stav „down“ u %d z %d přiřazených monitorů.', $down, count($monitors)),
                    sprintf('Ve sledovaném období zdroj eviduje %d zahájených potvrzených incidentů.', count($snapshot['payload']['incidents'])),
                ],
            ];
        });
    }
}
