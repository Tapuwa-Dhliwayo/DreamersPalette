<?php

namespace App\Services\Worldbuilding;

use App\Models\World;
use App\Models\WorldCalendar;
use App\Models\WorldGeographyRecord;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Turns a world's stored geography (what extraction read from its records) into the atlas
 * engine's multi-realm definition. Nothing here calls a model and nothing names a particular
 * world: the same facts always give the same definition. Positions follow the stated facts;
 * where the records say nothing, the compiler picks a stable spot from the place's own id and
 * marks the place as proposed. Places it cannot represent are listed in the report, never guessed.
 */
class AtlasCompiler
{
    public const W = 2048;

    public const H = 1280;

    private const MARGIN = 90;

    private const LAND = ['continent', 'supercontinent', 'island', 'archipelago'];

    private const WATER = ['ocean', 'sea', 'lake', 'bay', 'strait'];

    private const AREA_KINDS = ['region', 'territory', 'mountain_range', 'hills', 'forest', 'desert', 'plain', 'wetland', 'ice_field', 'volcano', 'landmark', 'underground_area', 'sky_area'];

    private const SINGLE_VALUED = ['direction_in' => true, 'direction_from' => true, 'size' => false, 'climate' => false, 'elevation' => false, 'orbital_order' => false, 'orbital_period_days' => false];

    private const DIRECTIONS = [
        'north' => [0, -1], 'northeast' => [0.7071, -0.7071], 'east' => [1, 0], 'southeast' => [0.7071, 0.7071],
        'south' => [0, 1], 'southwest' => [-0.7071, 0.7071], 'west' => [-1, 0], 'northwest' => [-0.7071, -0.7071], 'centre' => [0, 0],
    ];

    private const REALMS = [
        'surface' => ['label' => 'Surface', 'tone' => 'teal', 'palette' => ['grazing belt', 'open plains', 'farmland', 'heartland', 'hills', 'forest', 'jungle', 'wildlands', 'mountains', 'high peaks', 'desert', 'dune sea', 'mesa country', 'volcanic slopes', 'marsh', 'savanna', 'tundra', 'taiga', 'ice']],
        'sky' => ['label' => 'Sky', 'tone' => 'gold', 'palette' => ['fragment meadow', 'pale stone', 'forest', 'farmland', 'tower stone']],
        'underground' => ['label' => 'Underground', 'tone' => 'violet', 'palette' => ['crystal ridge', 'pale stone', 'violet forest', 'heath', 'obsidian', 'basalt fields', 'marsh']],
    ];

    /** @var array<int, array> */
    private array $places = [];

    private array $facts = [];

    private array $report = [];

    /** @var array<int, int> innermost stated container of each place */
    private array $parent = [];

    /** @var array<int, array{x: float, y: float, r: float}> where each drawn place sits */
    private array $at = [];

    private array $landmasses = [];

    private array $entities = [];

    private array $checks = [];

    private array $entryNames = [];

    /** facts grouped by type, built on first use */
    private ?array $byType = null;

    /** stated land bridges between top-level landmasses */
    private array $bridges = [];

    public function compile(World $world, string $seed, ?Collection $readings = null): array
    {
        $extraction = app(GeographyExtraction::class);
        $readings ??= $extraction->currentReadings($world);
        $source = $extraction->sourceFingerprint($readings);
        $this->reset();
        $this->load($world, $readings);
        $this->removeContradictions();
        $this->findContainers();

        $tops = $this->topLandmasses();
        if ($tops === []) {
            return ['definition' => null, 'report' => $this->finishedReport(), 'source' => $source];
        }
        $this->layOutTopLevel($tops);
        foreach ($tops as $id) {
            $this->addLandmass($id);
        }
        $this->addGroups();
        // surface interiors first, so a sky or underground place can sit over a region or a settlement
        $this->addInterior();
        $this->addLayerLandmasses();
        $this->addInterior();
        $this->addSettlementChecks();
        $this->addOpenWater();
        $this->addTopLevelChecks($tops);
        $this->reportUndrawn();

        return ['definition' => $this->definition($world, $seed), 'report' => $this->finishedReport(), 'source' => $source];
    }

    private function reset(): void
    {
        $this->places = $this->facts = $this->parent = $this->at = $this->landmasses = $this->entities = $this->checks = $this->entryNames = [];
        $this->report = ['drawn' => [], 'proposed' => [], 'not_drawn' => [], 'issues' => [], 'unsupported' => [], 'checks' => 0];
        $this->bridges = [];
        $this->byType = null;
    }

    // ---------------------------------------------------------------- reading the stored geography

