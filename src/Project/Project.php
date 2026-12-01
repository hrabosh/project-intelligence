<?php

declare(strict_types=1);

namespace App\Project;

use Symfony\Component\Uid\Uuid;

final readonly class Project
{
    public const string DEFAULT_TIMEZONE = 'Europe/Prague';
    public const string SLUG_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

    public function __construct(
        public string $id,
        public string $slug,
        public string $name,
        public string $timezone,
        public bool $isDemo,
    ) {
        if (!Uuid::isValid($id)) {
            throw new \InvalidArgumentException('Identifikátor projektu musí být UUID.');
        }

        if (strlen($slug) > 80 || !preg_match('/\A'.self::SLUG_PATTERN.'\z/', $slug)) {
            throw new \InvalidArgumentException('Slug může mít nejvýše 80 znaků. Použijte malá písmena bez diakritiky, číslice a spojovníky mezi částmi.');
        }

        if (trim($name) === '' || mb_strlen($name) > 160) {
            throw new \InvalidArgumentException('Název projektu musí mít 1 až 160 znaků.');
        }

        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException('Zadejte platné časové pásmo IANA.');
        }
    }
}
