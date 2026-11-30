<?php

declare(strict_types=1);

namespace App\ProductMetrics;

use App\Project\Project;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * @phpstan-type Definition array{unit:string,aggregation:'sum'|'end_of_day',dimensions:list<'platform'>}
 * @phpstan-type Definitions array<string,Definition>
 * @phpstan-type Receipt array{id:int,revision:int,created:bool}
 */
final class ProductMetricsStore
{
    public function __construct(private readonly Connection $db, private readonly ClockInterface $clock)
    {
    }

    public function supportsTimezone(string $timezone): bool
    {
        return IntakePayload::isTimezone($timezone)
            && $this->db->fetchOne('SELECT 1 FROM pg_timezone_names WHERE name = ?', [$timezone]) !== false;
    }

    /** @param Definitions $definitions */
    public function configure(Project $project, string $dataset, string $timezone, int $version, array $definitions): bool
    {
        return $this->db->transactional(function () use ($project, $dataset, $timezone, $version, $definitions): bool {
            $scope = [$project->id, $dataset];
            $this->db->executeStatement(
                'INSERT INTO product_metrics_dataset (project_id, dataset) VALUES (?, ?) ON CONFLICT DO NOTHING',
                $scope,
            );
            $this->db->executeQuery('SELECT 1 FROM product_metrics_dataset WHERE project_id = ? AND dataset = ? FOR UPDATE', $scope);

            $active = $this->activeDefinition(...$scope);
            if ($active !== false && $version <= (int) $active['definition_version']) {
                return $version === (int) $active['definition_version'] && $active['source_timezone'] === $timezone
                    && $definitions == json_decode($active['definitions'], true, flags: JSON_THROW_ON_ERROR);
            }
            $this->db->insert('product_metrics_definition', [
                'project_id' => $project->id, 'dataset' => $dataset,
                'definition_version' => $version, 'source_timezone' => $timezone,
                'definitions' => json_encode($definitions, JSON_THROW_ON_ERROR),
                'activated_at' => self::timestamp($this->clock->now()),
            ]);

            return true;
        });
    }

    public function rotateToken(Project $project, string $dataset): ?string
    {
        $token = 'pi_pm_'.bin2hex(random_bytes(32));
        $updated = $this->db->update('product_metrics_dataset',
            ['token_digest' => hash('sha256', $token)],
            ['project_id' => $project->id, 'dataset' => $dataset],
        );

        return $updated === 1 ? $token : null;
    }

