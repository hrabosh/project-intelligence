<?php

declare(strict_types=1);

namespace App\Brief;

use InvalidArgumentException;

final class BriefPricing
{
    public const string PROVIDER = 'openai';
    public const string MODEL = 'gpt-5.4-mini-2026-03-17';
    public const string PRICE_VERSION = 'openai-standard-2026-11-30';
    public const string PROMPT_VERSION = '1';

    public const int MAX_REQUEST_BYTES = 8_192;
    public const int RESERVED_INPUT_TOKENS = 16_384;
    public const int MAX_OUTPUT_TOKENS = 512;

    public const int MODEL_INPUT_LIMIT = 272_000;
    public const int MODEL_OUTPUT_LIMIT = 128_000;

    public static function reserveMicros(): int
    {
        return self::estimateMicros(self::RESERVED_INPUT_TOKENS, self::MAX_OUTPUT_TOKENS);
    }

    public static function estimateMicros(int $inputTokens, int $outputTokens): int
    {
        if ($inputTokens < 0 || $inputTokens > self::MODEL_INPUT_LIMIT
            || $outputTokens < 0 || $outputTokens > self::MODEL_OUTPUT_LIMIT
        ) {
            throw new InvalidArgumentException('Token counts exceed model limits.');
        }

        // The standard rates are 3 and 18 quarter-microdollars per token.
        return intdiv($inputTokens * 3 + $outputTokens * 18 + 3, 4);
    }
}
