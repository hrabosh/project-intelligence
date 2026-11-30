<?php

declare(strict_types=1);

namespace App\Tests;

use App\Operations\BetterStackClient;
use App\Operations\CollectionFailure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class BetterStackClientTest extends TestCase
{
    private const TOKEN = 'fixture-only';

    public function testReadsAssignedMonitorsAndAllIncidentPagesWithinCoverage(): void
    {
        $firstMonitor = self::monitor('17');
        $firstPage = self::page(
            [self::incident('30', '17', '2026-11-30T12:10:00Z'), self::incident('29', '17', '2026-11-30T12:00:00Z')],
            'https://example.test/untrusted?monitor_id=99&page=8',
        );
        $secondPage = self::page([
            self::incident('29', '17', '2026-11-30T12:00:00Z'),
            self::incident('28', '17', '2026-11-29T01:00:00+01:00', '2026-11-29T00:10:00.234Z'),
            self::incident('27', '17', '2026-11-28T23:59:59.999999Z'),
        ]);
        $secondMonitor = self::monitor('23', null);
        $secondMonitorPage = self::page([]);
        $http = new MockHttpClient([$firstMonitor, $firstPage, $secondPage, $secondMonitor, $secondMonitorPage]);

        $result = self::fetch($http, ['17', '23']);

        self::assertSame([
            ['id' => '17', 'name' => 'Example monitor 17', 'status' => 'up', 'checked_at' => '2026-11-30T11:59:59.123000Z'],
            ['id' => '23', 'name' => 'Example monitor 23', 'status' => 'up', 'checked_at' => null],
        ], $result['monitors']);
        self::assertSame([
            ['id' => '28', 'monitor_id' => '17', 'status' => 'resolved', 'started_at' => '2026-11-29T00:00:00.000000Z', 'resolved_at' => '2026-11-29T00:10:00.234000Z'],
            ['id' => '29', 'monitor_id' => '17', 'status' => 'started', 'started_at' => '2026-11-30T12:00:00.000000Z', 'resolved_at' => null],
        ], $result['incidents']);
        self::assertSame(5, $http->getRequestsCount());
        self::assertSame('https://incidents.betterstack.com/api/v2/monitors/17', $firstMonitor->getRequestUrl());
        self::assertSame('https://incidents.betterstack.com/api/v2/monitors/23', $secondMonitor->getRequestUrl());
        self::assertIncidentRequest($firstPage, '17', '1');
        self::assertIncidentRequest($secondPage, '17', '2');
        self::assertIncidentRequest($secondMonitorPage, '23', '1');
        foreach ([$firstMonitor, $firstPage, $secondPage, $secondMonitor, $secondMonitorPage] as $request) {
            self::assertSame('GET', $request->getRequestMethod());
            $options = $request->getRequestOptions();
            self::assertSame(0, $options['max_redirects']);
            self::assertContains('Authorization: Bearer '.self::TOKEN, $options['headers']);
        }
    }

    #[DataProvider('configurationStatusCodes')]
    public function testConfigurationErrorsAreSafeAndDoNotRetry(int $status): void
    {
        $http = new MockHttpClient(new MockResponse(self::TOKEN.' private response', ['http_code' => $status]));

        $failure = self::failure($http);

        self::assertSame('configuration', $failure->reason);
        self::assertSame('configuration', $failure->getMessage());
        self::assertNull($failure->getPrevious());
        self::assertSame(1, $http->getRequestsCount());
    }

    /** @return iterable<string, array{int}> */
    public static function configurationStatusCodes(): iterable
    {
        yield '401 unauthorized' => [401];
        yield '403 forbidden' => [403];
        yield '404 monitor not found' => [404];
    }

    public function testRateLimitedRequestDefersToRetryAfterDate(): void
    {
        $http = new MockHttpClient(new MockResponse('', [
            'http_code' => 429,
            'response_headers' => ['Retry-After: Sat, 01 Jan 2050 00:00:00 GMT'],
        ]));

        $failure = self::failure($http);

        self::assertSame('rate_limited', $failure->reason);
        self::assertSame('2050-01-01T00:00:00+00:00', $failure->retryAt?->format(DATE_ATOM));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testTransientFailureRespectsRetryAfterSeconds(): void
    {
        $http = new MockHttpClient(new MockResponse('', [
            'http_code' => 503,
            'response_headers' => ['Retry-After: 120'],
        ]));

        $before = time();
        $failure = self::failure($http);

        self::assertSame('unavailable', $failure->reason);
        self::assertNotNull($failure->retryAt);
        self::assertGreaterThanOrEqual($before + 120, $failure->retryAt->getTimestamp());
        self::assertLessThanOrEqual(time() + 120, $failure->retryAt->getTimestamp());
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testExhaustedTransportTimeoutsAreUnavailable(): void
    {
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls): never {
            ++$calls;
            throw new TimeoutException('fixture secret from network layer');
        });

        $failure = self::failure($http);

        self::assertSame('unavailable', $failure->reason);
        self::assertSame(2, $calls);
        self::assertNull($failure->getPrevious());
    }

    public function testFailedLaterPageDiscardsPartialCoverageAfterBoundedRetry(): void
    {
        $http = new MockHttpClient([
            self::monitor('17'),
            self::page([self::incident('28', '17', '2026-11-29T00:00:00Z')], 'https://incidents.betterstack.com/api/v5/incidents?page=2'),
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['http_code' => 503]),
        ]);

        $failure = self::failure($http);

        self::assertSame('incomplete', $failure->reason);
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testPaginationLimitDoesNotReturnTruncatedData(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/api/v2/monitors/17')) {
                return self::monitor('17');
            }

            return self::page([self::incident('28', '17', '2026-11-29T00:00:00Z')], 'https://incidents.betterstack.com/api/v5/incidents?page=2');
        });

        self::assertSame('incomplete', self::failure($http)->reason);
        self::assertSame(21, $http->getRequestsCount());
    }

    public function testIncidentForADifferentMonitorInvalidatesCoverage(): void
    {
        $http = new MockHttpClient([self::monitor('17'), self::page([self::incident('28', '23', '2026-11-29T00:00:00Z')])]);

        self::assertSame('incomplete', self::failure($http)->reason);
    }

    public function testMonitorWithMismatchedIdInvalidatesCoverage(): void
    {
        $http = new MockHttpClient(self::monitor('23'));

        self::assertSame('incomplete', self::failure($http)->reason);
    }

    #[DataProvider('malformedPageBodies')]
    public function testMalformedPayloadDoesNotImplyNoIncidents(string $body): void
    {
        $http = new MockHttpClient([self::monitor('17'), new MockResponse($body)]);

        self::assertSame('incomplete', self::failure($http)->reason);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedPageBodies(): iterable
    {
        yield 'invalid JSON' => ['{broken'];
        yield 'object in place of incident list' => ['{"data":{},"pagination":{"next":null}}'];
        yield 'missing pagination continuation' => ['{"data":[],"pagination":{}}'];
        yield 'invalid incident date' => [json_encode([
            'data' => [self::incident('28', '17', '2026-11-31T00:00:00Z')],
            'pagination' => ['next' => null],
        ], JSON_THROW_ON_ERROR)];
        yield 'malformed incident time' => [json_encode([
            'data' => [self::incident('28', '17', '2026-11-29T55:00:00Z')],
            'pagination' => ['next' => null],
        ], JSON_THROW_ON_ERROR)];
    }

    /**
     * @param non-empty-list<string> $monitorIds
     * @return array{monitors: list<array{id: string, name: string, status: string, checked_at: ?string}>, incidents: list<array{id: string, monitor_id: string, status: string, started_at: string, resolved_at: ?string}>}
     */
    private static function fetch(MockHttpClient $http, array $monitorIds = ['17']): array
    {
        return new BetterStackClient($http)->fetch(
            $monitorIds,
            self::TOKEN,
            new DateTimeImmutable('2026-11-29T01:00:00+01:00'),
            new DateTimeImmutable('2026-11-30T13:00:00+01:00'),
        );
    }

    private static function failure(MockHttpClient $http): CollectionFailure
    {
        try {
            self::fetch($http);
            self::fail('Expected a collection failure.');
        } catch (CollectionFailure $failure) {
            return $failure;
        }
    }

    private static function monitor(string $id, ?string $checkedAt = '2026-11-30T12:59:59.123+01:00'): MockResponse
    {
        return new MockResponse(json_encode([
            'data' => [
                'id' => $id,
                'type' => 'monitor',
                'attributes' => [
                    'url' => 'https://example.test/private',
                    'pronounceable_name' => 'Example monitor '.$id,
                    'auth_username' => 'example',
                    'auth_password' => 'fixture-monitor-only',
                    'monitor_type' => 'status',
                    'last_checked_at' => $checkedAt,
                    'status' => 'up',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private static function incident(string $id, string $monitorId, string $startedAt, ?string $resolvedAt = null): array
    {
        return [
            'id' => $id,
            'type' => 'incident',
            'attributes' => [
                'name' => 'Example incident',
                'url' => 'https://example.test/private',
                'cause' => 'Private provider message',
                'started_at' => $startedAt,
                'resolved_at' => $resolvedAt,
                'resolved_by' => $resolvedAt === null ? null : ['name' => 'Fixture', 'email' => 'fixture@example.test'],
                'status' => $resolvedAt === null ? 'Started' : 'Resolved',
            ],
            'relationships' => [
                'monitor' => ['data' => ['id' => $monitorId, 'type' => 'monitor']],
            ],
        ];
    }

    /** @param list<array<string, mixed>> $incidents */
    private static function page(array $incidents, ?string $next = null): MockResponse
    {
        return new MockResponse(json_encode([
            'data' => $incidents,
            'pagination' => ['next' => $next],
        ], JSON_THROW_ON_ERROR));
    }

    private static function assertIncidentRequest(MockResponse $request, string $monitorId, string $page): void
    {
        $url = $request->getRequestUrl();
        self::assertStringStartsWith('https://incidents.betterstack.com/api/v5/incidents?', $url);
        $query = parse_url($url, PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $parameters);
        self::assertSame($monitorId, $parameters['monitor_id']);
        self::assertSame('2026-11-28', $parameters['from']);
        self::assertArrayNotHasKey('to', $parameters);
        self::assertSame($page, $parameters['page']);
        self::assertSame('50', $parameters['per_page']);
    }
}
