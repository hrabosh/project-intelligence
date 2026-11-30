<?php

declare(strict_types=1);

namespace App\Tests;

use App\SearchConsole\SearchConsoleClient;
use App\SearchConsole\SearchConsoleFailure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SearchConsoleClientTest extends TestCase
{
    private const string CREDENTIAL_ENV = 'SEARCH_CONSOLE_PI003_FIXTURE_TEST';
    private const string READ_ONLY_SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    public function testRefreshesOnlyTheAssignedCredentialAtTheFixedTokenEndpoint(): void
    {
        $first = new MockResponse('{"access_token":"first-fixture-token","scope":"'.self::READ_ONLY_SCOPE.'","token_type":"Bearer","expires_in":3600}');
        $second = new MockResponse('{"access_token":"second-fixture-token","scope":"'.self::READ_ONLY_SCOPE.'","token_type":"Bearer","expires_in":3600}');
        $http = new MockHttpClient([$first, $second]);
        $client = new SearchConsoleClient($http);

        self::withCredentials(fn () => self::assertSame('first-fixture-token', $client->authorize(self::CREDENTIAL_ENV)));
        self::withCredentials(fn () => self::assertSame('second-fixture-token', $client->authorize(self::CREDENTIAL_ENV)));

        foreach ([$first, $second] as $request) {
            self::assertSame('POST', $request->getRequestMethod());
            self::assertSame('https://oauth2.googleapis.com/token', $request->getRequestUrl());
            $options = $request->getRequestOptions();
            self::assertSame(0, $options['max_redirects']);
            self::assertFalse($options['extra']['trace_content']);
            self::assertContains('Content-Type: application/x-www-form-urlencoded', $options['headers']);
            self::assertIsString($options['body']);
            parse_str($options['body'], $form);
            self::assertEquals([
                'client_id' => 'fixture-client-id',
                'client_secret' => 'fixture+client-secret',
                'refresh_token' => 'fixture-refresh-token',
                'grant_type' => 'refresh_token',
            ], $form);
        }
    }

    public function testRejectsBroaderReturnedScopeWithoutDisclosingTokens(): void
    {
        $http = new MockHttpClient(new MockResponse('{"access_token":"fixture-token","token_type":"Bearer","scope":"'
            .self::READ_ONLY_SCOPE.' https://www.googleapis.com/auth/webmasters"}'));
        self::withCredentials(function () use ($http): void {
            try {
                (new SearchConsoleClient($http))->authorize(self::CREDENTIAL_ENV);
                self::fail('A scope that grants write access was accepted.');
            } catch (SearchConsoleFailure $failure) {
                self::assertSame('configuration', $failure->reason);
                self::assertSame('configuration', $failure->getMessage());
                self::assertNull($failure->getPrevious());
            }
        });
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testCannotVerifyReadOnlyAccessWithoutReturnedScope(): void
    {
        $http = new MockHttpClient(new MockResponse('{"access_token":"fixture-token","token_type":"Bearer"}'));
        putenv(self::CREDENTIAL_ENV.'={"client_id":"test-id","client_secret":"test-secret","refresh_token":"test-token"}');
        try {
            $this->expectException(SearchConsoleFailure::class);
            (new SearchConsoleClient($http))->authorize(self::CREDENTIAL_ENV);
        } finally {
            putenv(self::CREDENTIAL_ENV);
        }
    }

    public function testRejectsCredentialOutsideAllowedNamespaceBeforeRequest(): void
    {
        $http = new MockHttpClient();
        try {
            (new SearchConsoleClient($http))->authorize('PI003_OTHER_FIXTURE');
            self::fail('An invalid credential reference was accepted.');
        } catch (SearchConsoleFailure $failure) {
            self::assertSame('configuration', $failure->reason);
        }
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testRequestsFinalPropertyTotalsWithTheExactScopeAndPreservesMetrics(): void
    {
        $response = new MockResponse('{"responseAggregationType":"byProperty","rows":[{"clicks":3.0,"impressions":10,"ctr":0.3,"position":4.1}]}');
        $client = new SearchConsoleClient(new MockHttpClient($response));

        $result = $client->query('https://north.example.test/store/', 'fixture-token', 'image', [
            'country' => 'CZE', 'device' => 'MOBILE',
        ], [], '2026-11-10', '2026-11-16');

        self::assertSame([
            'rows' => [['keys' => [], 'clicks' => 3, 'impressions' => 10, 'ctr' => 0.3, 'position' => 4.1]],
            'limited' => false,
            'aggregation' => 'byProperty',
        ], $result);
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('https://www.googleapis.com/webmasters/v3/sites/https%3A%2F%2Fnorth.example.test%2Fstore%2F/searchAnalytics/query', $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertSame(0, $options['max_redirects']);
        self::assertSame(5.0, $options['timeout']);
        self::assertSame(10.0, $options['max_duration']);
        self::assertFalse($options['extra']['trace_content']);
        self::assertContains('Authorization: Bearer fixture-token', $options['headers']);
        self::assertEquals([
            'startDate' => '2026-11-10',
            'endDate' => '2026-11-16',
            'type' => 'image',
            'dimensions' => [],
            'dataState' => 'final',
            'aggregationType' => 'byProperty',
            'rowLimit' => 100,
            'startRow' => 0,
            'dimensionFilterGroups' => [['groupType' => 'and', 'filters' => [
                ['dimension' => 'country', 'operator' => 'equals', 'expression' => 'CZE'],
                ['dimension' => 'device', 'operator' => 'equals', 'expression' => 'MOBILE'],
            ]]],
        ], self::requestBody($response));
    }

    public function testPagesDetailsWithAnOffsetAndStopsAtTheRowCap(): void
    {
        $first = self::detailResponse(0, 100, 'byPage');
        $last = self::detailResponse(100, 100, 'byPage');
        $http = new MockHttpClient([$first, $last]);

        $result = self::query($http, ['page']);

        self::assertTrue($result['limited']);
        self::assertSame('byPage', $result['aggregation']);
        self::assertCount(200, $result['rows']);
        self::assertSame(['https://north.example.test/page/199'], $result['rows'][199]['keys']);
        self::assertSame(2, $http->getRequestsCount());
        self::assertSame('https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Anorth.example.test/searchAnalytics/query', $last->getRequestUrl());
        $firstBody = self::requestBody($first);
        $lastBody = self::requestBody($last);
        self::assertSame(0, $firstBody['startRow']);
        self::assertSame(100, $lastBody['startRow']);
        self::assertSame(100, $lastBody['rowLimit']);
        self::assertSame('auto', $lastBody['aggregationType']);
        self::assertSame(['page'], $lastBody['dimensions']);
        self::assertSame('final', $lastBody['dataState']);
    }

    public function testExhaustedQueryDetailsBelowTheCapHaveNoCapFlag(): void
    {
        $first = self::detailResponse(0, 100);
        $last = new MockResponse('{"responseAggregationType":"byProperty"}');

        $result = self::query(new MockHttpClient([$first, $last]), ['query']);

        self::assertFalse($result['limited']);
        self::assertCount(100, $result['rows']);
        self::assertSame('byProperty', self::requestBody($last)['aggregationType']);
    }

    public function testDeduplicatesTiedRowsAcrossPagesAndMarksLimit(): void
    {
        $http = new MockHttpClient([self::detailResponse(0, 100), self::detailResponse(99, 1)]);
        $result = self::query($http, ['query']);

        self::assertCount(100, $result['rows']);
        self::assertTrue($result['limited']);
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testRejectsConflictingMeasurementsForRepeatedRow(): void
    {
        $conflict = new MockResponse('{"responseAggregationType":"byProperty","rows":[{"keys":["fixture query 99"],"clicks":1,"impressions":100,"ctr":0.01,"position":4.5}]}');
        $http = new MockHttpClient([self::detailResponse(0, 100), $conflict]);

        self::assertSame('incomplete', self::failure($http, ['query'])->reason);
    }

    public function testLaterPageTransportFailureDiscardsPartialResults(): void
    {
        $http = new MockHttpClient([
            self::detailResponse(0, 100),
            new MockResponse('', ['http_code' => 503, 'response_headers' => ['Retry-After: 120']]),
        ]);

        $failure = self::failure($http, ['query']);

        self::assertSame('incomplete', $failure->reason);
        self::assertSame('2026-11-30T15:02:00+00:00', $failure->retryAt?->format(DATE_ATOM));
        self::assertSame(2, $http->getRequestsCount());
    }

    #[DataProvider('incompleteResponses')]
    public function testBadProviderDataDoesNotImplyEmptyCoverage(string $body, string $dimension): void
    {
        $http = new MockHttpClient(new MockResponse($body));

        self::assertSame('incomplete', self::failure($http, [$dimension])->reason);
        self::assertSame(1, $http->getRequestsCount());
    }

    /** @return iterable<string, array{string, string}> */
    public static function incompleteResponses(): iterable
    {
        yield 'malformed JSON' => ['{bad', 'date'];
        yield 'incorrect aggregation' => ['{"responseAggregationType":"byProperty"}', 'page'];
        yield 'missing aggregation' => ['{"rows":[]}', 'date'];
        yield 'wrong list type' => ['{"responseAggregationType":"byProperty","rows":{}}', 'date'];
        yield 'preliminary date' => ['{"responseAggregationType":"byProperty","metadata":{"first_incomplete_date":"2026-11-16"}}', 'date'];
        yield 'date outside the window' => ['{"responseAggregationType":"byProperty","rows":[{"keys":["2026-11-17"],"clicks":1,"impressions":2,"position":2.5,"ctr":0.5}]}', 'date'];
        yield 'fractional count' => ['{"responseAggregationType":"byProperty","rows":[{"keys":["2026-11-16"],"clicks":0.5,"impressions":2,"position":2.5,"ctr":0.5}]}', 'date'];
        yield 'CTR outside fractional range' => ['{"responseAggregationType":"byProperty","rows":[{"keys":["2026-11-16"],"clicks":1,"impressions":2,"position":2.5,"ctr":50}]}', 'date'];
        yield 'invalid position' => ['{"responseAggregationType":"byProperty","rows":[{"keys":["2026-11-16"],"clicks":1,"impressions":2,"position":0,"ctr":0.5}]}', 'date'];
    }

    #[DataProvider('providerFailures')]
    public function testProviderFailuresAreRedactedAndClassified(int $status, string $body, string $reason, ?string $retryAfter, ?string $retryAt): void
    {
        $http = new MockHttpClient(new MockResponse($body, [
            'http_code' => $status,
            'response_headers' => $retryAfter === null ? [] : ['Retry-After: '.$retryAfter],
        ]));

        $failure = self::failure($http);

        self::assertSame($reason, $failure->reason);
        self::assertSame($reason, $failure->getMessage());
        self::assertNull($failure->getPrevious());
        self::assertSame($retryAt, $failure->retryAt?->format(DATE_ATOM));
        self::assertSame(1, $http->getRequestsCount());
    }

    /** @return iterable<string, array{int, string, string, ?string, ?string}> */
    public static function providerFailures(): iterable
    {
        yield 'HTTP 429' => [429, 'private detail', 'rate_limited', '45', '2026-11-30T15:00:45+00:00'];
        yield 'quota forbidden' => [403, '{"error":{"message":"private detail","errors":[{"reason":"quotaExceeded"}]}}', 'rate_limited', 'Mon, 30 Nov 2026 15:05:00 GMT', '2026-11-30T15:05:00+00:00'];
        yield 'permission forbidden' => [403, '{"error":{"message":"private detail","errors":[{"reason":"insufficientPermissions"}]}}', 'configuration', null, null];
        yield 'invalid OAuth access' => [401, 'private detail', 'configuration', null, null];
        yield 'redirect' => [302, 'private detail', 'incomplete', null, null];
        yield 'transient with delay' => [503, 'private detail', 'unavailable', '60', '2026-11-30T15:01:00+00:00'];
    }

    public function testTransportTimeoutRetriesAreBoundedAndRedacted(): void
    {
        $attempts = 0;
        $http = new MockHttpClient(static function () use (&$attempts): never {
            ++$attempts;

            throw new TimeoutException('fixture provider error');
        });

        $failure = self::failure($http);

        self::assertSame('unavailable', $failure->reason);
        self::assertSame('unavailable', $failure->getMessage());
        self::assertNull($failure->getPrevious());
        self::assertSame(2, $attempts);
    }

    /** @param list<string> $dimensions */
    private static function failure(MockHttpClient $http, array $dimensions = []): SearchConsoleFailure
    {
        try {
            self::query($http, $dimensions);
            self::fail('The provider response should have failed.');
        } catch (SearchConsoleFailure $failure) {
            return $failure;
        }
    }

    /**
     * @param list<string> $dimensions
     * @return array{rows: list<array{keys: list<string>, clicks: int, impressions: int, ctr: float, position: float}>, limited: bool, aggregation: string}
     */
    private static function query(MockHttpClient $http, array $dimensions): array
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-11-30T15:00:00+00:00');
            }
        };

        return (new SearchConsoleClient($http, $clock))->query(
            'sc-domain:north.example.test', 'fixture-token', 'web', [], $dimensions, '2026-11-10', '2026-11-16',
        );
    }

    private static function detailResponse(int $from, int $count, string $aggregation = 'byProperty'): MockResponse
    {
        $rows = [];
        for ($i = $from; $i < $from + $count; ++$i) {
            $key = $aggregation === 'byPage' ? 'https://north.example.test/page/'.$i : 'fixture query '.$i;
            $rows[] = ['keys' => [$key], 'clicks' => 1, 'impressions' => 4, 'ctr' => 0.25, 'position' => 2.5];
        }

        return new MockResponse(json_encode(['responseAggregationType' => $aggregation, 'rows' => $rows], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private static function requestBody(MockResponse $response): array
    {
        $body = $response->getRequestOptions()['body'];
        self::assertIsString($body);
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private static function withCredentials(callable $test): void
    {
        $previous = getenv(self::CREDENTIAL_ENV);
        putenv(self::CREDENTIAL_ENV.'={"client_id":"fixture-client-id","client_secret":"fixture+client-secret","refresh_token":"fixture-refresh-token"}');
        try {
            $test();
        } finally {
            putenv($previous === false ? self::CREDENTIAL_ENV : self::CREDENTIAL_ENV.'='.$previous);
        }
    }
}