    private function load(World $world, Collection $readings): void
    {
        $names = $world->entries()->pluck('name', 'id');
        $this->entryNames = $names->all();
        foreach ($readings as $reading) {
            /** @var WorldGeographyRecord $reading */
            foreach ($reading->extraction['places'] ?? [] as $place) {
                if ($names->has($place['entry'])) {
                    $this->places[$place['entry']] = [...$place, 'name' => $names[$place['entry']], 'record' => $reading->record_key];
                }
            }
            foreach ($reading->extraction['facts'] ?? [] as $fact) {
                if ($names->has($fact['subject'])
                    && ($fact['object'] === null || $names->has($fact['object']))
                    && ($fact['second_object'] === null || $names->has($fact['second_object']))) {
                    $this->facts[] = [...$fact, 'record' => $reading->record_key];
                }
            }
            foreach ($reading->extraction['issues'] ?? [] as $issue) {
                $this->report['issues'][] = [...$issue, 'record' => $reading->record_key, 'names' => collect($issue['entries'])->map(fn ($id) => $names[$id] ?? null)->filter()->values()->all()];
            }
        }
        ksort($this->places);
        $this->readLandDirectionsFromQuotes();
        $this->facts = collect($this->facts)->sortBy(fn (array $fact): string => implode('|', [$fact['type'], $fact['subject'], $fact['object'], $fact['second_object'], $fact['value'], $fact['number'], $fact['record']]))->values()->all();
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
            if (! preg_match($pattern, $place['quote'], $match)) {
                continue;
            }
            $this->facts[] = [
                'type' => 'direction_in', 'subject' => $id, 'object' => null, 'second_object' => null,
                'value' => strtolower($match[1]), 'number' => null, 'quote' => $match[0], 'record' => $place['record'],
                'from_place_quote' => true,
            ];
        }
    }

    /**
     * Records that disagree cancel out: a single-valued fact stated differently by two records, or a
     * place said to lie inside two containers neither of which holds the other. Both sides are left
     * off the map and reported, because choosing one would be deciding canon.
     */
    private function removeContradictions(): void
    {
        $conflicted = [];
        $groups = [];
        foreach ($this->facts as $index => $fact) {
            if (array_key_exists($fact['type'], self::SINGLE_VALUED)) {
                $groups[$fact['type'].'|'.$fact['subject'].'|'.(self::SINGLE_VALUED[$fact['type']] ? $fact['object'] : '')][] = $index;
            }
        }
        foreach ($groups as $indexes) {
            $values = collect($indexes)->map(fn (int $i): string => $this->facts[$i]['value'].'|'.$this->facts[$i]['number'])->unique();
            if ($values->count() > 1) {
                $conflicted = [...$conflicted, ...$indexes];
            }
        }
        $containers = [];
        foreach ($this->facts as $index => $fact) {
            if ($this->isContainment($fact)) {
                $containers[$fact['subject']][$fact['object']][] = $index;
            }
        }
        foreach ($containers as $subject => $parents) {
            $ids = array_keys($parents);
            foreach ($ids as $a) {
                foreach ($ids as $b) {
                    if ($a < $b && ! $this->holds($containers, $a, $b) && ! $this->holds($containers, $b, $a)) {
                        $conflicted = [...$conflicted, ...$parents[$a], ...$parents[$b]];
                    }
                }
            }
        }
        $conflicted = array_unique($conflicted);
        foreach (collect($conflicted)->groupBy(fn (int $i) => $this->facts[$i]['subject']) as $subject => $indexes) {
            $this->report['issues'][] = [
                'type' => 'contradiction', 'entries' => [(int) $subject], 'mention' => null, 'names' => [$this->nameOf((int) $subject)],
                'detail' => 'Records disagree about '.$this->nameOf((int) $subject).': '.$indexes->map(fn (int $i) => '“'.$this->facts[$i]['quote'].'” ('.$this->facts[$i]['record'].')')->implode('; '),
                'record' => $this->facts[$indexes->first()]['record'],
            ];
        }
        $this->facts = array_values(array_diff_key($this->facts, array_flip($conflicted)));
        $this->byType = null;
    }

    private function isContainment(array $fact): bool
    {
        return $fact['type'] === 'inside' || ($fact['type'] === 'direction_in' && $fact['object'] !== null);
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
            // the innermost: the container no other container lies inside
            sort($ids);
            // the innermost: the one no other stated container lies inside
            $innermost = collect($ids)->first(fn (int $p): bool => ! collect($ids)->contains(fn (int $q): bool => $q !== $p && $this->within($candidates, $q, $p)));
            $this->parent[$subject] = $innermost ?? $ids[0];
        }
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

    // ---------------------------------------------------------------- the top level: continents and islands

    /** Land at the top of the surface: continents and islands with no drawn landmass around them. */
    private function topLandmasses(): array
    {
        return array_values(array_filter(array_keys($this->places), fn (int $id): bool => $this->layerOf($id) === 'surface' && ! $this->isGroup($id)
            && ((in_array($this->places[$id]['kind'], self::LAND, true) && $this->landAncestor($id) === null) || $this->isPortion($id))));
    }

    /** A region of a supercontinent drawn as its parts is one of those parts: its land is the supercontinent's land. */
    private function isPortion(int $id): bool
    {
        $parent = $this->parent[$id] ?? null;

        return $parent !== null && in_array($this->places[$id]['kind'], ['region', 'territory'], true) && $this->isGroup($parent);
    }

    /** A supercontinent whose parts have their own entries is drawn as those parts; it is the group they belong to. */
    private function isGroup(int $id): bool
    {
        return $this->places[$id]['kind'] === 'supercontinent' && $this->children($id, fn (int $child): bool => in_array($this->places[$child]['kind'], self::LAND, true)) !== [];
    }

    private function landAncestor(int $id): ?int
    {
        for ($parent = $this->parent[$id] ?? null, $guard = 0; $parent !== null && $guard < 20; $parent = $this->parent[$parent] ?? null, $guard++) {
            if (in_array($this->places[$parent]['kind'], self::LAND, true) && ! $this->isGroup($parent)) {
                return $parent;
            }
        }

        return null;
    }

    private function children(int $id, ?callable $filter = null): array
    {
        return array_values(array_filter(array_keys($this->parent), fn (int $child): bool => $this->parent[$child] === $id && ($filter === null || $filter($child))));
    }

    private function layerOf(int $id, int $depth = 0): string
    {
        // a place with no level of its own is on the level of what it lies inside
        $parent = $this->parent[$id] ?? null;
        if ($this->places[$id]['layer'] === null && $parent !== null && $depth < 20) {
            return $this->layerOf($parent, $depth + 1);
        }

        return match ($this->places[$id]['layer']) {
            null => 'surface',
            'sky' => 'sky',
            'underground', 'undersea' => 'underground',
            'other_plane' => 'other_plane',
        };
    }

    /**
     * Places continents and islands on the map. Stated directions between them come first; a place
     * linked to nothing placed is set where the world's own description puts it, or else in the
     * nearest open water to the centre, which is marked as proposed.
     */
    private function layOutTopLevel(array $tops): void
    {
        $radius = collect($tops)->mapWithKeys(fn (int $id): array => [$id => $this->radiusOf($id)])->all();
        $radius = $this->applyLargerThan($radius);
        $links = $this->linksBetween($tops);
        $absolute = $this->absoluteSpots($tops);
        $placed = [];
        $stated = [];

        $order = $absolute !== [] ? array_keys($absolute) : [collect($tops)->sortBy(fn (int $id): array => [-count($links[$id] ?? []), -$radius[$id], $id])->first()];
        foreach ($order as $id) {
            $placed[$id] = $absolute[$id] ?? [self::W / 2, self::H / 2];
            $stated[$id] = isset($absolute[$id]);
        }
        while (count($placed) < count($tops)) {
            $next = collect($tops)->reject(fn (int $id): bool => isset($placed[$id]))
                ->sortBy(fn (int $id): array => [-collect($links[$id] ?? [])->filter(fn (array $link): bool => isset($placed[$link['other']]))->count(), $id])->first();
            $from = collect($links[$next] ?? [])->filter(fn (array $link): bool => isset($placed[$link['other']]));
            if ($from->isNotEmpty()) {
                $spots = $from->map(fn (array $link): array => $this->spotFrom($placed[$link['other']], $link, $radius[$next], $radius[$link['other']], $placed));
                $placed[$next] = [$spots->avg(0), $spots->avg(1)];
                $stated[$next] = true;
            } else {
                $placed[$next] = $absolute[$next] ?? $this->openSpot($placed, $radius, $radius[$next]);
                $stated[$next] = isset($absolute[$next]);
            }
        }
        $placed = $this->separate($placed, $radius, $links, $absolute);
        [$placed, $radius] = $this->fitToFrame($placed, $radius);
        foreach ($tops as $id) {
            $direction = $this->worldDirection($id);
            if ($stated[$id] || $direction === null) {
                continue;
            }
            $spot = $this->openSpotInDirection($id, $direction, $placed, $radius);
            if ($spot !== null) {
                $placed[$id] = $spot;
                $stated[$id] = true;
            }
        }
        foreach ($tops as $id) {
            $this->at[$id] = ['x' => round($placed[$id][0], 1), 'y' => round($placed[$id][1], 1), 'r' => round($radius[$id], 1), 'stated' => $stated[$id]];
        }
        $this->bridges = collect($links)->flatten(1)->where('kind', 'land_bridge')
            ->unique(fn (array $bridge): string => $bridge['self'].'-'.$bridge['other'])->all();
    }

    private function radiusOf(int $id): float
    {
        $size = $this->factValue($id, 'size');

        return match ($size) {
            'vast' => 300.0, 'large' => 220.0, 'medium' => 160.0, 'small' => 105.0, 'tiny' => 60.0,
            null => match ($this->places[$id]['kind']) {
                'supercontinent' => 300.0, 'continent', 'region', 'territory' => 200.0, 'archipelago' => 120.0, 'island' => 70.0,
            },
        };
    }

    /** A stated "larger than" wins over a default size: the smaller place shrinks until it holds. */
    private function applyLargerThan(array $radius): array
    {
        for ($round = 0; $round < 4; $round++) {
            foreach ($this->factsOf('larger_than') as $fact) {
                if (isset($radius[$fact['subject']], $radius[$fact['object']]) && $radius[$fact['subject']] < $radius[$fact['object']] * 1.25) {
                    $radius[$fact['object']] = max(40.0, $radius[$fact['subject']] / 1.25);
                }
            }
        }

        return $radius;
    }

    /** Stated spatial links between top-level places, seen from each side. */
    private function linksBetween(array $tops): array
    {
        $isTop = array_flip($tops);
        $links = [];
        $add = function (int $a, int $b, string $kind, ?string $direction) use (&$links): void {
            $links[$a][] = ['other' => $b, 'kind' => $kind, 'direction' => $direction, 'self' => $a];
            $links[$b][] = ['other' => $a, 'kind' => $kind, 'direction' => $direction ? $this->opposite($direction) : null, 'self' => $b];
        };
        foreach ($this->facts as $fact) {
            if (! isset($isTop[$fact['subject']]) || ($fact['object'] !== null && ! isset($isTop[$fact['object']]))) {
                continue;
            }
            match ($fact['type']) {
                'direction_from' => $add($fact['subject'], $fact['object'], 'direction', $fact['value']),
                'adjacent_to' => $add($fact['subject'], $fact['object'], 'adjacent', $this->directionBetween($fact['subject'], $fact['object'])),
                'offshore_of' => $add($fact['subject'], $fact['object'], 'offshore', $this->directionBetween($fact['subject'], $fact['object'])),
                'connection' => $fact['value'] === 'land_bridge' ? $add($fact['subject'], $fact['object'], 'land_bridge', $this->directionBetween($fact['subject'], $fact['object'])) : null,
                default => null,
            };
        }
        // Land lying in a body of water lies where that water does: in a sea west of X, it is west of X.
        foreach ($this->factsOf('inside') as $inside) {
            if (! isset($isTop[$inside['subject']]) || ! in_array($this->places[$inside['object']]['kind'] ?? null, self::WATER, true)) {
                continue;
            }
            foreach ($this->factsOf('direction_from') as $fact) {
                if ($fact['subject'] === $inside['object'] && isset($isTop[$fact['object']]) && $fact['object'] !== $inside['subject']) {
                    $add($inside['subject'], $fact['object'], 'direction', $fact['value']);
                }
            }
        }

        return $links;
    }

    /** A direction for a link that states none: one the records give elsewhere, or a stable one from the ids. */
    private function directionBetween(int $a, int $b): string
    {
        foreach ($this->facts as $fact) {
            if ($fact['type'] === 'direction_from' && $fact['subject'] === $a && $fact['object'] === $b) {
                return $fact['value'];
            }
            if ($fact['type'] === 'direction_from' && $fact['subject'] === $b && $fact['object'] === $a) {
                return $this->opposite($fact['value']);
            }
        }
        $compass = ['north', 'northeast', 'east', 'southeast', 'south', 'southwest', 'west', 'northwest'];

        return $compass[crc32("{$a}-{$b}") % 8];
    }

    private function spotFrom(array $origin, array $link, float $rSelf, float $rOther, array $placed): array
    {
        $direction = $link['direction'] ?? 'east';
        $gap = match ($link['kind']) {
            // a bridged pair needs open water wide enough that the bridge is their only land link
            'adjacent' => 10.0, 'offshore' => 40.0, 'land_bridge' => 170.0,
            'direction' => $this->isFar($link['self'], $link['other']) ? 300.0 : ($this->isNear($link['self'], $link['other']) ? 40.0 : 110.0),
        };
        [$dx, $dy] = self::DIRECTIONS[$direction];
        $reach = $rSelf + $rOther + $gap;

        return [$origin[0] + $dx * $reach * 1.15, $origin[1] + $dy * $reach * 0.9];
    }

    private function isFar(int $a, int $b): bool
    {
        return collect($this->factsOf('distance_from'))->contains(fn (array $f): bool => $f['value'] === 'far' && in_array([$f['subject'], $f['object']], [[$a, $b], [$b, $a]], true));
    }

    private function isNear(int $a, int $b): bool
    {
        return collect($this->factsOf('distance_from'))->contains(fn (array $f): bool => $f['value'] === 'near' && in_array([$f['subject'], $f['object']], [[$a, $b], [$b, $a]], true));
    }

    /** Where a place sits when the records place it in a part of the whole world. */
    private function absoluteSpots(array $ids): array
    {
        $spots = [];
        foreach ($ids as $id) {
            $direction = $this->worldDirection($id, includePlaceQuotes: false);
            if ($direction !== null) {
                [$dx, $dy] = self::DIRECTIONS[$direction];
                $spots[$id] = [self::W / 2 + $dx * self::W * 0.34, self::H / 2 + $dy * self::H * 0.33];
            }
        }
        uksort($spots, fn (int $a, int $b): int => [$this->worldDirection($a) !== 'centre', $a] <=> [$this->worldDirection($b) !== 'centre', $b]);

        return $spots;
    }

    private function worldDirection(int $id, bool $includePlaceQuotes = true): ?string
    {
        foreach ($this->factsOf('direction_in') as $fact) {
            if ($fact['subject'] === $id
                && ($includePlaceQuotes || ! ($fact['from_place_quote'] ?? false))
                && ($fact['object'] === null || in_array($this->places[$fact['object']]['kind'] ?? null, ['world', 'plane'], true))) {
                return $fact['value'];
            }
        }

        return null;
    }

    private function coordinateWindow(float $direction): array
    {
        return match (true) {
            $direction < 0 => [0, 0.48], $direction > 0 => [0.52, 1], default => [0.25, 0.75],
        };
    }

    /** Fit an unplaced landmass near its stated bearing without moving the established layout. */
    private function openSpotInDirection(int $id, string $direction, array $placed, array $radius): ?array
    {
        [$dx, $dy] = self::DIRECTIONS[$direction];
        $target = [self::W * (0.5 + $dx * 0.34), self::H * (0.5 + $dy * 0.33)];
        [$left, $right] = $this->coordinateWindow($dx);
        [$top, $bottom] = $this->coordinateWindow($dy);
        [$xMargin, $yMargin] = [self::MARGIN + $radius[$id] * 1.15, self::MARGIN + $radius[$id] * 0.9];
        unset($placed[$id]);
        for ($step = 0; $step < 400; $step++) {
            $angle = $step * 2.399963;
            $distance = 30 * sqrt($step);
            $x = max($xMargin, min(self::W - $xMargin, $target[0] + cos($angle) * $distance * 1.15));
            $y = max($yMargin, min(self::H - $yMargin, $target[1] + sin($angle) * $distance * 0.9));
            if ($x < $left * self::W || $x > $right * self::W || $y < $top * self::H || $y > $bottom * self::H) {
                continue;
            }
            $clear = collect($placed)->every(fn (array $point, int $other): bool => hypot(($point[0] - $x) / 1.15, ($point[1] - $y) / 0.9) >= $radius[$id] + $radius[$other] + 60);
            if ($clear) {
                return [$x, $y];
            }
        }

        return null;
    }

    /** The first spot on an outward spiral from the centre that keeps clear of everything placed. */
    private function openSpot(array $placed, array $radius, float $r): array
    {
        for ($step = 0; $step < 400; $step++) {
            $angle = $step * 2.399963;
            $distance = 40 * sqrt($step);
            $x = self::W / 2 + cos($angle) * $distance * 1.5;
            $y = self::H / 2 + sin($angle) * $distance;
            $clear = collect($placed)->every(fn (array $p, int $id): bool => hypot($p[0] - $x, ($p[1] - $y) * 1.25) > $radius[$id] + $r + 80);
            if ($clear) {
                return [$x, $y];
            }
        }

        return [self::W / 2, self::H / 2];
    }

    /** Pushes overlapping landmasses apart along the line between them; places joined by land or set adjacent may touch. */
    private function separate(array $placed, array $radius, array $links, array $absolute): array
    {
        $ids = array_keys($placed);
        sort($ids);
        for ($round = 0; $round < 60; $round++) {
            $moved = false;
            foreach ($ids as $a) {
                foreach ($ids as $b) {
                    if ($a >= $b) {
                        continue;
                    }
                    $link = collect($links[$a] ?? [])->first(fn (array $l): bool => $l['other'] === $b);
                    $want = $radius[$a] + $radius[$b] + match ($link['kind'] ?? null) {
                        'adjacent' => 20, 'land_bridge' => 150, default => 60,
                    };
                    $dx = ($placed[$b][0] - $placed[$a][0]) / 1.15;
                    $dy = ($placed[$b][1] - $placed[$a][1]) / 0.9;
                    $distance = hypot($dx, $dy);
                    if ($distance >= $want) {
                        continue;
                    }
                    [$ux, $uy] = $distance > 0.01 ? [$dx / $distance, $dy / $distance] : [1.0, 0.0];
                    $push = ($want - $distance) / 2;
                    $shareA = isset($absolute[$a]) && ! isset($absolute[$b]) ? 0 : 1;
                    $shareB = isset($absolute[$b]) && ! isset($absolute[$a]) ? 0 : 1;
                    $placed[$a] = [$placed[$a][0] - $ux * $push * 1.15 * $shareA * (2 - $shareB), $placed[$a][1] - $uy * $push * 0.9 * $shareA * (2 - $shareB)];
                    $placed[$b] = [$placed[$b][0] + $ux * $push * 1.15 * $shareB * (2 - $shareA), $placed[$b][1] + $uy * $push * 0.9 * $shareB * (2 - $shareA)];
                    $moved = true;
                }
            }
            if (! $moved) {
                break;
            }
        }

        return $placed;
    }

    /** Scales and centres the layout into the map so every landmass fits. */
    private function fitToFrame(array $placed, array $radius): array
    {
        $minX = min(array_map(fn ($id) => $placed[$id][0] - $radius[$id] * 1.15, array_keys($placed)));
        $maxX = max(array_map(fn ($id) => $placed[$id][0] + $radius[$id] * 1.15, array_keys($placed)));
        $minY = min(array_map(fn ($id) => $placed[$id][1] - $radius[$id] * 0.9, array_keys($placed)));
        $maxY = max(array_map(fn ($id) => $placed[$id][1] + $radius[$id] * 0.9, array_keys($placed)));
        $scale = min(1.0, (self::W - 2 * self::MARGIN) / max(1, $maxX - $minX), (self::H - 2 * self::MARGIN) / max(1, $maxY - $minY));
        $cx = ($minX + $maxX) / 2;
        $cy = ($minY + $maxY) / 2;
        foreach ($placed as $id => [$x, $y]) {
            $placed[$id] = [self::W / 2 + ($x - $cx) * $scale, self::H / 2 + ($y - $cy) * $scale];
            $radius[$id] *= $scale;
        }

        return [$placed, $radius];
    }

    // ---------------------------------------------------------------- landmass definitions

    private function addLandmass(int $id): void
    {
        $at = $this->at[$id];
        $slug = $this->slug($id);
        $kind = $this->places[$id]['kind'];
        $realm = $this->layerOf($id);
        $label = $this->label($id, $at['x'], $at['y'] - $at['r'] * 0.6, $kind === 'island' ? 'feature' : 'continent', $kind === 'island' ? 11 : 17, $kind === 'island' ? 78 : 96);
        $def = match ($kind) {
            'continent', 'supercontinent', 'region', 'territory' => [
                'id' => $slug, 'realm' => $realm, 'role' => 'continent', 'required' => true,
                'anchor' => ['x' => $at['x'], 'y' => $at['y'], 'rx' => round($at['r'] * 1.1, 1), 'ry' => round($at['r'] * 0.85, 1), 'bounds' => $this->bounds($at)],
                'shape' => ['preset' => 'continent', 'lobeR' => [round($at['r'] * 0.35), round($at['r'] * 0.5)], 'spineR' => round($at['r'] * 0.4), 'promLen' => [round($at['r'] * 0.25), round($at['r'] * 0.5)], 'promR' => [round($at['r'] * 0.1), round($at['r'] * 0.16)], 'gulfR' => [round($at['r'] * 0.1), round($at['r'] * 0.2)], 'inland' => round($at['r'] * 0.5)],
                'core' => [['at' => [$at['x'], $at['y']], 'r' => round($at['r'] * 0.2)]],
                'climate' => ['rules' => $this->climateOf($id)],
                'labels' => [$label],
            ],
            'island' => [
                'id' => $slug, 'realm' => $realm, 'role' => 'island',
                'anchor' => ['x' => $at['x'], 'y' => $at['y'], 'r' => round(max(14, $at['r'] * 0.55), 1)],
                'climate' => $this->climateOf($id),
                'labels' => [$label],
            ],
            'archipelago' => [
                'id' => $slug, 'realm' => $realm, 'role' => 'archipelago-nation', 'behaviour' => 'fixed',
                'members' => [['archetype' => 'high', 'count' => 7, 'size' => [round(max(8, $at['r'] * 0.12)), round(max(12, $at['r'] * 0.2))], 'layout' => ['type' => 'scatter', 'at' => [$at['x'], $at['y']], 'spread' => round($at['r'] * 0.8), 'minGap' => round(max(20, $at['r'] * 0.25))]]],
                'labels' => [$label],
            ],
        };
        if ($this->landmasses === []) {
            $def['fallback'] = true;
        }
        $this->landmasses[$slug] = $def;
        $this->entity($id, $realm);
    }

    private function bounds(array $at): array
    {
        $clamp = fn (float $v, float $max): float => round(max(4, min($max - 4, $v)), 1);

        return [$clamp($at['x'] - $at['r'] * 1.45, self::W), $clamp($at['y'] - $at['r'] * 1.15, self::H), $clamp($at['x'] + $at['r'] * 1.45, self::W), $clamp($at['y'] + $at['r'] * 1.15, self::H)];
    }

    /** Stated terrain and climate become biome areas; everything unstated is the generator's ordinary mix. */
    private function climateOf(int $id): array
    {
        $terrains = collect($this->factsOf('terrain'))->where('subject', $id)->pluck('value')->unique()->values();
        $climate = $this->factValue($id, 'climate');
        $rules = [
            ['biome' => 'high peaks', 'when' => ['elev' => ['gt' => 0.66]]],
            ['biome' => 'mountains', 'when' => ['elev' => ['gt' => 0.46]]],
            ['biome' => 'beach', 'when' => ['shore' => ['lt' => 5], 'noise' => ['kind' => 'n2', 'scale' => 14, 'gt' => 0.25]]],
        ];
        foreach ($terrains as $i => $terrain) {
            $biome = $this->biomeOfTerrain($terrain);
            if ($biome !== null) {
                $rules[] = ['biome' => $biome, 'when' => ['noise' => ['scale' => 140, 'oct' => 3, 'off' => [37 * ($i + 1), 0], 'gt' => -0.15]]];
            }
        }

        return [...$rules, ...$this->climateMix($climate)];
    }

    private function climateMix(?string $climate): array
    {
        return match ($climate) {
            'arid' => [['biome' => 'dune sea', 'when' => ['noise' => ['scale' => 90, 'oct' => 2, 'gt' => 0.2]]], ['biome' => 'desert']],
            'cold' => [['biome' => 'tundra', 'when' => ['noise' => ['scale' => 110, 'oct' => 2, 'gt' => 0.1]]], ['biome' => 'taiga']],
            'polar' => [['biome' => 'tundra', 'when' => ['noise' => ['scale' => 90, 'oct' => 2, 'gt' => 0.25]]], ['biome' => 'ice']],
            'tropical' => [['biome' => 'savanna', 'when' => ['noise' => ['scale' => 120, 'oct' => 2, 'gt' => 0.2]]], ['biome' => 'jungle']],
            'wet' => [['biome' => 'marsh', 'when' => ['noise' => ['scale' => 80, 'oct' => 2, 'gt' => 0.25]]], ['biome' => 'forest']],
            'temperate', null => [['biome' => 'hills', 'when' => ['elev' => ['gt' => 0.32]]], ['biome' => 'forest', 'when' => ['noise' => ['scale' => 110, 'oct' => 3, 'gt' => 0.12]]], ['biome' => 'open plains', 'when' => ['noise' => ['scale' => 160, 'oct' => 2, 'off' => [90, 0], 'gt' => 0.05]]], ['biome' => 'grazing belt']],
        };
    }

    private function biomeOfTerrain(string $terrain): ?string
    {
        return match ($terrain) {
            'grassland' => 'grazing belt', 'forest' => 'forest', 'jungle' => 'jungle', 'desert' => 'desert', 'mountains' => 'mountains',
            'hills' => 'hills', 'tundra' => 'tundra', 'ice' => 'ice', 'swamp' => 'marsh', 'volcanic' => 'volcanic slopes', 'plateau' => 'mesa country',
            'badlands' => 'mesa country', 'farmland' => 'farmland', 'coast' => null,
        };
    }

    /** A supercontinent drawn as its parts: its name over the middle of them. */
    private function addGroups(): void
    {
        foreach (array_keys($this->places) as $id) {
            if (! $this->isGroup($id)) {
                continue;
            }
            $parts = array_values(array_filter($this->children($id), fn (int $child): bool => isset($this->at[$child])));
            if ($parts === []) {
                continue;
            }
            $x = collect($parts)->avg(fn (int $part) => $this->at[$part]['x']);
            $y = collect($parts)->min(fn (int $part) => $this->at[$part]['y'] - $this->at[$part]['r'] * 0.95);
            $this->at[$id] = ['x' => round($x, 1), 'y' => round(max(30, $y), 1), 'r' => collect($parts)->sum(fn (int $part) => $this->at[$part]['r']), 'stated' => true];
            $labelY = collect($parts)->avg(fn (int $part) => $this->at[$part]['y'])
                - collect($parts)->min(fn (int $part) => $this->at[$part]['r']) * 0.45;
            $label = $this->label($id, $x, max(40, $labelY), 'continent', 13, 99);
            $label['offsets'] = [[0, 0], [0, -18], [0, 18], [0, -36], [0, 36]];
            $this->landmasses[$this->slug($parts[0])]['labels'][] = $label;
            $this->entity($id, 'surface');
        }
    }

    /** Sky and underground places that sit over or under the surface: each is land of its own level. */
    private function addLayerLandmasses(): void
    {
        foreach (array_keys($this->places) as $id) {
            $layer = $this->layerOf($id);
            if (! in_array($layer, ['sky', 'underground'], true) || $this->placedOnOwnLevel($id) || ! $this->drawableOnLevel($id)) {
                continue;
            }
            $over = $this->overTarget($id);
            $r = $over !== null ? max(24.0, min(70.0, ($this->at[$over]['r'] ?? 80) * 0.45)) : 40.0;
            // Nothing says what it lies over: a stable open spot on its own level, marked proposed.
            $centre = $over !== null ? $this->pointOf($over) : $this->openLevelSpot($layer, $r);
            $this->at[$id] = ['x' => $centre['x'], 'y' => $centre['y'], 'r' => $r, 'stated' => $over !== null];
            $slug = $this->slug($id);
            $this->landmasses[$slug] = [
                'id' => $slug, 'realm' => $layer, 'role' => 'island',
                'anchor' => ['x' => $centre['x'], 'y' => $centre['y'], 'r' => round($r, 1)],
                'climate' => $layer === 'sky' ? [['biome' => 'fragment meadow', 'when' => ['noise' => ['scale' => 12, 'oct' => 2, 'gt' => 0.05]]], ['biome' => 'pale stone']] : [['biome' => 'crystal ridge', 'when' => ['elev' => ['gt' => 0.42]]], ['biome' => 'violet forest']],
                'labels' => $this->places[$id]['kind'] === 'settlement' ? [] : [$this->label($id, $centre['x'], $centre['y'] + $r + 14, 'feature', 11, 80)],
            ];
            if ($this->places[$id]['kind'] === 'settlement') {
                $this->addSettlement($id, $this->landmasses[$slug], $centre['x'], $centre['y']);
            }
            $this->entity($id, $layer);
            if ($over === null) {
                continue;
            }
            $this->checks[] = ['id' => 'level-'.$slug, 'type' => 'above', 'label' => $this->places[$id]['name'].' lies '.($layer === 'sky' ? 'above ' : 'beneath ').$this->places[$over]['name'], 'rule' => $this->ruleOf([$id]), 'subject' => $slug, 'landmass' => $this->landmassSlugOf($over)];
        }
    }

    private function openLevelSpot(string $layer, float $r): array
    {
        $taken = collect($this->landmasses)->filter(fn (array $def): bool => $def['realm'] === $layer && isset($def['anchor']))
            ->map(fn (array $def): array => [$def['anchor']['x'], $def['anchor']['y'], $def['anchor']['r'] ?? 60]);
        for ($step = 0; $step < 400; $step++) {
            $x = self::W / 2 + cos($step * 2.399963) * 45 * sqrt($step) * 1.5;
            $y = self::H / 2 + sin($step * 2.399963) * 45 * sqrt($step);
            if ($x > self::MARGIN && $x < self::W - self::MARGIN && $y > self::MARGIN && $y < self::H - self::MARGIN
                && $taken->every(fn (array $t): bool => hypot($t[0] - $x, $t[1] - $y) > $t[2] + $r + 40)) {
                return ['x' => round($x, 1), 'y' => round($y, 1)];
            }
        }

        return ['x' => self::W / 2, 'y' => self::H / 2];
    }

    /** A place on another level is its own land there unless it lies inside something already on that level. */
    private function placedOnOwnLevel(int $id): bool
    {
        $parent = $this->parent[$id] ?? null;

        return $parent !== null && $this->layerOf($parent) === $this->layerOf($id);
    }

    private function drawableOnLevel(int $id): bool
    {
        return in_array($this->places[$id]['kind'], [...self::LAND, ...self::AREA_KINDS, 'settlement'], true);
    }

    /** The surface place a sky or underground place lies over or under, from above/below facts or its container. */
    private function overTarget(int $id): ?int
    {
        foreach ($this->facts as $fact) {
            if (in_array($fact['type'], ['above', 'below'], true) && $fact['subject'] === $id && isset($this->places[$fact['object']]) && $this->pointOf($fact['object']) !== null) {
                return $fact['object'];
            }
        }
        $parent = $this->parent[$id] ?? null;

        return $parent !== null && $this->pointOf($parent) !== null ? $parent : null;
    }

    // ---------------------------------------------------------------- what lies inside a landmass

    /** Settlements, regions, ranges, inland water and landmarks, placed inside their container by stated direction. */
    private function addInterior(): void
    {
        $pending = array_values(array_filter(array_keys($this->places), fn (int $id): bool => ! isset($this->at[$id]) && isset($this->parent[$id])
            && $this->layerOf($id) === $this->layerOf($this->parent[$id])));
        for ($round = 0; $round < 8 && $pending !== []; $round++) {
            $left = [];
            foreach ($pending as $id) {
                $parent = $this->parent[$id];
                if (! isset($this->at[$parent])) {
                    $left[] = $id;

                    continue;
                }
                $this->placeInside($id, $parent);
            }
            $pending = $left;
        }
    }

    private function placeInside(int $id, int $parent): void
    {
        $kind = $this->places[$id]['kind'];
        $host = $this->hostLandmass($parent);
        if ($host === null || $kind === 'river' || $this->layerOf($id) === 'other_plane') {
            return;
        }
        [$x, $y, $stated] = $this->interiorPoint($id, $parent);
        $r = max(10.0, $this->at[$parent]['r'] * 0.3);
        $this->at[$id] = ['x' => $x, 'y' => $y, 'r' => $r, 'stated' => $stated];
        $slug = $this->slug($id);
        $hostDef = &$this->landmasses[$host];
        match (true) {
            $kind === 'settlement' => $this->addSettlement($id, $hostDef, $x, $y),
            $kind === 'landmark' && $this->places[$parent]['kind'] === 'settlement' => $this->addLandmarkOf($id, $parent, $hostDef),
            in_array($kind, ['lake', 'sea'], true) && $hostDef['role'] === 'continent' => $hostDef['inlandSeas'][] = ['id' => $slug, 'at' => [$x, $y], 'rx' => round($r * 1.1, 1), 'ry' => round($r * 0.9, 1), 'enclosed' => true],
            default => null,
        };
        if (in_array($kind, ['lake', 'sea'], true) && $hostDef['role'] === 'continent') {
            $this->checks[] = ['id' => 'inland-'.$slug, 'type' => 'inlandSea', 'label' => $this->places[$id]['name'].' lies inside '.$this->places[$parent]['name'], 'rule' => $this->ruleOf([$id]), 'landmass' => $host, 'index' => count($hostDef['inlandSeas']) - 1];
        }
        if (in_array($kind, self::AREA_KINDS, true) && isset($hostDef['climate'])) {
            $this->addArea($id, $hostDef, $x, $y, $r);
        }
        if ($kind !== 'settlement' && ! ($kind === 'landmark' && $this->places[$parent]['kind'] === 'settlement')) {
            $hostDef['labels'][] = $this->label($id, $x, $y, in_array($kind, self::WATER, true) ? 'region sea' : ($kind === 'landmark' ? 'feature' : 'region'), $kind === 'landmark' ? 10 : 11, $kind === 'landmark' ? 58 : 66);
        }
        unset($hostDef);
        $this->entity($id, $this->landmasses[$host]['realm']);
    }

    /** The drawn landmass a place lies on: its container, or the nearest container above it that is drawn as land. */
    private function hostLandmass(int $id): ?string
    {
        for ($node = $id, $guard = 0; $node !== null && $guard < 20; $node = $this->parent[$node] ?? null, $guard++) {
            $slug = $this->slug($node);
            if (isset($this->landmasses[$slug])) {
                return $slug;
            }
        }

        return null;
    }

    /** Inside its container: the stated part of it, else near a stated neighbour, else a stable spot from its id (proposed). */
    private function interiorPoint(int $id, int $parent): array
    {
        $box = $this->at[$parent];
        $spread = $this->isLandmass($parent) ? 0.55 : 0.6;
        $coastal = $this->isCoastal($id);
        foreach ($this->factsOf('direction_in') as $fact) {
            if ($fact['subject'] === $id && $fact['object'] === $parent) {
                [$dx, $dy] = self::DIRECTIONS[$fact['value']];
                $reach = $coastal ? 0.95 : $spread;

                return [round($box['x'] + $dx * $box['r'] * 1.1 * $reach, 1), round($box['y'] + $dy * $box['r'] * 0.85 * $reach, 1), true];
            }
        }
        foreach ($this->factsOf('direction_from') as $fact) {
            if ($fact['subject'] === $id && isset($this->at[$fact['object']]) && ($this->parent[$fact['object']] ?? null) === $parent) {
                [$dx, $dy] = self::DIRECTIONS[$fact['value']];
                $other = $this->at[$fact['object']];

                return [round($other['x'] + $dx * $box['r'] * 0.35, 1), round($other['y'] + $dy * $box['r'] * 0.3, 1), true];
            }
        }
        $angle = (crc32('atlas-'.$id) % 3600) / 3600 * 2 * M_PI;
        $reach = $coastal ? 0.95 : 0.2 + (crc32('reach-'.$id) % 100) / 100 * 0.35;

        return [round($box['x'] + cos($angle) * $box['r'] * 1.1 * $reach, 1), round($box['y'] + sin($angle) * $box['r'] * 0.85 * $reach, 1), false];
    }

    private function addSettlement(int $id, array &$hostDef, float $x, float $y): void
    {
        $kind = match ($this->places[$id]['settlement']) {
            'capital' => 'capital', 'city' => 'city', 'port' => 'port', 'fortress' => 'fortress',
            'town', 'village', 'outpost', null => 'town',
        };
        $kind = match ($this->layerOf($id)) {
            'sky' => 'sky-city', 'underground' => 'underground-city', default => $kind,
        };
        $settlement = ['id' => $this->slug($id), 'kind' => $kind];
        $settlement += match ($hostDef['role']) {
            'archipelago-nation' => ['at' => ['group' => $hostDef['id'], 'index' => crc32('isle-'.$id) % 5]],
            default => ['at' => [$x, $y], 'snap' => $this->isCoastal($id) || $kind === 'port' ? 'coast' : 'land'],
        };
        $hostDef['settlements'][] = $settlement;
    }

    private function addLandmarkOf(int $id, int $settlement, array &$hostDef): void
    {
        foreach ($hostDef['settlements'] ?? [] as $i => $spec) {
            if ($spec['id'] === $this->slug($settlement)) {
                $hostDef['settlements'][$i]['landmarks'][] = $this->slug($id);
            }
        }
    }

    /** A region's stated terrain, or the terrain its kind names, as a biome area over it. */
    private function addArea(int $id, array &$hostDef, float $x, float $y, float $r): void
    {
        $terrain = $this->factValue($id, 'terrain');
        $biome = ($terrain !== null ? $this->biomeOfTerrain($terrain) : null) ?? match ($this->places[$id]['kind']) {
            'mountain_range' => 'mountains', 'hills' => 'hills', 'forest' => 'forest', 'desert' => 'desert', 'plain' => 'open plains',
            'wetland' => 'marsh', 'ice_field' => 'ice', 'volcano' => 'volcanic slopes', default => null,
        };
        if ($this->places[$id]['kind'] === 'mountain_range' && isset($hostDef['anchor']['rx'])) {
            $hostDef['relief']['ridges'][] = ['path' => [[round($x - $r * 0.2, 1), round($y - $r * 0.6, 1)], [$x, $y], [round($x + $r * 0.2, 1), round($y + $r * 0.6, 1)]], 'width' => round(max(18, $r * 0.35)), 'height' => 0.85, 'scale' => 80];
        }
        if ($biome === null) {
            return;
        }
        $rules = &$hostDef['climate'];
        $list = isset($rules['rules']) ? $rules['rules'] : $rules;
        // after the peaks, mountains and beach, before the general mix
        array_splice($list, 3, 0, [['biome' => $biome, 'when' => ['area' => ['at' => [$x, $y], 'rx' => round($r, 1), 'ry' => round($r * 0.8, 1)]]]]);
        isset($rules['rules']) ? $rules['rules'] = $list : $rules = $list;
        unset($rules);
        $this->checks[] = ['id' => 'terrain-'.$this->slug($id), 'type' => 'hasBiomes', 'label' => $this->places[$id]['name'].' is '.$biome.' on '.$this->places[$this->parent[$id]]['name'], 'rule' => $this->ruleOf([$id]), 'landmass' => $hostDef['id'], 'groups' => [['biomes' => [$biome], 'minShare' => 0.002, 'label' => $biome]]];
    }

    private function addSettlementChecks(): void
    {
        foreach ($this->landmasses as $slug => $def) {
            $ids = collect($def['settlements'] ?? [])->filter(fn (array $s): bool => is_array($s['at']) && array_is_list($s['at']))->pluck('id')->all();
            if ($ids !== [] && in_array($def['role'], ['continent', 'island'], true)) {
                $this->checks[] = ['id' => 'settlements-'.$slug, 'type' => 'settlementOn', 'label' => 'Settlements of '.$this->landmassName($slug).' stand on it', 'rule' => 'Containment stated in the records', 'landmass' => $slug, 'settlements' => $ids];
            }
        }
        $settled = collect($this->landmasses)->flatMap(fn (array $def) => collect($def['settlements'] ?? [])->filter(fn (array $s): bool => array_is_list($s['at']))->pluck('id'))->flip();
        foreach ($this->factsOf('direction_from') as $fact) {
            $a = $this->slug($fact['subject']);
            $b = isset($this->places[$fact['object']]) ? $this->slug($fact['object']) : null;
            if ($b !== null && isset($settled[$a], $settled[$b])) {
                foreach ($this->cardinals($fact['value']) as $direction) {
                    $this->checks[] = ['id' => "rel-{$a}-{$b}-{$direction}", 'type' => 'settlementRelative', 'label' => $this->places[$fact['subject']]['name'].' lies '.$direction.' of '.$this->places[$fact['object']]['name'], 'rule' => $this->ruleOf([$fact['subject']]), 'subject' => $a, 'of' => $b, 'direction' => $direction, 'margin' => 0];
                }
            }
        }
    }

    // ---------------------------------------------------------------- open water

    /** Oceans and seas outside any landmass: a label in the water where the records place it. */
    private function addOpenWater(): void
    {
        foreach (array_keys($this->places) as $id) {
            if (! in_array($this->places[$id]['kind'], self::WATER, true) || isset($this->at[$id]) || $this->layerOf($id) !== 'surface') {
                continue;
            }
            $affiliation = collect($this->factsOf('coastal_water'))->first(fn (array $fact): bool => $fact['subject'] === $id && isset($this->landmasses[$this->slug($fact['object'])])
            );
            $coast = $affiliation['object'] ?? null;
            $direction = $this->worldDirection($id) ?? ($coast !== null ? $this->worldDirection($coast) : null);
            [$x, $y, $stated] = $this->waterPoint($id, $coast);
            [$dx, $dy] = self::DIRECTIONS[$direction ?? 'centre'];
            $this->at[$id] = ['x' => $x, 'y' => $y, 'r' => 0, 'stated' => $stated];
            $host = $this->nearestLandmass($x, $y);
            $label = $this->label($id, $x, $y, 'region sea', 13, 70);
            $label['at'] = [
                ...$label['at'], 'type' => 'open-water',
                'longitude' => $dx === 0 ? [0, 1] : $this->coordinateWindow($dx),
                'latitude' => $dy === 0 ? [0, 1] : $this->coordinateWindow($dy),
                'near' => $coast === null ? null : $this->slug($coast),
            ];
            $this->landmasses[$host]['labels'][] = $label;
            $this->entity($id, 'surface');
            if ($direction !== null || $coast !== null) {
                $name = $this->places[$id]['name'];
                $this->checks[] = [
                    'id' => 'water-'.$this->slug($id), 'type' => 'waterLabel',
                    'label' => $coast !== null ? $name.' is off '.$this->nameOf($coast) : $name.' lies in the '.$direction.' of the world',
                    'rule' => $this->ruleOf([$id]), 'labelId' => $label['id'], 'landmass' => $host,
                ];
            }
        }
    }

    private function waterPoint(int $id, ?int $coast): array
    {
        foreach ($this->facts as $fact) {
            if ($fact['subject'] !== $id) {
                continue;
            }
            $other = $fact['object'] !== null ? ($this->at[$fact['object']] ?? null) : null;
            if ($fact['type'] === 'direction_from' && $other) {
                [$dx, $dy] = self::DIRECTIONS[$fact['value']];

                return $this->inFrame($other['x'] + $dx * ($other['r'] * 1.15 + 90), $other['y'] + $dy * ($other['r'] * 0.9 + 70), true);
            }
            if ($fact['type'] === 'between' && $other && isset($this->at[$fact['second_object']])) {
                $second = $this->at[$fact['second_object']];
                // halfway across the water between the two facing coasts, not between their centres
                $distance = max(1, hypot($second['x'] - $other['x'], $second['y'] - $other['y']));
                [$ux, $uy] = [($second['x'] - $other['x']) / $distance, ($second['y'] - $other['y']) / $distance];
                $near = [$other['x'] + $ux * $other['r'] * 1.1, $other['y'] + $uy * $other['r'] * 0.85];
                $far = [$second['x'] - $ux * $second['r'] * 1.1, $second['y'] - $uy * $second['r'] * 0.85];

                // to one side of the line between them, whichever side has more open water
                $mid = [($near[0] + $far[0]) / 2, ($near[1] + $far[1]) / 2];
                $sides = collect([[-$uy, $ux], [$uy, -$ux]])->map(fn (array $n): array => [$mid[0] + $n[0] * 110, $mid[1] + $n[1] * 110]);
                $spot = $sides->sortByDesc(fn (array $p): float => collect($this->at)->filter(fn (array $a): bool => $a['r'] > 0)->min(fn (array $a): float => hypot($a['x'] - $p[0], $a['y'] - $p[1]) - $a['r']))->first();

                return $this->inFrame($spot[0], $spot[1], true);
            }
        }
        $direction = $this->worldDirection($id);
        if ($coast !== null) {
            $nearby = $this->at[$coast];
            $away = $direction ?? $this->worldDirection($coast) ?? 'east';
            [$dx, $dy] = self::DIRECTIONS[$away];

            return $this->inFrame($nearby['x'] + $dx * ($nearby['r'] * 1.25 + 65), $nearby['y'] + $dy * ($nearby['r'] * 1.0 + 65), true);
        }
        if ($direction !== null) {
            [$dx, $dy] = self::DIRECTIONS[$direction];

            return $this->inFrame(self::W / 2 + $dx * self::W * 0.42, self::H / 2 + $dy * self::H * 0.42, true);
        }
        $angle = (crc32('water-'.$id) % 3600) / 3600 * 2 * M_PI;

        return $this->inFrame(self::W / 2 + cos($angle) * self::W * 0.44, self::H / 2 + sin($angle) * self::H * 0.42, false);
    }

    private function inFrame(float $x, float $y, bool $stated): array
    {
        return [round(max(60, min(self::W - 60, $x)), 1), round(max(40, min(self::H - 40, $y)), 1), $stated];
    }

    private function nearestLandmass(float $x, float $y): string
    {
        return collect($this->landmasses)->filter(fn (array $def): bool => $def['realm'] === 'surface' && isset($def['anchor']))
            ->sortBy(fn (array $def): float => hypot($def['anchor']['x'] - $x, $def['anchor']['y'] - $y))->keys()->first() ?? array_key_first($this->landmasses);
    }

    // ---------------------------------------------------------------- canon checks from the stated facts

    private function addTopLevelChecks(array $tops): void
    {
        $isTop = array_flip($tops);
        $this->checks[] = ['id' => 'present', 'type' => 'present', 'label' => 'Every continent and island the records name is drawn', 'rule' => 'Place entries', 'summary' => collect($tops)->map(fn ($id) => $this->places[$id]['name'])->implode(', ')];
        foreach ($this->factsOf('direction_from') as $fact) {
            if (isset($isTop[$fact['subject']], $isTop[$fact['object']])) {
                foreach ($this->cardinals($fact['value']) as $direction) {
                    $this->checks[] = ['id' => 'rel-'.$this->slug($fact['subject']).'-'.$this->slug($fact['object']).'-'.$direction, 'type' => 'relative', 'label' => $this->places[$fact['subject']]['name'].' lies '.$direction.' of '.$this->places[$fact['object']]['name'], 'rule' => $this->ruleOf([$fact['subject']]), 'subject' => $this->slug($fact['subject']), 'of' => $this->slug($fact['object']), 'direction' => $direction, 'margin' => 0.01];
                }
            }
        }
        foreach ($tops as $id) {
            $direction = $this->worldDirection($id);
            if ($direction !== null) {
                [$dx, $dy] = self::DIRECTIONS[$direction];
                $fromPlaceQuote = $this->worldDirection($id, includePlaceQuotes: false) === null;
                $this->checks[] = [
                    'id' => 'located-'.$this->slug($id), 'type' => 'located',
                    'label' => $this->places[$id]['name'].' lies in the '.$direction.' of the world', 'rule' => $this->ruleOf([$id]),
                    'subject' => $this->slug($id),
                    'x' => $fromPlaceQuote && $dx === 0 ? [0, 1] : $this->coordinateWindow($dx),
                    'y' => $fromPlaceQuote && $dy === 0 ? [0, 1] : $this->coordinateWindow($dy),
                ];
            }
        }
        foreach ($this->factsOf('larger_than') as $fact) {
            if (isset($isTop[$fact['subject']], $isTop[$fact['object']]) && $this->places[$fact['subject']]['kind'] !== 'archipelago' && $this->places[$fact['object']]['kind'] !== 'archipelago') {
                $this->checks[] = ['id' => 'larger-'.$this->slug($fact['subject']).'-'.$this->slug($fact['object']), 'type' => 'larger', 'label' => $this->places[$fact['subject']]['name'].' is larger than '.$this->places[$fact['object']]['name'], 'rule' => $this->ruleOf([$fact['subject']]), 'subject' => $this->slug($fact['subject']), 'than' => [$this->slug($fact['object'])], 'factor' => 1.05];
            }
        }
        foreach ($this->bridges as $bridge) {
            [$a, $b] = [$bridge['self'], $bridge['other']];
            if ($a < $b) {
                $this->addBridge($a, $b);
            }
        }
    }

    /** A stated land bridge: a narrow neck of land from one coast toward the other, and a check that they meet by land once. */
    private function addBridge(int $a, int $b): void
    {
        $sa = $this->slug($a);
        $sb = $this->slug($b);
        if (($this->landmasses[$sa]['role'] ?? null) !== 'continent' || ! isset($this->landmasses[$sb])) {
            return;
        }
        $pa = $this->at[$a];
        $pb = $this->at[$b];
        $distance = max(1, hypot($pb['x'] - $pa['x'], $pb['y'] - $pa['y']));
        [$ux, $uy] = [($pb['x'] - $pa['x']) / $distance, ($pb['y'] - $pa['y']) / $distance];
        $this->landmasses[$sa]['bridges'][] = [
            // The facing shores can recede when rerolled. End each side in the landmass's core.
            'from' => [round($pa['x'] + $ux * $pa['r'] * 0.35, 1), round($pa['y'] + $uy * $pa['r'] * 0.3, 1)],
            'to' => [round($pb['x'] - $ux * $pb['r'] * 0.4, 1), round($pb['y'] - $uy * $pb['r'] * 0.35, 1)],
            'width' => 34,
        ];
        $this->checks[] = ['id' => "joined-{$sa}-{$sb}", 'type' => 'joined', 'label' => $this->places[$a]['name'].' and '.$this->places[$b]['name'].' are joined by a land bridge', 'rule' => $this->ruleOf([$a, $b]), 'a' => $sa, 'b' => $sb, 'maxWidth' => 90];
    }

    private function cardinals(string $direction): array
    {
        return match ($direction) {
            'north', 'south', 'east', 'west' => [$direction],
            'northeast' => ['north', 'east'], 'northwest' => ['north', 'west'], 'southeast' => ['south', 'east'], 'southwest' => ['south', 'west'],
            'centre' => [],
        };
    }

    // ---------------------------------------------------------------- the definition

    private function definition(World $world, string $seed): array
    {
        $realms = collect($this->landmasses)->pluck('realm')->unique();
        $realmList = collect(self::REALMS)->filter(fn ($realm, $id) => $realms->contains($id))->map(fn (array $realm, string $id): array => [
            'id' => $id, 'label' => $realm['label'], 'name' => $realm['label'], 'tone' => $realm['tone'], 'editable' => true,
            'title' => Str::upper($world->name).' · '.Str::upper($realm['label']), 'subtitle' => '', 'terrainPalette' => $realm['palette'], 'riverThreshold' => 150,
        ])->values()->all();
        $definition = [
            'format' => 3, 'id' => Str::slug($world->name) ?: 'world', 'name' => $world->name, 'kind' => 'multi-realm', 'seed' => $seed,
            'realms' => $realmList,
            'features' => ['canonChecks' => true],
            'layerGroups' => [['label' => 'Map', 'layers' => [['labels', 'Labels'], ['grid', 'Grid'], ['rivers', 'Rivers & lakes']]]],
            'seedWords' => ['coast', 'ridge', 'reach', 'vale', 'shoal', 'moor', 'fell', 'strand'],
            'layersOff' => [],
            'rules' => [
                'SOURCE' => 'Compiled from the world\'s records. Positions without a stated direction are proposed.',
                'CANONICAL_SEED' => $seed,
                'realms' => collect($realmList)->mapWithKeys(fn (array $realm): array => [$realm['id'] => ['name' => $realm['name'], 'rules' => []]])->all(),
                'entities' => $this->entities,
                // the same fact read from two records gives one check
                'canonChecks' => array_values(collect($this->checks)->keyBy('id')->all()),
            ],
            'anchors' => ['format' => 3, 'landmasses' => array_values($this->landmasses), 'entrances' => $this->entrances(), 'routes' => []],
        ];
        if (count($realmList) > 1) {
            $definition['overlap'] = ['label' => 'Overlap', 'title' => Str::upper($world->name).' · ALL LEVELS', 'subtitle' => ''];
        }
        $sky = $this->sky($world);
        if ($sky !== null) {
            $definition['sky'] = $sky;
        }
        $this->report['checks'] = count($definition['rules']['canonChecks']);

        return $definition;
    }

    /** Stated entrances and passages between a surface place and a place on another level. */
    private function entrances(): array
    {
        $entrances = [];
        foreach ($this->factsOf('connection') as $fact) {
            if (! in_array($fact['value'], ['entrance', 'underground_passage', 'realm_crossing'], true) || ! isset($this->at[$fact['subject']], $this->at[$fact['object']])) {
                continue;
            }
            $ends = collect([$fact['subject'], $fact['object']])->map(fn (int $id): ?array => $this->endOf($id))->filter()->values();
            if ($ends->count() === 2 && $ends[0]['realm'] !== $ends[1]['realm']) {
                $entrances[] = ['id' => 'way-'.$this->slug($fact['subject']).'-'.$this->slug($fact['object']), 'entity' => $this->slug($fact['subject']), 'ends' => $ends->map(fn (array $end): array => array_diff_key($end, ['realm' => 1]))->all()];
            }
        }

        return $entrances;
    }

    private function endOf(int $id): ?array
    {
        $slug = $this->slug($id);
        foreach ($this->landmasses as $def) {
            if (collect($def['settlements'] ?? [])->contains('id', $slug)) {
                return ['settlement' => $slug, 'realm' => $def['realm']];
            }
        }
        $host = $this->hostLandmass($id);

        return $host === null ? null : ['landmass' => $host, 'at' => [$this->at[$id]['x'], $this->at[$id]['y']], 'site' => $host, 'realm' => $this->landmasses[$host]['realm']];
    }

    /** The calendar's months with the moons whose periods the records state; without both there is no sky panel. */
    private function sky(World $world): ?array
    {
        /** @var WorldCalendar|null $calendar */
        $calendar = $world->calendars()->first();
        $moons = collect($this->places)->where('kind', 'moon')->map(function (array $moon, int $id): ?array {
            $period = collect($this->factsOf('orbital_period_days'))->firstWhere('subject', $id)['number'] ?? null;

            return $period > 0 ? ['id' => $this->slug($id), 'label' => $moon['name'], 'entryId' => $id, 'periodDays' => $period] : null;
        })->filter()->values();
        if (! $calendar || $moons->isEmpty() || empty($calendar->months)) {
            return null;
        }

        return [
            'months' => collect($calendar->months)->map(fn (array $month): array => ['name' => $month['name'], 'days' => (int) $month['days']])->all(),
            'weekdays' => array_values($calendar->weekdays ?? []),
            'suns' => collect($this->places)->where('kind', 'star')->map(fn (array $star, int $id): array => ['id' => $this->slug($id), 'label' => $star['name'], 'entryId' => $id])->values()->all(),
            'moons' => $moons->all(),
        ];
    }

    // ---------------------------------------------------------------- entities, labels and the report

    private function entity(int $id, string $realm): void
    {
        $place = $this->places[$id];
        $stated = $this->at[$id]['stated'] ?? false;
        $quotes = collect($this->facts)->filter(fn (array $f): bool => $f['subject'] === $id)->pluck('quote')->prepend($place['quote'])->unique()->values()->all();
        $this->entities[$this->slug($id)] = [
            'name' => $place['name'], 'type' => Str::of($place['settlement'] ?? $place['kind'])->replace('_', ' ')->ucfirst()->toString(),
            'status' => $stated ? 'canon' : 'proposed', 'entryId' => $id, 'rules' => [$this->ruleOf([$id])], 'facts' => $quotes, 'realm' => $realm,
            'proposedNote' => $stated ? 'Its records state where it lies; its shape and exact position are generated.' : 'Its records do not say where it lies; this position is proposed.',
        ];
        $this->report['drawn'][] = $id;
        if (! $stated) {
            $this->report['proposed'][] = ['entry' => $id, 'name' => $place['name']];
        }
    }

    private function label(int $id, float $x, float $y, string $class, float $size, int $priority): array
    {
        $text = in_array($class, ['continent'], true) ? Str::upper($this->places[$id]['name']) : $this->places[$id]['name'];

        return ['id' => 'l-'.$this->slug($id), 'text' => $text, 'at' => ['type' => 'point', 'x' => round($x, 1), 'y' => round($y, 1)], 'class' => $class, 'size' => $size, 'pri' => $priority, 'entity' => $this->slug($id)];
    }

    private function reportUndrawn(): void
    {
        foreach ($this->places as $id => $place) {
            if (isset($this->at[$id]) || in_array($place['kind'], ['world', 'star', 'planet', 'moon'], true) || $this->isGroup($id)) {
                continue;
            }
            $reason = match (true) {
                $this->isContradicted($id) => 'Its records disagree about where it lies (see the issues).',
                $place['kind'] === 'river' => 'Rivers are generated by the terrain; a named river is not drawn yet.',
                $place['kind'] === 'plane' || $this->layerOf($id) === 'other_plane' => 'Places on another plane are not drawn on this map.',
                ! isset($this->parent[$id]) => 'Its records do not say which landmass or water it belongs to.',
                default => 'It lies inside '.$this->nameOf($this->parent[$id]).', which is not drawn.',
            };
            $this->notDrawn($id, $reason);
        }
        // Entries the records give geography for, which no reading identified as a place.
        $unplaced = collect($this->facts)->flatMap(fn (array $f): array => [$f['subject'], $f['object'], $f['second_object']])->filter()->unique()
            ->reject(fn (int $id): bool => isset($this->places[$id]))->sort()->values();
        foreach ($unplaced as $id) {
            $this->report['not_drawn'][$id] = ['entry' => $id, 'name' => $this->entryNames[$id] ?? "entry {$id}", 'reason' => 'Its records give it geography, but the reading did not identify it as a place.'];
        }
        $routes = collect($this->factsOf('connection'))->whereIn('value', ['road', 'river', 'sea_route', 'sky_route']);
        if ($routes->isNotEmpty()) {
            $this->report['unsupported'][] = $routes->count().' stated roads, rivers and sea or sky routes are not drawn yet.';
        }
    }

    private function notDrawn(int $id, string $reason): void
    {
        $this->report['not_drawn'][$id] = ['entry' => $id, 'name' => $this->places[$id]['name'], 'reason' => $reason];
    }

    private function finishedReport(): array
    {
        return [
            'drawn' => count(array_unique($this->report['drawn'])),
            'proposed' => array_values(collect($this->report['proposed'])->unique('entry')->all()),
            'not_drawn' => array_values($this->report['not_drawn']),
            'issues' => $this->report['issues'],
            'unsupported' => $this->report['unsupported'],
            'checks' => $this->report['checks'],
            'places' => count($this->places),
        ];
    }

    // ---------------------------------------------------------------- small lookups

    private function factsOf(string $type): array
    {
        $this->byType ??= collect($this->facts)->groupBy('type')->map->values()->map->all()->all();

        return $this->byType[$type] ?? [];
    }

    private function factValue(int $id, string $type): ?string
    {
        return collect($this->factsOf($type))->firstWhere('subject', $id)['value'] ?? null;
    }

    private function isContradicted(int $id): bool
    {
        return collect($this->report['issues'])->contains(fn (array $issue): bool => $issue['type'] === 'contradiction' && in_array($id, $issue['entries'], true));
    }

    private function isCoastal(int $id): bool
    {
        return collect($this->factsOf('coastal'))->contains('subject', $id) || $this->places[$id]['settlement'] === 'port';
    }

    private function isLandmass(int $id): bool
    {
        return isset($this->landmasses[$this->slug($id)]);
    }

    private function pointOf(int $id): ?array
    {
        return $this->at[$id] ?? null;
    }

    private function landmassSlugOf(int $id): ?string
    {
        return $this->hostLandmass($id);
    }

    private function landmassName(string $slug): string
    {
        return $this->entities[$slug]['name'] ?? $slug;
    }

    private function opposite(string $direction): string
    {
        return match ($direction) {
            'north' => 'south', 'south' => 'north', 'east' => 'west', 'west' => 'east',
            'northeast' => 'southwest', 'southwest' => 'northeast', 'northwest' => 'southeast', 'southeast' => 'northwest', 'centre' => 'centre',
        };
    }

    private function ruleOf(array $ids): string
    {
        return 'Entr'.(count($ids) > 1 ? 'ies ' : 'y ').implode(', ', $ids);
    }

    private function slug(int $id): string
    {
        return 'e'.$id;
    }

    private function nameOf(int $id): string
    {
        return $this->places[$id]['name'] ?? "entry {$id}";
    }
}
