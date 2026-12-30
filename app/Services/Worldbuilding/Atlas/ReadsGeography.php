<?php

namespace App\Services\Worldbuilding\Atlas;

use App\Models\World;
use App\Models\WorldGeographyRecord;
use App\Services\Worldbuilding\GeographyExtraction;
use Illuminate\Database\Eloquent\Collection;

trait ReadsGeography
{
    // ---------------------------------------------------------------- reading the stored geography

    private function load(World $world, Collection $readings): void
    {
        $names = $world->entries()->pluck('name', 'id');
        $this->entryNames = $names->all();
        $recovered = [];
        foreach ($readings as $reading) {
            /** @var WorldGeographyRecord $reading */
            foreach ($reading->extraction['places'] ?? [] as $place) {
                if ($place['nature'] === 'cosmological' && in_array($place['kind'], self::LAND, true)) {
                    $this->report['unsupported'][] = ($names[$place['entry']] ?? $place['entry']).' is cosmological and cannot be placed as terrestrial land.';

                    continue;
                }
                if ($names->has($place['entry'])) {
                    $this->places[$place['entry']] = [...$place, 'legacy' => in_array($reading->contract, ['v4', 'v5'], true), 'name' => $names[$place['entry']], 'record' => $reading->record_key];
                }
            }
            $coverage = $reading->extraction['coverage'] ?? [];
            foreach ($coverage['places'] ?? [] as $place) {
                if ($names->has($place['entry'])) {
                    $recovered[$place['entry']] = [...$place, 'legacy' => false, 'name' => $names[$place['entry']], 'record' => $reading->record_key];
                }
            }
            $extra = $reading->extraction['relief'] ?? [];
            $coast = $reading->extraction['coast'] ?? [];
            $review = $reading->extraction['reconciliation'] ?? [];
            $supported = [];
            foreach ($review['facts'] ?? [] as $claim) {
                if (GeographyExtraction::supportsReconciliation($claim, $names)) {
                    $supported[] = $claim;

                    continue;
                }
                $review['issues'][] = [
                    'type' => 'unsupported_evidence', 'entries' => [$claim['subject']],
                    'detail' => 'The quoted evidence does not establish '.str_replace('_', ' ', $claim['value'] ?? $claim['type']).'.',
                    'sources' => $claim['sources'],
                ];
            }
            $relief = array_filter($extra['facts'] ?? [], fn ($claim) => in_array($claim['type'], ['geography', 'continent_count', 'island_count', 'direction_in'], true));
            foreach ([...($reading->extraction['facts'] ?? []), ...$relief, ...($coast['facts'] ?? []), ...$supported, ...($coverage['facts'] ?? [])] as $fact) {
                if ($names->has($fact['subject'])
                    && ($fact['object'] === null || $names->has($fact['object']))
                    && ($fact['second_object'] === null || $names->has($fact['second_object']))) {
                    if ($fact['type'] === 'terrain') {
                        $fact['type'] = match ($fact['value']) {
                            'wet','arid' => 'climate',
                            'cavern' => 'geology',
                            default => 'terrain',
                        };
                    }
                    $resolvedPosition = $fact['type'] === 'position' && collect($supported)->contains(fn ($site) => $site['type'] === 'position'
                        && $site['subject'] === $fact['subject'] && $site['object'] !== null
                        && (str_contains($site['quote'], $fact['quote']) || str_contains($fact['quote'], $site['quote'])));
                    $measuredExtent = $fact['type'] === 'extent' && collect($coverage['facts'] ?? [])->contains(fn ($measure) => $measure['subject'] === $fact['subject']
                        && in_array($measure['type'], ['diameter_km', 'area_km2'], true)
                        && str_contains($measure['quote'], $fact['quote']));
                    if ((! $measuredExtent && in_array($fact['type'], ['geology', 'hazard', 'shape', 'vegetation', 'extent', 'biome'], true)) || ($fact['type'] === 'position' && ! $resolvedPosition)) {
                        $this->report['unsupported'][] = $names[$fact['subject']].' · '.$fact['type'].' recorded but not modelled: '.$fact['value'].' ('.$reading->record_key.').';
                    }
                    if (! $this->supportsBiomeFact($fact)) {
                        $this->report['unsupported'][] = $names[$fact['subject']].' has an unsupported '.$fact['type'].' reading: '.($fact['value'] ?? '(empty)').'.';

                        continue;
                    }
                    $this->facts[] = [...$fact, 'record' => $fact['record'] ?? $reading->record_key];
                }
            }
            foreach ([...($reading->extraction['issues'] ?? []), ...($extra['issues'] ?? []), ...($coast['issues'] ?? []), ...($review['issues'] ?? []), ...($coverage['issues'] ?? [])] as $issue) {
                $this->report['issues'][] = [...$issue, 'record' => $reading->record_key, 'names' => collect($issue['entries'])->map(fn ($id) => $names[$id] ?? null)->filter()->values()->all()];
            }
        }
        $this->places += $recovered;
        $this->adoptNamedRoutes();
        ksort($this->places);
        // A political place containing a separate capital describes its jurisdiction.
        foreach ($this->factsOf('inside') as $fact) {
            $host = $fact['object'];
            $place = $this->places[$host] ?? null;
            if (($place['kind'] ?? null) === 'settlement' && $place['nature'] === 'political'
                && empty($place['settlement']) && $host !== $fact['subject']
                && ($this->places[$fact['subject']]['settlement'] ?? null) === 'capital') {
                $this->places[$host]['kind'] = 'territory';
            }
        }
        $this->readLandDirectionsFromQuotes();
        $this->readEquatorFromQuotes();
        $this->factIndex = null;
        $this->facts = collect($this->facts)->sortBy(fn (array $fact): string => implode('|', [$fact['type'], $fact['subject'], $fact['object'], $fact['second_object'], $fact['value'], $fact['number'], $fact['record']]))->values()->all();
    }