    /** @param \Closure():IntakePayload $readPayload
     *  @return Receipt
     */
    public function receive(#[\SensitiveParameter] string $token, string $key, \Closure $readPayload): array
    {
        $tokenDigest = hash('sha256', $token);

        return $this->db->transactional(function () use ($tokenDigest, $key, $readPayload): array {
            $configuration = $this->db->fetchAssociative(
                'SELECT project_id, dataset FROM product_metrics_dataset WHERE token_digest = ? FOR UPDATE',
                [$tokenDigest],
            );
            if ($configuration === false) {
                throw new IntakeFailure(401, 'unauthorized');
            }

            if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {
                throw new IntakeFailure(400, 'invalid_idempotency_key');
            }

            $keyDigest = hash('sha256', $key);
            $payload = $readPayload();
            if ($payload->dataset !== $configuration['dataset']) {
                throw new IntakeFailure(403, 'dataset_forbidden');
            }

            $project = $configuration['project_id'];
            $scope = [$project, $payload->dataset];
            $digest = $payload->digest();
            $existing = $this->db->fetchAssociative(
                <<<'SQL'
                    SELECT s.id, s.revision, s.digest FROM product_metrics_receipt r
                    JOIN product_metrics_snapshot s USING (project_id, dataset)
                    WHERE r.project_id = ? AND r.dataset = ? AND r.key_digest = ? AND s.id = r.snapshot_id
                    SQL,
                [...$scope, $keyDigest],
            );
            if ($existing !== false) {
                if ($existing['digest'] !== $digest) {
                    throw new IntakeFailure(409, 'idempotency_conflict');
                }

                $this->db->executeStatement(
                    'UPDATE product_metrics_receipt SET received_at = GREATEST(received_at, ?) WHERE project_id = ? AND dataset = ? AND key_digest = ?',
                    [self::timestamp($this->clock->now()), ...$scope, $keyDigest],
                );

                return ['id' => (int) $existing['id'], 'revision' => (int) $existing['revision'], 'created' => false];
            }

            // Locking the dataset serializes receipts, corrections, and credential/configuration changes.
            $sameRevision = $this->db->fetchAssociative(
                <<<'SQL'
                    SELECT id, digest FROM product_metrics_snapshot
                    WHERE project_id = ? AND dataset = ? AND period_start = ? AND revision = ?
                    SQL,
                [...$scope, $payload->start, $payload->revision],
            );
            $now = $this->clock->now();
            if ($sameRevision === false) {
                $id = $this->save($project, $payload, $digest, $now);
            } else {
                if ($sameRevision['digest'] !== $digest) {
                    throw new IntakeFailure(409, 'revision_conflict');
                }
                $id = (int) $sameRevision['id'];
            }

            $this->db->insert('product_metrics_receipt', [
                'project_id' => $project, 'dataset' => $payload->dataset, 'key_digest' => $keyDigest,
                'snapshot_id' => $id, 'received_at' => self::timestamp($now),
            ]);

            return ['id' => $id, 'revision' => $payload->revision, 'created' => $sameRevision === false];
        });
    }

    private function save(string $project, IntakePayload $payload, string $digest, \DateTimeImmutable $now): int
    {
        $configuration = $this->activeDefinition($project, $payload->dataset);
        if ($configuration === false || $payload->definitionVersion !== (int) $configuration['definition_version']) {
            throw new IntakeFailure(422, 'unknown_definition_version');
        }
        if ($payload->timezone !== $configuration['source_timezone']
            || $payload->end > $now->setTimezone(new \DateTimeZone($payload->timezone))->format('Y-m-d')
        ) {
            throw new IntakeFailure(422, 'invalid_period');
        }

        /** @var Definitions $definitions */
        $definitions = json_decode($configuration['definitions'], true, flags: JSON_THROW_ON_ERROR);
        foreach ($payload->metrics as $metric) {
            $definition = $definitions[$metric['metric']] ?? null;
            if ($definition === null || $definition['unit'] !== $metric['unit']) {
                throw new IntakeFailure(422, 'unknown_metric');
            }
            if (isset($metric['dimensions']['platform']) && !in_array('platform', $definition['dimensions'], true)) {
                throw new IntakeFailure(422, 'invalid_dimension');
            }
        }

        $lastRevision = (int) $this->db->fetchOne(
            'SELECT MAX(revision) FROM product_metrics_snapshot WHERE project_id = ? AND dataset = ? AND period_start = ?',
            [$project, $payload->dataset, $payload->start],
        );
        if ($payload->revision !== $lastRevision + 1) {
            throw new IntakeFailure(409, 'revision_out_of_order');
        }

        return (int) $this->db->fetchOne(
            <<<'SQL'
                INSERT INTO product_metrics_snapshot (project_id, dataset, period_start, period_end,
                    definition_version, revision, completeness, digest, metrics, imported_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id
                SQL,
            [
                $project, $payload->dataset, $payload->start, $payload->end, $payload->definitionVersion,
                $payload->revision, $payload->completeness, $digest,
                json_encode($payload->metrics, JSON_THROW_ON_ERROR), self::timestamp($now),
            ],
        );
    }

    /** @return array{definition_version:mixed,source_timezone:string,definitions:string}|false */
    private function activeDefinition(string $project, string $dataset): array|false
    {
        return $this->db->fetchAssociative(
            <<<'SQL'
                SELECT definition_version, source_timezone, definitions FROM product_metrics_definition
                WHERE project_id = ? AND dataset = ? ORDER BY definition_version DESC LIMIT 1
                SQL,
            [$project, $dataset],
        );
    }

    private static function timestamp(\DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d\TH:i:s.uP');
    }
}
