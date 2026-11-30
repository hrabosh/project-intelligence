<?php

declare(strict_types=1);

namespace App\Brief;

interface BriefModel
{
    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $schema
     */
    public function generate(array $input, array $schema): ModelResult;
}
