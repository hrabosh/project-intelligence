<?php

declare(strict_types=1);

namespace App\Project;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

final class ProjectRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function add(Project $project): void
    {
        $this->connection->insert('project', [
            'id' => $project->id,
            'slug' => $project->slug,
            'name' => $project->name,
            'timezone' => $project->timezone,
            'is_demo' => $project->isDemo,
        ], ['is_demo' => Types::BOOLEAN]);
    }

    public function findBySlug(string $slug): ?Project
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, slug, name, timezone, is_demo FROM project WHERE slug = :slug',
            ['slug' => $slug],
        );

        if ($row === false) {
            return null;
        }

        return new Project(
            (string) $row['id'],
            (string) $row['slug'],
            (string) $row['name'],
            (string) $row['timezone'],
            (bool) $row['is_demo'],
        );
    }

    /** @return list<array{slug: string, name: string, is_demo: bool}> */
    public function listForNavigation(): array
    {
        return array_map(
            static fn (array $row): array => [
                'slug' => (string) $row['slug'],
                'name' => (string) $row['name'],
                'is_demo' => (bool) $row['is_demo'],
            ],
            $this->connection->fetchAllAssociative('SELECT slug, name, is_demo FROM project ORDER BY name, slug'),
        );
    }
}
