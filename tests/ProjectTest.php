<?php

declare(strict_types=1);

namespace App\Tests;

use App\Project\Project;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectTest extends TestCase
{
    private const string UUID = 'e5ed4737-ffdc-49ea-b4bb-aabb83efbc15';

    public function testProjectAcceptsIanaTimezone(): void
    {
        $project = new Project(self::UUID, 'demo-sever', 'Demo Sever', 'Europe/Prague', true);

        self::assertSame(self::UUID, $project->id);
        self::assertSame('Europe/Prague', $project->timezone);
    }

    #[DataProvider('invalidProjectDetails')]
    public function testProjectRejectsInvalidDetails(string $slug, string $name, string $timezone): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Project(self::UUID, $slug, $name, $timezone, false);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidProjectDetails(): iterable
    {
        yield 'fixed offset' => ['demo-sever', 'Demo Sever', '+02:00'];
        yield 'unknown time zone' => ['demo-sever', 'Demo Sever', 'Europe/Missing'];
        yield 'system local time' => ['demo-sever', 'Demo Sever', 'localtime'];
        yield 'segment separator' => ['demo/sever', 'Demo Sever', 'UTC'];
        yield 'blank name' => ['demo-sever', '  ', 'UTC'];
    }
}