    /** A route record can name itself as the common endpoint without listing a place. */
    private function adoptNamedRoutes(): void
    {
        $routes = collect($this->facts)->where('type', 'connection')->where('value', 'sky_route')->groupBy('record');
        foreach ($routes as $record => $links) {
            if (! str_starts_with($record, 'entry:')) {
                continue;
            }
            $id = (int) substr($record, 6);
            if (isset($this->places[$id]) || ! isset($this->entryNames[$id])) {
                continue;
            }
            $ends = $links->filter(fn ($link) => in_array($id, [$link['subject'], $link['object']], true))
                ->flatMap(fn ($link) => [$link['subject'], $link['object']])->unique()->reject(fn ($end) => $end === $id);
            if ($ends->count() >= 2) {
                $this->places[$id] = ['entry' => $id, 'name' => $this->entryNames[$id], 'kind' => 'sky_area',
                    'nature' => 'physical', 'layer' => 'sky', 'legacy' => false, 'settlement' => null,
                    'record' => $record, 'quote' => $links->first()['quote']];
            }
        }
    }

    private function supportsBiomeFact(array $fact): bool
    {
        $value = $fact['value'];

        return match ($fact['type']) {
            'terrain' => $value === 'coast' || (is_string($value) && $this->biomeOfTerrain($value) !== null),
            'climate' => in_array($value, self::CLIMATES, true),
            'size' => isset(self::SIZE_RADIUS[$value]),
            'direction_in', 'direction_from' => isset(self::DIRECTIONS[$value]),
            'connection' => in_array($value, ['land_bridge', 'road', 'river', 'sea_route', 'entrance', 'underground_passage', 'realm_crossing', 'sky_route'], true),
            default => true,
        };
    }

    /** A place description can itself explicitly name a direction that the reading omitted as a separate fact. */
    private function readLandDirectionsFromQuotes(): void
    {
        foreach ($this->places as $id => $place) {
            if (! in_array($place['kind'], ['continent', 'island', 'archipelago'], true)) {
                continue;
            }
            $name = preg_quote($place['name'], '/');
            $kind = $place['kind'];
            // A directional adjective in a place's own declaration is evidence. A direction in a later
            // phrase (such as a coast inside the place) or relative to a named parent is not.
            $pattern = '/^'.$name.'\s+is\s+(?:a|an|the)\s+(?:(?:tiny|small|medium|large|vast|detached|isolated|remote)[,\s]+)*'
                .'((?:north|south)(?:east|west)?|east|west)ern\s+(?:frontier\s+)?'.$kind.'(?=$|[.!?]|\s+(?:beyond|across)\b)/iu';
            if (! $place['legacy'] || ! preg_match($pattern, $place['quote'], $match)) {
                continue;
            }
            $this->facts[] = [
                'type' => 'direction_in', 'subject' => $id, 'object' => null, 'second_object' => null,
                'value' => strtolower($match[1]), 'number' => null, 'quote' => $match[0], 'record' => $place['record'],
                'from_place_quote' => true,
            ];
        }
    }

    /** Land that is declared to lie on the equator carries that as a fact of its own declaration. */
    private function readEquatorFromQuotes(): void
    {
        foreach ($this->places as $id => $place) {
            if (! in_array($place['kind'], self::LAND, true)) {
                continue;
            }
            // only the opening sentence is the place's own declaration; "south of the equator" is not "on" it
            $pattern = '/^'.preg_quote($place['name'], '/').'\b[^.!?]*?(?:\b(?:on|at|astride|along|straddling)\s+the\s+equator\b|\bequatorial\b)/iu';
            if (! $place['legacy'] || ! preg_match($pattern, $place['quote'], $match)) {
                continue;
            }
            $this->facts[] = [
                'type' => 'on_equator', 'subject' => $id, 'object' => null, 'second_object' => null,
                'value' => null, 'number' => null, 'quote' => $match[0], 'record' => $place['record'],
                'from_place_quote' => true,
            ];
        }
    }

