<?php

declare(strict_types=1);

namespace App\Google;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use stdClass;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class GoogleReadApi
{
    private const string TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const int MAX_ATTEMPTS = 2;
    private const array QUOTA_REASONS = [
        'concurrentLimitExceeded', 'dailyLimitExceeded', 'quotaExceeded',
        'rateLimitExceeded', 'servingLimitExceeded', 'userRateLimitExceeded', 'variableTermLimitExceeded',
        'QUOTA_EXCEEDED', 'RATE_LIMIT_EXCEEDED',
    ];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    public function authorize(
        string $credentialEnv,
        string $prefix,
        string $expectedScope,
        #[SensitiveParameter] ?string $managedCredential = null,
    ): string {
        if ($managedCredential === null && preg_match('/\A'.preg_quote($prefix, '/').'[A-Z0-9_]+\z/', $credentialEnv) !== 1) {
            throw new GoogleReadFailure('configuration');
        }

        $raw = $managedCredential ?? getenv($credentialEnv);
        $credentials = $raw === false ? null : json_decode($raw, false, 8);
        if (!$credentials instanceof stdClass) {
            throw new GoogleReadFailure('configuration');
        }

        $body = ['grant_type' => 'refresh_token'];
        foreach (['client_id', 'client_secret', 'refresh_token'] as $field) {
            $value = $credentials->$field ?? null;
            if (!is_string($value) || trim($value) === '') {
                throw new GoogleReadFailure('configuration');
            }
            $body[$field] = $value;
        }

        $response = $this->post(self::TOKEN_URL, [
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            'body' => http_build_query($body, '', '&'),
        ]);
        $scope = $response->scope ?? null;
        if (!is_string($scope) || trim($scope) !== $expectedScope) {
            throw new GoogleReadFailure('configuration');
        }

        $token = $response->access_token ?? null;
        $tokenType = $response->token_type ?? null;
        if (!is_string($token) || !self::isBearerToken($token) || !is_string($tokenType) || strcasecmp($tokenType, 'Bearer') !== 0) {
            throw new GoogleReadFailure('incomplete');
        }

        return $token;
    }

    /** @param array<string, mixed> $options */
    public function post(string $url, #[SensitiveParameter] array $options): stdClass
    {
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; ++$attempt) {
            try {
                $response = $this->http->request('POST', $url, $options + [
                    'max_redirects' => 0,
                    'timeout' => 5.0,
                    'max_duration' => 10.0,
                    'extra' => ['trace_content' => false],
                ]);
                $status = $response->getStatusCode();
                if ($status === 200) {
                    $payload = json_decode($response->getContent(false), false, 32, JSON_THROW_ON_ERROR);
                    if (!$payload instanceof stdClass) {
                        throw new GoogleReadFailure('incomplete');
                    }

                    return $payload;
                }

                $now = ($this->clock?->now() ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
                $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
                $quotaExceeded = $status === 403 && self::isQuotaExceeded($response->getContent(false));
                $response->cancel();
                if ($status === 429 || $quotaExceeded) {
                    throw new GoogleReadFailure('rate_limited', $this->retryAt($retryAfter, $now));
                }
                if ($status === 408 || $status >= 500) {
                    $retryAt = $this->retryAt($retryAfter, $now);
                    if ($retryAt !== null && $retryAt > $now) {
                        throw new GoogleReadFailure('unavailable', $retryAt);
                    }

                    continue;
                }

                throw new GoogleReadFailure($status >= 400 ? 'configuration' : 'incomplete');
            } catch (TransportExceptionInterface) {
                continue;
            } catch (JsonException) {
                throw new GoogleReadFailure('incomplete');
            }
        }

        throw new GoogleReadFailure('unavailable');
    }

    private static function isQuotaExceeded(#[SensitiveParameter] string $body): bool
    {
        $payload = json_decode($body, false, 16);
        if (!$payload instanceof stdClass || !($payload->error ?? null) instanceof stdClass) {
            return false;
        }

        $error = $payload->error;
        if (($error->status ?? null) === 'RESOURCE_EXHAUSTED') {
            return true;
        }

        foreach ([$error->errors ?? [], $error->details ?? []] as $items) {
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if ($item instanceof stdClass && in_array($item->reason ?? null, self::QUOTA_REASONS, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function retryAt(?string $retryAfter, DateTimeImmutable $now): ?DateTimeImmutable
    {
        if ($retryAfter === null || str_contains($retryAfter, "\0")) {
            return null;
        }

        $retryAfter = trim($retryAfter);
        if (preg_match('/\A[0-9]{1,9}\z/', $retryAfter) === 1) {
            return $now->setTimestamp($now->getTimestamp() + (int) $retryAfter);
        }

        $format = 'D, d M Y H:i:s \G\M\T';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $retryAfter, $now->getTimezone());

        return $date !== false && $date->format($format) === $retryAfter ? $date : null;
    }

    private static function isBearerToken(#[SensitiveParameter] string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9._~+\/-]+=*\z/', $value) === 1;
    }

}
