<?php

declare(strict_types=1);

namespace App\Brief;

/**
 * @phpstan-import-type Finding from BriefEvidence
 * @phpstan-import-type BriefInput from BriefEvidence
 * @phpstan-type Entry array{text:string,source:string,snapshot_id:int,period:array<string,string>,template?:string}
 * @phpstan-type Presentation array{observations:list<Entry>,hypotheses:list<Entry>,recommendations:list<Entry>,gaps:list<string>}
 */
final class BriefPresentation
{
    private const array LIMITS = ['observations' => 4, 'hypotheses' => 2, 'recommendations' => 3];

    private const array HYPOTHESES = [
        'monitor_recovery' => 'Neúspěšné kontroly mohou souviset s přechodnou poruchou služby nebo měření.',
        'incident_context' => 'Opakované incidenty mohou mít společný kontext. Shodu je potřeba ověřit v časové ose.',
        'search_mix' => 'Změna kliknutí může souviset se skladbou výsledků nebo mírou prokliku.',
        'search_visibility' => 'Změna impresí může souviset s poptávkou nebo s viditelností stránek.',
    ];

    private const array RECOMMENDATIONS = [
        'check_monitors' => 'Ověřte stav monitorů s neúspěšnou kontrolou v Better Stack.',
        'review_incidents' => 'Projděte časovou osu potvrzených incidentů a dohledatelné související události.',
        'review_clicks' => 'Prověřte stránky a dotazy s největší doloženou změnou kliknutí.',
        'review_impressions' => 'Prověřte změnu impresí a pozic pro stejné období a filtry v Search Console.',
    ];

    private const array GAPS = [
        'operations_missing' => 'Pro tento místní den chybí úplný provozní přehled.',
        'search_missing' => 'Search Console zatím nemá úplné srovnání pro tento běh.',
        'search_stale' => 'Poslední úplné období Search Console je starší než pět dnů v pásmu zdroje.',
        'search_incomplete' => 'Novější import ze Search Console se nepodařilo dokončit.',
    ];

    /** @param BriefInput $input
     *  @return array<string,mixed>
     */
    public function modelInput(array $input): array
    {
        foreach ($input['findings'] as &$finding) {
            $choices = $this->choices($finding);
            $finding['hypotheses'] = $choices[0] === null ? [] : [$choices[0]];
            $finding['recommendations'] = $choices[1] === null ? [] : [$choices[1]];
        }
        unset($finding);

        return $input;
    }

    /** @param BriefInput $input
     *  @return array<string,mixed>
     */
    public function schema(array $input): array
    {
        $refs = array_column($input['findings'], 'ref');
        $properties = [];
        foreach (['observations' => ['fact'], 'hypotheses' => array_keys(self::HYPOTHESES), 'recommendations' => array_keys(self::RECOMMENDATIONS)] as $type => $templates) {
            $properties[$type] = [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['ref', 'template'],
                    'properties' => [
                        'ref' => ['type' => 'string', 'enum' => $refs],
                        'template' => ['type' => 'string', 'enum' => $templates],
                    ],
                ],
            ];
        }

        return ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false, 'required' => array_keys($properties)];
    }

    /** @param BriefInput $input
     *  @return Presentation
     */
    public function fallback(array $input): array
    {
        return [
            'observations' => array_map(fn (array $fact): array => $this->entry($fact, $this->fact($fact)), $input['findings']),
            'hypotheses' => [],
            'recommendations' => [],
            'gaps' => array_map(static fn (string $gap): string => self::GAPS[$gap], $input['gaps']),
        ];
    }

    /** @param BriefInput $input
     *  @return Presentation|null
     */
    public function validate(string $json, array $input): ?array
    {
        if (strlen($json) > 4096) {
            return null;
        }

        $model = json_decode($json, false, 8);
        if (!$model instanceof \stdClass || count(get_object_vars($model)) !== count(self::LIMITS)) {
            return null;
        }

        $findings = array_column($input['findings'], null, 'ref');
        $rendered = $this->fallback($input);
        foreach (self::LIMITS as $type => $limit) {
            $items = $model->$type ?? null;
            if (!is_array($items) || count($items) > $limit) {
                return null;
            }

            $entries = [];
            $seen = [];
            foreach ($items as $item) {
                if (!$item instanceof \stdClass || count(get_object_vars($item)) !== 2
                    || !is_string($item->ref ?? null) || !is_string($item->template ?? null)
                    || !isset($findings[$item->ref]) || isset($seen[$item->ref])
                ) {
                    return null;
                }

                $fact = $findings[$item->ref];
                [$hypothesis, $recommendation] = $this->choices($fact);
                $text = match ($type) {
                    'observations' => $item->template === 'fact' ? $this->fact($fact) : null,
                    'hypotheses' => $item->template === $hypothesis ? self::HYPOTHESES[$hypothesis] : null,
                    'recommendations' => $item->template === $recommendation ? self::RECOMMENDATIONS[$recommendation] : null,
                };
                if ($text === null) {
                    return null;
                }
                $seen[$item->ref] = true;
                $entry = $this->entry($fact, $text);
                if ($type === 'recommendations') {
                    $entry['template'] = $item->template;
                }
                $entries[] = $entry;
            }

            if ($type !== 'observations' || $entries !== []) {
                $rendered[$type] = $entries;
            }
        }

        return $rendered;
    }

    /** @param Finding $fact
     *  @return array{?string,?string}
     */
    private function choices(array $fact): array
    {
        $v = $fact['values'];

        return match ($fact['kind']) {
            'monitors_down' => $v['count'] > 0 ? ['monitor_recovery', 'check_monitors'] : [null, null],
            'confirmed_incidents' => $v['count'] > 1 ? ['incident_context', 'review_incidents'] : [null, null],
            'clicks' => $v['current'] !== $v['previous'] ? ['search_mix', 'review_clicks'] : [null, null],
            'impressions' => $v['current'] !== $v['previous'] ? ['search_visibility', 'review_impressions'] : [null, null],
            default => [null, null],
        };
    }

    /** @param Finding $fact */
    private function fact(array $fact): string
    {
        $v = $fact['values'];

        return match ($fact['kind']) {
            'monitors_down' => sprintf('Poslední známý stav „down“ má %d z %d přiřazených monitorů.', $v['count'], $v['monitors']),
            'confirmed_incidents' => sprintf('Zdroj eviduje %d potvrzených incidentů zahájených ve sledovaném období.', $v['count']),
            'clicks' => sprintf('Kliknutí z Google vyhledávání se změnila z %d na %d (změna %+d).', $v['previous'], $v['current'], $v['current'] - $v['previous']),
            'impressions' => sprintf('Imprese z Google vyhledávání se změnily z %d na %d (změna %+d).', $v['previous'], $v['current'], $v['current'] - $v['previous']),
            default => throw new \LogicException('Unknown brief finding.'),
        };
    }

    /** @param Finding $fact
     *  @return Entry
     */
    private function entry(array $fact, string $text): array
    {
        return ['source' => $fact['source'], 'snapshot_id' => $fact['snapshot_id'], 'text' => $text, 'period' => $fact['period']];
    }
}