    /**
     * Keep multiple membership edges. Only incompatible scalar claims and circular
     * ocean dependencies are excluded from the conventional layout.
     */
    private function removeContradictions(): void
    {
        $conflicted = $combined = [];
        $groups = [];
        foreach ($this->facts as $index => $fact) {
            if (array_key_exists($fact['type'], self::SINGLE_VALUED)) {
                $groups[$fact['type'].'|'.$fact['subject'].'|'.(self::SINGLE_VALUED[$fact['type']] ? $fact['object'] : '')][] = $index;
            }
        }
        foreach ($groups as $indexes) {
            $values = collect($indexes)->map(fn (int $i): string => $this->facts[$i]['value'].'|'.$this->facts[$i]['number'])->unique();
            if ($values->count() === 1) {
                continue;
            }
            $first = $indexes[0];
            $type = $this->facts[$first]['type'];
            if (in_array($type, ['direction_from', 'direction_in'], true)) {
                $bearing = $this->combinedBearing($indexes);
                if ($bearing !== null) {
                    // Keep the independent quotes unchanged in the evidence graph.
                    $this->facts[$first]['value'] = $bearing;
                    array_push($combined, ...array_slice($indexes, 1));

                    continue;
                }
            }
            $conflicted = [...$conflicted, ...$indexes];
        }
        $containers = [];
        foreach ($this->facts as $index => $fact) {
            if ($this->isContainment($fact)) {
                $containers[$fact['subject']][$fact['object']][] = $index;
            }
        }
        $conflicted = [...$conflicted, ...$this->removeCyclicOceanContainers($containers)];
        $conflicted = array_unique($conflicted);
        foreach (collect($conflicted)->groupBy(fn (int $i) => $this->facts[$i]['subject']) as $subject => $indexes) {
            $this->report['issues'][] = [
                'type' => 'contradiction', 'entries' => [(int) $subject], 'mention' => null, 'names' => [$this->nameOf((int) $subject)],
                'detail' => 'Records disagree about '.$this->nameOf((int) $subject).': '.$indexes->map(fn (int $i) => '“'.$this->facts[$i]['quote'].'” ('.$this->facts[$i]['record'].')')->implode('; '),
                'record' => $this->facts[$indexes->first()]['record'],
            ];
        }
        $this->facts = array_values(array_diff_key($this->facts, array_flip([...$conflicted, ...$combined])));
        $this->factIndex = null;
    }

    private function combinedBearing(array $indexes): ?string
    {
        $components = [0, 0];
        foreach ($indexes as $index) {
            $direction = $this->facts[$index]['value'];
            if ($direction === 'centre') {
                return null;
            }
            foreach (self::DIRECTIONS[$direction] as $axis => $offset) {
                $sign = $offset <=> 0;
                if ($components[$axis] * $sign < 0) {
                    return null;
                }
                $components[$axis] = $sign ?: $components[$axis];
            }
        }
        foreach (self::DIRECTIONS as $direction => [$east, $south]) {
            if ([$east <=> 0, $south <=> 0] === $components) {
                return $direction;
            }
        }

        return null;
    }

    /** An ocean can hold an island territory and its ports, but it cannot also lie inside them. */
    private function removeCyclicOceanContainers(array &$containers): array
    {
        $invalid = [];
        foreach ($containers as $ocean => $parents) {
            if (($this->places[$ocean]['kind'] ?? null) !== 'ocean') {
                continue;
            }
            foreach ($parents as $parent => $indexes) {
                if ($parent === $ocean || $this->holds($containers, $ocean, $parent)) {
                    $invalid = [...$invalid, ...$indexes];
                    unset($containers[$ocean][$parent]);
                }
            }
        }

        return $invalid;
    }

    private function isContainment(array $fact): bool
    {
        return in_array($fact['type'], ['inside', 'member_of', 'part_of'], true) || ($fact['type'] === 'direction_in' && $fact['object'] !== null);
    }

    /** Whether $outer is an ancestor of $inner through stated containment. */
    private function holds(array $containers, int $outer, int $inner, array $seen = []): bool
    {
        foreach (array_keys($containers[$inner] ?? []) as $parent) {
            if ($parent === $outer || (! isset($seen[$parent]) && $this->holds($containers, $outer, $parent, $seen + [$parent => true]))) {
                return true;
            }
        }

        return false;
    }

