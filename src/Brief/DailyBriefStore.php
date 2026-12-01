<?php

declare(strict_types=1);

namespace App\Brief;

use App\ProductMetrics\ProductMetricsRead;
use App\Project\Project;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @phpstan-import-type BriefSource from ProductMetricsRead
 * @phpstan-import-type BriefInput from BriefEvidence
 * @phpstan-import-type Presentation from BriefPresentation
 */
final class DailyBriefStore
{
    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly ProductMetricsRead $productMetrics,
    ) {
    }

    /** @return list<array{id:string,timezone:string}> */
    public function connectedProjects(): array
    {
        return $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT p.id, p.timezone FROM project p WHERE NOT p.is_demo AND (
                    EXISTS (SELECT 1 FROM better_stack_connection b WHERE b.project_id = p.id)
                    OR EXISTS (SELECT 1 FROM search_console_connection s WHERE s.project_id = p.id)
                    OR EXISTS (SELECT 1 FROM ga4_connection a WHERE a.project_id = p.id)
                    OR EXISTS (SELECT 1 FROM product_metrics_dataset m WHERE m.project_id = p.id)
                ) ORDER BY p.id
                SQL,
        );
    }

    public function enqueue(string $projectId, \DateTimeImmutable $cutoff, MessageBusInterface $bus): bool
    {
        return $this->db->transactional(function () use ($projectId, $cutoff, $bus): bool {
            $id = $this->db->fetchOne(
                <<<'SQL'
                    INSERT INTO daily_brief_run (project_id, local_date, project_timezone, cutoff_at, search_generation, ga4_generation)
                    VALUES (?, ?, ?, ?, (SELECT generation FROM search_console_connection WHERE project_id = ?),
                        (SELECT generation FROM ga4_connection WHERE project_id = ?))
                    ON CONFLICT (project_id, local_date) DO NOTHING
                    RETURNING id
                    SQL,
                [$projectId, $cutoff->format('Y-m-d'), $cutoff->getTimezone()->getName(), $cutoff->format(DATE_ATOM), $projectId, $projectId],
            );
            if ($id === false) {
                return false;
            }

            $bus->dispatch(new GenerateDailyBrief($projectId, (int) $id));

            return true;
        });
    }

    /** @return array{local_date:string,project_timezone:string,cutoff_at:string,search_generation:?string,ga4_generation:?string,is_demo:mixed}|false */
    public function pending(GenerateDailyBrief $job): array|false
    {
        return $this->db->fetchAssociative(
            <<<'SQL'
                SELECT b.local_date, b.project_timezone, b.cutoff_at, b.search_generation, b.ga4_generation, p.is_demo
                FROM daily_brief_run b INNER JOIN project p ON p.id = b.project_id
                WHERE b.project_id = ? AND b.id = ? AND b.status = 'queued'
                SQL,
            [$job->projectId, $job->runId],
        );
    }

    /**
     * @param array{input:BriefInput,ops_id:?int,search_id:?int,ga4_id:?int,product_metrics:list<BriefSource>} $evidence
     * @param array<string,mixed> $modelInput
     * @param Presentation $fallback
     */
    public function claim(
        GenerateDailyBrief $job,
        array $evidence,
        array $modelInput,
        array $fallback,
        BriefSettings $settings,
        bool $isDemo,
    ): ?int {
        $slot = null;
        try {
            return $this->db->transactional(function () use ($job, $evidence, $modelInput, $fallback, $settings, $isDemo, &$slot): ?int {
                $this->lockBudget();
                $now = $this->clock->now();
                $this->expireAt($now);
                if ($this->pending($job) === false) {
                    return null;
                }

                $budgetDay = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
                $reason = match (true) {
                    !$settings->enabled || $isDemo => 'disabled',
                    $evidence['input']['findings'] === [] => 'no_evidence',
                    default => $this->reservationBlocker($settings, $budgetDay, $now),
                };
                if ($reason === null) {
                    $slot = $this->acquireSlot($settings->maxConcurrent);
                    if ($slot === null) {
                        $reason = 'capacity';
                    }
                }

                $json = self::json($modelInput);
                $updates = [
                    'ops_snapshot_id' => $evidence['ops_id'],
                    'search_snapshot_id' => $evidence['search_id'],
                    'ga4_snapshot_id' => $evidence['ga4_id'],
                    'input_version' => BriefEvidence::INPUT_VERSION,
                    'input_digest' => hash('sha256', $json),
                    'model_input' => $json,
                    'prompt_version' => BriefPricing::PROMPT_VERSION,
                    'presentation' => self::json($fallback),
                ];
                if ($reason === null) {
                    $updates += [
                        'status' => 'running',
                        'provider' => BriefPricing::PROVIDER,
                        'model' => BriefPricing::MODEL,
                        'price_version' => BriefPricing::PRICE_VERSION,
                        'budget_day' => $budgetDay,
                        'reserved_micros' => BriefPricing::reserveMicros(),
                        'lease_until' => self::time($now->modify('+2 minutes')),
                    ];
                } else {
                    $updates += ['status' => 'fallback', 'reason' => $reason, 'finished_at' => self::time($now)];
                }

                $this->db->update('daily_brief_run', $updates, $this->key($job, 'queued'));
                foreach ($evidence['product_metrics'] as $source) {
                    $this->db->insert('daily_brief_product_metrics', $source + [
                        'project_id' => $job->projectId, 'brief_id' => $job->runId,
                    ]);
                }

                return $slot;
            });
        } catch (\Throwable $failure) {
            if ($slot !== null) {
                $this->releaseSlot($slot);
            }

            throw $failure;
        }
    }

    public function hasLiveReservation(GenerateDailyBrief $job): bool
    {
        return $this->db->fetchOne(
            "SELECT 1 FROM daily_brief_run WHERE project_id = ? AND id = ? AND status = 'running' AND lease_until > ?",
            [$job->projectId, $job->runId, self::time($this->clock->now()->modify('+20 seconds'))],
        ) !== false;
    }

    public function releaseSlot(int $slot): void
    {
        $this->db->executeQuery('SELECT pg_advisory_unlock(4022, ?)', [$slot]);
    }

    /** @param Presentation|null $presentation */
    public function finish(GenerateDailyBrief $job, ModelResult $result, ?array $presentation): void
    {
        $this->db->transactional(function () use ($job, $result, $presentation): void {
            $this->lockBudget();
            $now = $this->clock->now();
            $this->expireAt($now);
            $reason = $presentation !== null ? null : match ($result->status) {
                'timeout', 'unavailable', 'configuration' => $result->status,
                default => 'invalid_output',
            };
            $updates = [
                'status' => $reason === null ? 'ai' : 'fallback',
                'reason' => $reason,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'latency_ms' => $result->latencyMs,
                'cost_micros' => match (true) {
                    !$result->requestSent => 0,
                    $result->inputTokens === null || $result->outputTokens === null => null,
                    default => BriefPricing::estimateMicros($result->inputTokens, $result->outputTokens),
                },
                'finished_at' => self::time($now),
            ];
            if ($presentation !== null) {
                $updates['presentation'] = self::json($presentation);
            }
            if ($reason !== 'timeout' && $reason !== 'unavailable') {
                $updates['lease_until'] = null;
            }

            $this->db->update('daily_brief_run', $updates, $this->key($job, 'running'));
        });
    }

    public function expire(): void
    {
        $this->db->transactional(function (): void {
            $this->lockBudget();
            $this->expireAt($this->clock->now());
        });
    }

    /** @return array<string,mixed>|null */
    public function latest(Project $project): ?array
    {
        $row = $this->db->fetchAssociative(
            <<<'SQL'
                SELECT id, local_date, project_timezone, status, reason, presentation, provider, model, prompt_version,
                    input_version, ga4_snapshot_id, price_version, input_tokens, output_tokens, latency_ms, cost_micros, lease_until
                FROM daily_brief_run WHERE project_id = ? AND status <> 'queued'
                ORDER BY local_date DESC LIMIT 1
                SQL,
            [$project->id],
        );
        if ($row === false) {
            return null;
        }

        if ($row['status'] === 'running' && new \DateTimeImmutable($row['lease_until']) <= $this->clock->now()) {
            $row['status'] = 'fallback';
            $row['reason'] = 'interrupted';
        }

        $row['presentation'] = json_decode($row['presentation'], true, flags: JSON_THROW_ON_ERROR);
        $row['product_metrics'] = $this->productMetrics->forBrief($project, (int) $row['id']);

        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function history(Project $project): array
    {
        return $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT local_date, project_timezone, status, finished_at, ops_snapshot_id, search_snapshot_id, ga4_snapshot_id
                FROM daily_brief_run
                WHERE project_id = ? AND status IN ('ai', 'fallback')
                ORDER BY local_date DESC LIMIT 15
                SQL,
            [$project->id],
        );
    }

    private function reservationBlocker(BriefSettings $settings, string $day, \DateTimeImmutable $now): ?string
    {
        // The budget is application-wide across projects. An uncertain attempt retains its full reservation.
        $spent = (int) $this->db->fetchOne(
            <<<'SQL'
                SELECT COALESCE(SUM(COALESCE(cost_micros, reserved_micros)), 0)
                FROM daily_brief_run WHERE budget_day = ? AND reserved_micros IS NOT NULL
                SQL,
            [$day],
        );
        if ($settings->dailyBudgetMicros - $spent < BriefPricing::reserveMicros()) {
            return 'budget';
        }

        $active = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM daily_brief_run WHERE lease_until > ?',
            [self::time($now)],
        );

        return $active >= $settings->maxConcurrent ? 'capacity' : null;
    }

    private function acquireSlot(int $limit): ?int
    {
        // Session locks cover pauses in a worker and release when its DB session closes.
        for ($slot = 1; $slot <= min(32, $limit); ++$slot) {
            if ((bool) $this->db->fetchOne('SELECT pg_try_advisory_lock(4022, ?)', [$slot])) {
                return $slot;
            }
        }

        return null;
    }

    private function expireAt(\DateTimeImmutable $now): void
    {
        $this->db->executeStatement(
            'UPDATE daily_brief_run SET status = \'fallback\', reason = \'interrupted\', finished_at = ?'
            .' WHERE status = \'running\' AND lease_until <= ?',
            [self::time($now), self::time($now)],
        );
    }

    private function lockBudget(): void
    {
        $this->db->executeQuery('SELECT pg_advisory_xact_lock(4021, 1)');
    }

    /** @return array{project_id:string,id:int,status:string} */
    private function key(GenerateDailyBrief $job, string $status): array
    {
        return ['project_id' => $job->projectId, 'id' => $job->runId, 'status' => $status];
    }

    private static function time(\DateTimeImmutable $timestamp): string
    {
        return $timestamp->format('Y-m-d\TH:i:s.uP');
    }

    /** @param array<string,mixed> $data */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
