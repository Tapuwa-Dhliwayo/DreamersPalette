<?php

namespace App\Services\Worldbuilding\Atlas;

/**
 * Below-ground relief is illustrative. Keep a record on every site and
 * passage so the renderer never has to infer a tunnel from two nearby points.
 */
final class Strata
{
    public function project(array $realm, array $entities, array $facts): array
    {
        $rock = ($realm['substrate'] ?? null) === 'rock';
        if (! $rock && ($realm['seabed'] ?? null) !== 'floor') {
            return $realm;
        }

        $entries = $sites = [];
        $areas = collect($realm['chartAreas'] ?? [])->keyBy('id');
        foreach ($entities as $key => $entity) {
            if (($entity['realm'] ?? null) !== $realm['id'] || empty($entity['entryId']) || ! isset($entity['position']['x'], $entity['position']['y'])) {
                continue;
            }
            $entry = $entity['entryId'];
            $entries[$entry] = $key;
            $sites[$key] = ['entryId' => $entry, 'records' => $entity['rules'] ?? [], 'traits' => []];
            if (! $areas->has($key)) {
                // A point has no claimed extent. Register just its centre so
                // the same placement override moves its local relief too.
                $realm['chartAreas'][] = [
                    'id' => $key, 'kind' => strtolower($entity['type'] ?? 'site'), 'style' => 'site',
                    'x' => $entity['position']['x'], 'y' => $entity['position']['y'],
                ];
            }
        }
        if (empty($sites)) {
            return $realm;
        }

        $links = [];
        foreach ($facts as $fact) {
            $from = $entries[$fact['subject']] ?? null;
            if ($from === null || ($fact['state'] ?? 'current') !== 'current' || ($fact['confidence'] ?? 'certain') !== 'certain') {
                continue;
            }
            if ((isset($fact['space']) && 's'.$fact['space'] !== $realm['space'])
                || (isset($fact['layer']) && ! str_ends_with($realm['id'], '-'.$fact['layer']))) {
                continue;
            }
            $trait = $this->feature($fact);
            if ($trait) {
                $sites[$from]['traits'][$trait] = $fact['record'];
            }
            $to = $entries[$fact['object']] ?? null;
            if (! $to || $from === $to) {
                continue;
            }
            $relation = match ($fact['type']) {
                'connection' => empty($fact['second_object']) && in_array($fact['value'], ['entrance', 'underground_passage', 'sea_route'], true) ? $fact['value'] : null,
                'inside', 'embedded_in', 'adjacent_to', 'above', 'below' => $fact['type'],
                default => null,
            };
            if ($relation) {
                $links[] = ['from' => $from, 'to' => $to, 'relation' => $relation, 'record' => $fact['record']];
            }
        }
        $realm['strata'] = ['sites' => $sites, 'links' => $links];

        return $realm;
    }

    private function feature(array $fact): ?string
    {
        $value = strval($fact['value'] ?? '');

        return match ($fact['type']) {
            'geography' => in_array($value, ['network', 'cavern', 'corridor', 'reef', 'shallow', 'deep', 'abyssal', 'basin', 'ocean_current'], true) ? $value : null,
            'shape' => match (true) {
                preg_match('/\bterrac(?:es?|ed|ing)\b/iu', $value) === 1 => 'terraces',
                preg_match('/\b(?:chains?|series)\b/iu', $value) === 1 => 'chain',
                default => null,
            },
            'hazard' => preg_match('/\b(?:hydrothermal|thermal|hot)\s+vents?\b/iu', $value) === 1 ? 'vents' : null,
            'terrain', 'geology' => match (true) {
                preg_match('/\b(?:volcanic|basalt|lava)\b/iu', $value) === 1 => 'volcanic',
                preg_match('/\b(?:shelf|plateau|platform)\b/iu', $value) === 1 => 'plateau',
                preg_match('/\b(?:trench|canyon|chasm)\b/iu', $value) === 1 => 'trench',
                default => null,
            },
            'embedded_in' => 'embedded',
            default => null,
        };
    }
}