    /** The innermost container each place is stated to lie in. Containers that are not places themselves (a world, a plane) are ignored. */
    private function findContainers(): void
    {
        $candidates = [];
        foreach ($this->facts as $fact) {
            if ($this->isContainment($fact) && isset($this->places[$fact['subject']], $this->places[$fact['object']])
                && ! in_array($this->places[$fact['object']]['kind'], ['world', 'plane'], true)) {
                $candidates[$fact['subject']][$fact['object']] = true;
            }
        }
        foreach ($candidates as $subject => $parents) {
            $ids = array_keys($parents);
            sort($ids);
            // a container on the place's own level holds it; one on another level is what it lies over or under
            $onOwnLevel = array_values(array_filter($ids, fn (int $id): bool => $this->levelOfEntry($id) === $this->levelOfEntry($subject)));
            $this->parent[$subject] = $this->innermost($candidates, $onOwnLevel !== [] ? $onOwnLevel : $ids);
            $otherLevel = array_values(array_filter($ids, fn (int $id): bool => $id !== $this->parent[$subject] && $this->levelOfEntry($id) !== $this->levelOfEntry($subject)));
            if ($otherLevel !== []) {
                $this->overLevel[$subject] = $this->innermost($candidates, $otherLevel);
            }
        }
    }

    /** The container no other stated container lies inside. */
    private function innermost(array $candidates, array $ids): int
    {
        return collect($ids)->first(fn (int $p): bool => ! collect($ids)->contains(fn (int $q): bool => $q !== $p && $this->within($candidates, $q, $p))) ?? $ids[0];
    }

    /** The level a place declares for itself: the surface unless its own record puts it in the sky or below. */
    private function levelOfEntry(int $id): string
    {
        return match ($this->places[$id]['layer'] ?? null) {
            null => 'surface',
            'sky' => 'sky',
            'underground' => 'underground', 'undersea' => 'undersea',
            default => $this->places[$id]['layer'],
        };
    }

    /**
     * Land made of parts is drawn as those parts. A continent's own children are parts when they are
     * tied to each other by a bridge, a size comparison or a direction; a land declared a supercontinent
     * also takes the children it gives a direction in itself.
     */
    private function findGroups(): void
    {
        foreach ($this->places as $id => $place) {
            if (! in_array($place['kind'], ['continent', 'supercontinent'], true) || $this->layerOf($id) !== 'surface') {
                continue;
            }
            $parts = $this->partsOf($id);
            if (count($parts) < 2) {
                continue;
            }
            $this->groupParts[$id] = $parts;
            foreach ($parts as $part) {
                $this->groupOf[$part] = $id;
            }
        }
    }

    private function partsOf(int $id): array
    {
        $candidates = $this->children($id, fn (int $child): bool => in_array($this->places[$child]['kind'], [...self::LAND, 'region', 'territory'], true));
        $declaredSuper = $this->places[$id]['kind'] === 'supercontinent' || $this->declaresSupercontinent($id);
        // A direction between two regions is stated inside every ordinary continent, so on its own it
        // does not make them parts; a bridge or a size comparison between them does.
        $siblingTies = collect($this->facts)->filter(fn (array $fact): bool => $fact['type'] === 'larger_than'
            || ($fact['type'] === 'connection' && $fact['value'] === 'land_bridge'));
        $tied = [];
        foreach ($candidates as $child) {
            $isTied = $siblingTies->contains(fn (array $fact): bool => ($fact['subject'] === $child && in_array($fact['object'], $candidates, true) && $fact['object'] !== $child)
                || ($fact['object'] === $child && in_array($fact['subject'], $candidates, true) && $fact['subject'] !== $child));
            $hasDirectionOnIt = $declaredSuper && collect($this->factsOf('direction_in'))->contains(fn (array $fact): bool => $fact['subject'] === $child && $fact['object'] === $id);
            if ($isTied || $hasDirectionOnIt) {
                $tied[] = $child;
            }
        }

        return $tied;
    }

    private function declaresSupercontinent(int $id): bool
    {
        $pattern = '/^'.preg_quote($this->places[$id]['name'], '/').'\s+is\s+(?:an?|the)\s+(?:[\w,-]+\s+){0,3}supercontinent\b/iu';

        return $this->places[$id]['legacy'] && preg_match($pattern, $this->places[$id]['quote']) === 1;
    }

    private function within(array $candidates, int $inner, int $outer, array $seen = []): bool
    {
        foreach (array_keys($candidates[$inner] ?? []) as $parent) {
            if ($parent === $outer || (! isset($seen[$parent]) && $this->within($candidates, $parent, $outer, $seen + [$parent => true]))) {
                return true;
            }
        }

        return false;
    }
}
