<?php

declare(strict_types=1);

namespace App\Tests;

use App\Brief\BriefPricing;
use App\Brief\OpenAiBriefModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenAiBriefModelTest extends TestCase
{
    private const API_KEY = 'fixture-only';
    private const INPUT = ['facts' => [['ref' => 'finding-1', 'kind' => 'coverage_partial']]];
    private const SCHEMA = [
        'type' => 'object',
        'properties' => ['refs' => ['type' => 'array', 'items' => ['type' => 'string']]],
        'required' => ['refs'],
        'additionalProperties' => false,
    ];
    private const OUTPUT = '{"refs":["finding-1"]}';

    public function testSendsOneBoundedStatelessStructuredRequest(): void
    {
        $response = self::response();
        $http = new MockHttpClient($response);

        $result = (new OpenAiBriefModel($http, self::API_KEY))->generate(self::INPUT, self::SCHEMA);

        self::assertSame('success', $result->status);
        self::assertSame(self::OUTPUT, $result->json);
        self::assertSame(120, $result->inputTokens);
        self::assertSame(25, $result->outputTokens);
        self::assertNotNull($result->latencyMs);
        self::assertGreaterThanOrEqual(0, $result->latencyMs);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('https://api.openai.com/v1/responses', $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertContains('Authorization: Bearer '.self::API_KEY, $options['headers']);
        self::assertSame(0, $options['max_redirects']);
        self::assertGreaterThan(0, $options['timeout']);
        self::assertLessThan(60, $options['max_duration']);
        self::assertFalse($options['extra']['trace_content']);
        $payload = json_decode($options['body'], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('gpt-5.4-mini-2026-03-17', $payload['model']);
        self::assertFalse($payload['store']);
        self::assertSame([], $payload['tools']);
        self::assertArrayNotHasKey('previous_response_id', $payload);
        self::assertSame(['effort' => 'none'], $payload['reasoning']);
        self::assertSame('default', $payload['service_tier']);
        self::assertSame(512, $payload['max_output_tokens']);
        self::assertSame(self::INPUT, json_decode($payload['input'], true, 32, JSON_THROW_ON_ERROR));
        self::assertSame('json_schema', $payload['text']['format']['type']);
        self::assertTrue($payload['text']['format']['strict']);
        self::assertSame(self::SCHEMA, $payload['text']['format']['schema']);
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidOutputs')]
    public function testRejectsUnexpectedOutputAndKeepsReportedUsage(array $overrides): void
    {
        $http = new MockHttpClient(self::response($overrides));

        $result = (new OpenAiBriefModel($http, self::API_KEY))->generate(self::INPUT, self::SCHEMA);

        self::assertSame('invalid_output', $result->status);
        self::assertNull($result->json);
        self::assertSame(120, $result->inputTokens);
        self::assertSame(25, $result->outputTokens);
        self::assertSame(1, $http->getRequestsCount());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidOutputs(): iterable
    {
        yield 'refusal' => [['output' => [self::message(['type' => 'refusal', 'refusal' => 'private explanation'])]]];
        yield 'truncation' => [['status' => 'incomplete']];
        yield 'two messages' => [['output' => [self::message(), self::message()]]];
        yield 'incomplete message' => [['output' => [array_replace(self::message(), ['status' => 'in_progress'])]]];
        yield 'unexpected call' => [['output' => [['type' => 'function_call'], self::message()]]];
        yield 'invalid text JSON' => [['output' => [self::message(['type' => 'output_text', 'text' => '{'])]]];
    }

    public function testPreservesReportedUsageAboveRequestLimit(): void
    {
        $http = new MockHttpClient(self::response(['usage' => ['input_tokens' => 16_385, 'output_tokens' => 513]]));

        $result = (new OpenAiBriefModel($http, self::API_KEY))->generate(self::INPUT, self::SCHEMA);

        self::assertSame('invalid_output', $result->status);
        self::assertNull($result->json);
        self::assertSame(16_385, $result->inputTokens);
        self::assertSame(513, $result->outputTokens);
    }

    public function testUnavailableUsageRemainsUnknown(): void
    {
        $http = new MockHttpClient(self::response(['usage' => ['input_tokens' => PHP_INT_MAX, 'output_tokens' => '10']]));

        $result = (new OpenAiBriefModel($http, self::API_KEY))->generate(self::INPUT, self::SCHEMA);

        self::assertSame('success', $result->status);
        self::assertNull($result->inputTokens);
        self::assertNull($result->outputTokens);
    }

    #[DataProvider('httpErrors')]
    public function testClassifiesHttpErrorsWithoutRetrying(int $status, string $expected): void
    {
        $http = new MockHttpClient(new MockResponse('private response', ['http_code' => $status]));

        $result = (new OpenAiBriefModel($http, self::API_KEY))->generate(self::INPUT, self::SCHEMA);

        self::assertSame($expected, $result->status);
        self::assertNull($result->json);
        self::assertNull($result->inputTokens);
        self::assertNull($result->outputTokens);
        self::assertSame(1, $http->getRequestsCount());
    }

    /** @return iterable<string, array{int, string}> */
    public static function httpErrors(): iterable
    {
        yield 'redirect' => [307, 'unavailable'];
        yield 'invalid schema' => [400, 'configuration'];
        yield 'unauthorized' => [401, 'configuration'];
        yield 'forbidden' => [403, 'configuration'];
        yield 'model missing' => [404, 'configuration'];
        yield 'request timeout' => [408, 'timeout'];
        yield 'rate limit' => [429, 'unavailable'];
        yield 'service unavailable' => [503, 'unavailable'];
        yield 'gateway timeout' => [504, 'timeout'];
    }

    #[DataProvider('transportErrors')]
    public function testClassifiesTransportFailuresWithoutRetrying(TransportException $error, string $expected): void
    {
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls, $error): never {
            ++$calls;
            throw $error;
        });

        $result = (new OpenAiBriefModel($http, self::API_KEY))->generate(self::INPUT, self::SCHEMA);

        self::assertSame($expected, $result->status);
        self::assertNull($result->json);
        self::assertNull($result->inputTokens);
        self::assertNull($result->outputTokens);
        self::assertSame(1, $calls);
    }

    /** @return iterable<string, array{TransportException, string}> */
    public static function transportErrors(): iterable
    {
        yield 'transport timeout' => [new TimeoutException('private timeout'), 'timeout'];
        yield 'connection failure' => [new TransportException('private response'), 'unavailable'];
    }

    public function testRejectsOversizedRequestBeforeNetworkCall(): void
    {
        $http = new MockHttpClient(self::response());
        $schema = self::SCHEMA + ['description' => str_repeat('a', 8_192)];

        $result = (new OpenAiBriefModel($http, self::API_KEY))->generate(self::INPUT, $schema);

        self::assertSame('configuration', $result->status);
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testRejectsMissingKeyBeforeNetworkCall(): void
    {
        $http = new MockHttpClient(self::response());

        $result = (new OpenAiBriefModel($http, ''))->generate(self::INPUT, self::SCHEMA);

        self::assertSame('configuration', $result->status);
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testUsesUndiscountedStandardPricesRoundedUpToMicros(): void
    {
        self::assertSame(0, BriefPricing::estimateMicros(0, 0));
        self::assertSame(1, BriefPricing::estimateMicros(1, 0));
        self::assertSame(6, BriefPricing::estimateMicros(1, 1));
        self::assertSame(5_250, BriefPricing::estimateMicros(1_000, 1_000));
        self::assertSame(14_592, BriefPricing::reserveMicros());
    }

    /** @param array<string, mixed> $overrides */
    private static function response(array $overrides = []): MockResponse
    {
        return new MockResponse(json_encode($overrides + [
            'status' => 'completed',
            'output' => [self::message()],
            'usage' => ['input_tokens' => 120, 'output_tokens' => 25],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, string> $content
     * @return array{type: string, role: string, status: string, content: list<array<string, string>>}
     */
    private static function message(array $content = ['type' => 'output_text', 'text' => self::OUTPUT]): array
    {
        return ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [$content]];
    }
}
