<?php

declare(strict_types=1);

namespace App\Tests;

use App\Recommendation\RecommendationSignals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Monitor from RecommendationSignals
 * @phpstan-import-type OperationsSnapshot from RecommendationSignals
 * @phpstan-import-type SearchSnapshot from RecommendationSignals
 * @phpstan-import-type Signal from RecommendationSignals
 */
final class RecommendationSignalsTest extends TestCase
{
    public function testAddingOtherMonitorsKeepsAvailabilitySubject(): void
    {
        $first = self::operations([
            self::monitor('2', 'down', '2026-11-29T13:23:00Z'),
        ]);
        $larger = self::operations([
            self::monitor('2', 'down', '2026-11-29T13:24:00Z'),
            self::monitor('10', 'up', '2026-11-29T13:31:00Z'),
            self::monitor('02', 'up', '2026-11-29T13:26:00Z'),
        ], id: 2);
        $larger['payload'] = json_encode($larger['payload'], JSON_THROW_ON_ERROR);
        [$original] = self::availability(RecommendationSignals::read($first, null));
        $expanded = self::availability(RecommendationSignals::read($larger, null));

        self::assertCount(3, $expanded);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $original['subject']);
        self::assertSame($original['subject'], $expanded[2]['subject']);
        self::assertNotSame($original['subject'], $expanded[0]['subject']);
        self::assertNotSame($original['subject'], $expanded[1]['subject']);
        self::assertSame([false, false, true], array_column($expanded, 'active'));
    }

    public function testRepeatedIncidentSubjectUsesTheAssignedMonitorSet(): void
    {
        $first = self::operations([
            self::monitor('2', 'down', '2026-11-29T13:23:00Z'),
            self::monitor('10', 'paused', null),
        ]);
        $second = self::operations([
            self::monitor('10', 'up', '2026-11-29T13:30:00Z'),
            self::monitor('2', 'up', '2026-11-29T13:31:00Z'),
        ]);
        $outsideScope = self::operations([self::monitor('2', 'down', '2026-11-29T13:23:00Z')]);
        $original = self::byTopic(RecommendationSignals::read($first, null));
        $reordered = self::byTopic(RecommendationSignals::read($second, null));
        $changed = self::byTopic(RecommendationSignals::read($outsideScope, null));

        self::assertSame($original['repeated_incidents']['subject'], $reordered['repeated_incidents']['subject']);
        self::assertNotSame($original['repeated_incidents']['subject'], $changed['repeated_incidents']['subject']);
    }

    public function testMonitorSignalsUseStringIdOrderAndIndividualCheckTimes(): void
    {
        $first = self::operations([
            self::monitor('2', 'down', '2026-11-29T13:23:00Z'),
            self::monitor('10', 'down', '2026-11-29T14:32:18.523829+01:00'),
        ]);
        $second = self::operations([
            self::monitor('2', 'up', '2026-11-29T13:33:01Z'),
            self::monitor('10', 'down', '2026-11-29T13:35:00Z'),
        ]);
        $down = self::availability(RecommendationSignals::read($first, null));
        $afterRecovery = self::availability(RecommendationSignals::read($second, null));

        self::assertSame([true, true], array_column($down, 'active'));
        self::assertSame([true, false], array_column($afterRecovery, 'active'));
        self::assertSame(['check_monitors', 'check_monitors'], array_column($down, 'template'));
        self::assertSame(['2026-11-29T13:32:18.523829Z', '2026-11-29T13:23:00.000000Z'], array_column($down, 'observed_at'));
        self::assertSame(['2026-11-29T13:35:00.000000Z', '2026-11-29T13:33:01.000000Z'], array_column($afterRecovery, 'observed_at'));
        self::assertSame(array_column($down, 'subject'), array_column($afterRecovery, 'subject'));
    }

    #[DataProvider('unknownMonitor')]
    public function testUnknownMonitorCheckCannotClearOrActivateAvailability(string $status, ?string $checkedAt): void
    {
        $operations = self::operations([
            self::monitor('2', 'up', '2026-11-29T13:32:00Z'),
            self::monitor('10', $status, $checkedAt),
        ]);

        $signals = self::availability(RecommendationSignals::read($operations, null));

        self::assertCount(1, $signals);
        self::assertFalse($signals[0]['active']);
        self::assertSame('2026-11-29T13:32:00.000000Z', $signals[0]['observed_at']);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function unknownMonitor(): iterable
    {
        yield 'paused' => ['paused', '2026-11-29T13:31:00Z'];
        yield 'pending' => ['pending', '2026-11-29T13:31:00Z'];
        yield 'maintenance' => ['maintenance', '2026-11-29T13:31:00Z'];
        yield 'still validating' => ['validating', '2026-11-29T13:31:00Z'];
        yield 'missing check time' => ['up', null];
        yield 'stale check' => ['up', '2026-11-29T13:19:59.999999Z'];
        yield 'stale down' => ['down', '2026-11-29T13:19:59.999999Z'];
        yield 'future check' => ['up', '2026-11-29T13:35:00.000001Z'];
    }

    public function testFreshDownAtBoundaryStillEstablishesAvailabilityProblem(): void
    {
        $operations = self::operations([
            self::monitor('2', 'down', '2026-11-29T13:20:00Z'),
            self::monitor('10', 'paused', null),
        ]);

        [$signal] = self::availability(RecommendationSignals::read($operations, null));
        self::assertTrue($signal['active']);
        self::assertSame('2026-11-29T13:20:00.000000Z', $signal['observed_at']);
    }

    public function testRepeatedIncidentSignalClearsWhenOnlyOneRemainsInTheWindow(): void
    {
        $monitors = [self::monitor('2', 'up', '2026-11-29T13:32:00Z')];
        $many = self::operations($monitors, 2);
        $oneUnresolved = self::operations($monitors, 1);
        $active = self::byTopic(RecommendationSignals::read($many, null))['repeated_incidents'];
        $cleared = self::byTopic(RecommendationSignals::read($oneUnresolved, null))['repeated_incidents'];

        self::assertTrue($active['active']);
        self::assertFalse($cleared['active']);
        self::assertSame('review_incidents', $active['template']);
        self::assertSame('2026-11-29T13:30:00.000000Z', $active['observed_at']);
    }

    public function testSearchSignalsDistinguishDirectionAndAllowObservedZero(): void
    {
        $signals = self::byTopic(RecommendationSignals::read(null, self::search(0, 9, 2, 0)));

        self::assertSame([
            'clicks_decline' => true,
            'clicks_increase' => false,
            'impressions_decline' => false,
            'impressions_increase' => true,
        ], array_column($signals, 'active', 'topic'));
        self::assertSame(2, $signals['clicks_decline']['priority']);
        self::assertSame(3, $signals['impressions_increase']['priority']);
        self::assertSame('review_clicks', $signals['clicks_decline']['template']);
        self::assertSame('review_impressions', $signals['impressions_increase']['template']);
        self::assertSame('search_console', $signals['impressions_increase']['source']);
        self::assertSame(35, $signals['impressions_increase']['snapshot_id']);
    }

    public function testSearchEqualTotalsClearBothDirections(): void
    {
        $signals = RecommendationSignals::read(null, self::search(1, 10, 1, 10));
        self::assertSame([false, false, false, false], array_column($signals, 'active'));
    }

    public function testSearchSubjectUsesExactPropertyTypeAndCanonicalFilters(): void
    {
        $original = self::search(1, 10, 2, 20, ['country' => 'CZE', 'device' => 'MOBILE']);
        $reordered = self::search(1, 10, 2, 20, id: '36');
        $reordered['filters'] = ['device' => 'MOBILE', 'country' => 'CZE'];
        $desktop = self::search(1, 10, 2, 20, ['country' => 'CZE', 'device' => 'DESKTOP']);
        $news = self::search(1, 10, 2, 20, ['country' => 'CZE', 'device' => 'MOBILE'], type: 'news');
        $prefix = self::search(1, 10, 2, 20, ['country' => 'CZE', 'device' => 'MOBILE'], property: 'https://example.test/blog/');

        $scope = self::byTopic(RecommendationSignals::read(null, $original))['clicks_decline'];
        self::assertStringContainsString('CZE', $scope['subject_label']);
        self::assertStringContainsString('MOBILE', $scope['subject_label']);
        self::assertSame($scope['subject'], self::byTopic(RecommendationSignals::read(null, $reordered))['clicks_decline']['subject']);
        foreach ([$desktop, $news, $prefix] as $snapshot) {
            self::assertNotSame($scope['subject'], self::byTopic(RecommendationSignals::read(null, $snapshot))['clicks_decline']['subject']);
        }
    }

    public function testSearchObservationUsesPacificDateAcrossCorrectionsAndTimeChanges(): void
    {
        $original = self::search(1, 10, 2, 20, end: '2026-10-31');
        $correction = self::search(2, 10, 1, 20, end: '2026-10-31', id: '36');
        $next = self::search(2, 10, 1, 20, end: '2026-11-02', id: '37');

        $originalSignal = self::byTopic(RecommendationSignals::read(null, $original))['clicks_decline'];
        $correctedSignal = self::byTopic(RecommendationSignals::read(null, $correction))['clicks_decline'];
        $newSignal = self::byTopic(RecommendationSignals::read(null, $next))['clicks_decline'];
        self::assertTrue($originalSignal['active']);
        self::assertFalse($correctedSignal['active']);
        self::assertSame('2026-10-31T07:00:00.000000Z', $originalSignal['observed_at']);
        self::assertSame($originalSignal['observed_at'], $correctedSignal['observed_at']);
        self::assertSame('2026-11-02T08:00:00.000000Z', $newSignal['observed_at']);
    }

    public function testAbsentSourcesDoNotSupplyClearingEvidence(): void
    {
        self::assertSame([], RecommendationSignals::read(null, null));
    }

    /** @return Monitor */
    private static function monitor(string $id, string $status, ?string $checkedAt): array
    {
        return ['id' => $id, 'name' => 'Syntetický monitor '.$id, 'status' => $status, 'checked_at' => $checkedAt];
    }

    /**
     * @param list<Monitor> $monitors
     * @return OperationsSnapshot
     */
    private static function operations(array $monitors, int $incidentCount = 0, int $id = 1): array
    {
        $incidents = [];
        for ($i = 0; $i < $incidentCount; ++$i) {
            $incidents[] = [
                'id' => (string) ($i + 50),
                'monitor_id' => $monitors[0]['id'],
                'status' => 'started',
                'started_at' => '2026-11-29T13:18:00.000000Z',
                'resolved_at' => null,
            ];
        }

        return [
            'id' => $id,
            'window_end' => '2026-11-29 13:30:00+00',
            'imported_at' => '2026-11-29 13:35:00+00',
            'payload' => ['monitors' => $monitors, 'incidents' => $incidents],
        ];
    }

    /**
     * @param array<string,string> $filters
     * @param numeric-string $id
     * @return SearchSnapshot
     */
    private static function search(
        int $clicks,
        int $impressions,
        int $previousClicks,
        int $previousImpressions,
        array $filters = [],
        string $type = 'web',
        string $property = 'sc-domain:example.test',
        string $end = '2026-11-26',
        string $id = '35',
    ): array {
        return [
            'id' => $id,
            'property' => $property,
            'search_type' => $type,
            'filters' => json_encode((object) $filters, JSON_THROW_ON_ERROR),
            'current_end' => $end,
            'payload' => json_encode([
                'current' => ['total' => ['clicks' => $clicks, 'impressions' => $impressions]],
                'previous' => ['total' => ['clicks' => $previousClicks, 'impressions' => $previousImpressions]],
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param list<Signal> $signals
     * @return array<string,Signal>
     */
    private static function byTopic(array $signals): array
    {
        return array_column($signals, null, 'topic');
    }

    /**
     * @param list<Signal> $signals
     * @return list<Signal>
     */
    private static function availability(array $signals): array
    {
        return array_values(array_filter($signals, static fn (array $signal): bool => $signal['topic'] === 'monitor_availability'));
    }
}
