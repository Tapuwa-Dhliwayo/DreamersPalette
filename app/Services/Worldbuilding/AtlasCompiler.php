<?php

namespace App\Services\Worldbuilding;

use App\Enums\AtlasTemplate;
use App\Models\World;
use App\Models\WorldCalendar;
use App\Models\WorldGeographyRecord;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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

    private array $geography = [];

    private array $entities = [];

    private array $checks = [];

    private array $entryNames = [];

    /** facts grouped by type, built on first use */
    private ?array $byType = null;

    /** stated land bridges between top-level landmasses */
    private array $bridges = [];

    /** @var array<int, int[]> land drawn as the parts it is made of => those parts */
    private array $groupParts = [];

    /** @var array<int, int> part => the group it belongs to */
    private array $groupOf = [];

    /** @var array<int, bool> landmasses whose size the records leave open and the compiler proposed from their content */
    private array $sizeProposed = [];

    /** @var array<int, int> a place => its container on another level, which it lies over or under */
    private array $overLevel = [];

    /** @var array<int, int> a place on the sky or underground level => the place its position was set under or over */
    private array $levelOver = [];

    /** @var int[] layout units whose own declaration puts them on the equator */
    private array $equatorial = [];

    /** A group's parts reach past its nominal radius, so the layout keeps clear of this much more. */
    private const GROUP_FOOTPRINT = 1.4;

    private const SIZE_RADIUS = ['vast' => 300.0, 'large' => 220.0, 'medium' => 160.0, 'small' => 105.0, 'tiny' => 60.0];

    private const INTERIOR_ROUNDS = 8;

    private const SIZE_SHARE = ['tiny' => 0.08, 'small' => 0.14, 'medium' => 0.22, 'large' => 0.32, 'vast' => 0.42];

    private const CLIMATES = ['arid', 'cold', 'polar', 'temperate', 'tropical', 'wet'];

    public function compile(World $world, string $seed, ?Collection $readings = null, ?array $baseline = null): array
    {
        $extraction = app(GeographyExtraction::class);
        $readings ??= $extraction->currentReadings($world);
        $source = $extraction->sourceFingerprint($readings);
        $this->reset();
        $this->load($world, $readings);
        $this->removeContradictions();
        $this->adoptPlacesInsideSettlements();
        $this->findContainers();
        $this->findGroups();

        $tops = $this->topLandmasses();
        if ($tops === []) {
            return ['definition' => null, 'report' => $this->finishedReport(), 'source' => $source];
        }
        $this->layOutTopLevel($tops);
        if ($baseline !== null) {
            $this->restorePositions($tops, $baseline['land']);
        }
        foreach ($tops as $id) {
            $this->addLandmass($id);
        }
        $this->addContinentalRegions($tops, $baseline['land'] ?? []);
        $this->addGroups();
        // open water first, so what lies in it can be set by it
        $this->addOpenWater(openOnly: true, approved: $baseline['land'] ?? []);
        // surface interiors first, so a sky or underground place can sit over a region or a settlement
        $this->addInterior();
        $this->addLayerLandmasses(final: false);
        $this->addInterior();
        $this->addLayerLandmasses(final: true);
        $this->addInterior();
        $this->addOpenWater();
        $this->resolveEnvironments();
        $this->addSettlementChecks();
        $this->addLevelChecks();
        $this->addSkySpacingCheck();
        $this->addTopLevelChecks($tops);
        if ($baseline !== null) {
            $this->preserveCoasts($baseline['land']);
        }
        $this->reportUndrawn();
        $this->addUndrawnChecks();

        $definition = $this->definition($world, $seed);
        if ($baseline !== null) {
            $definition['rules']['baseline'] = ['revision' => $baseline['revision'], 'hash' => $baseline['hash']];
        }

        return ['definition' => $definition, 'report' => $this->finishedReport(), 'source' => $source];
    }

    /** Size, districts and the side facing open water for each settlement kind on a city map. */
    private const CITY_SIZES = ['capital' => [3, 10], 'city' => [2, 7], 'port' => [2, 7], 'fortress' => [1, 5], 'town' => [1, 5], 'village' => [1, 4], 'outpost' => [1, 3]];

    private const OPPOSITE = ['north' => 'south', 'northeast' => 'southwest', 'east' => 'west', 'southeast' => 'northwest', 'south' => 'north', 'southwest' => 'northeast', 'west' => 'east', 'northwest' => 'southeast'];

    /** The settlements read from the records, by entry id, for choosing one to draw as a city. */
    public function settlements(World $world, Collection $readings): array
    {
        $this->reset();
        $this->load($world, $readings);

        return collect($this->places)->where('kind', 'settlement')->map(fn (array $place): string => $place['name'])->sort()->all();
    }

    /**
     * A city map for one settlement, drawn from what the records state: its size from its kind,
     * the shore it faces from the water beside it, and the places inside it on their stated sides.
     * Null when the settlement has not been read. `notes` says what the map cannot show.
     */
    public function city(World $world, int $settlement, string $seed, ?Collection $readings = null): ?array
    {
        $extraction = app(GeographyExtraction::class);
        $readings ??= $extraction->currentReadings($world);
        $this->reset();
        $this->load($world, $readings);
        $this->removeContradictions();
        $this->adoptPlacesInsideSettlements();
        $place = $this->places[$settlement] ?? null;
        if ($place === null || $place['kind'] !== 'settlement') {
            return null;
        }
        [$size, $districts] = self::CITY_SIZES[$place['settlement'] ?? 'city'];
        $shore = $this->shoreOf($settlement);
        $notes = [];
        if ($shore === null && $this->touchesWater($settlement)) {
            $notes[] = "The records put {$place['name']} on a coast without saying which side of it the water lies, so this map has no shore.";
        }
        $coast = match ($shore) {
            null => null,
            'north', 'northeast', 'northwest' => 'north',
            'south', 'southeast', 'southwest' => 'south',
            'east', 'west' => null,
        };
        if ($shore !== null && $coast === null) {
            $notes[] = "{$place['name']}'s water lies to the {$shore}; city maps draw a shore only to the north or south, so this one has none.";
        }
        $definition = AtlasTemplate::City->definition($place['name'], $seed);
        $definition['city'] = [
            'size' => $size, 'walls' => 1, 'water' => $coast === null ? 0 : 2, 'districts' => $districts,
            'settlement' => $settlement, 'coast' => $coast, 'places' => $this->placesInside($settlement),
        ];

        return ['definition' => $definition, 'source' => $extraction->sourceFingerprint($readings), 'notes' => $notes];
    }

    /**
     * Where the water beside a settlement lies, from either side's statement, or null when none is
     * stated. `$water` limits it to one body of water.
     */
    private function shoreOf(int $settlement, ?int $water = null): ?string
    {
        $isWater = fn (?int $id): bool => $id !== null && ($water === null ? in_array($this->places[$id]['kind'] ?? null, self::WATER, true) : $id === $water);
        foreach ([...$this->factsOf('direction_in'), ...$this->factsOf('direction_from')] as $fact) {
            if ($fact['value'] === null || ! isset(self::OPPOSITE[$fact['value']])) {
                continue;
            }
            // "on the southern shore of the sea" or "south of the sea": the water is to the north
            if ($fact['subject'] === $settlement && $isWater($fact['object'])) {
                return self::OPPOSITE[$fact['value']];
            }
            // "the sea lies north of the city": the water is to the north
            if ($fact['type'] === 'direction_from' && $fact['object'] === $settlement && $isWater($fact['subject'])) {
                return $fact['value'];
            }
        }

        // the side is often only in the words: "it occupies the southern shoreline of the sea"
        foreach ($this->waterFactsOf($settlement, $water) as $fact) {
            if (($this->places[$settlement]['legacy'] ?? false) && preg_match('/\b(northeast|northwest|southeast|southwest|north|south|east|west)(?:ern)?\s+(?:shore|shoreline|coast)/i', $fact['quote'] ?? '', $match)) {
                return self::OPPOSITE[strtolower($match[1])];
            }
        }

        return null;
    }

    /** Whether the records put a settlement on a coast or beside a body of water at all. */
    private function touchesWater(int $settlement): bool
    {
        return $this->waterFactsOf($settlement) !== [];
    }

    /** Facts that put a settlement on a coast or against a body of water, whatever side they give. */
    private function waterFactsOf(int $settlement, ?int $water = null): array
    {
        $isWater = fn (?int $id): bool => $id !== null && ($water === null ? in_array($this->places[$id]['kind'] ?? null, self::WATER, true) : $id === $water);

        // a coastal fact names no water, so it speaks for a given sea only beside a fact that does
        return array_values(array_filter([...$this->factsOf('coastal'), ...$this->factsOf('adjacent_to')], fn (array $fact): bool => $fact['type'] === 'coastal'
            ? $fact['subject'] === $settlement && ($water === null || $this->touchesSea($settlement, $water))
            : ($fact['subject'] === $settlement && $isWater($fact['object'])) || ($fact['object'] === $settlement && $isWater($fact['subject']))));
    }

    /** Whether the records put a settlement against one body of water: beside it, or on one of its shores. */
    private function touchesSea(int $settlement, int $sea): bool
    {
        return collect($this->factsOf('adjacent_to'))->contains(fn (array $fact): bool => ($fact['subject'] === $settlement && $fact['object'] === $sea) || ($fact['subject'] === $sea && $fact['object'] === $settlement))
            || collect($this->factsOf('direction_in'))->contains(fn (array $fact): bool => $fact['subject'] === $settlement && $fact['object'] === $sea && $fact['value'] !== 'centre');
    }

    /**
     * A settlement the records put against an inland sea stands on its shore: on the side they state,
     * else on the side facing where it would otherwise stand. Null when it touches no inland sea here.
     */
    private function onInlandShore(int $id, string $host, array $point): ?array
    {
        foreach ($this->landmasses[$host]['inlandSeas'] ?? [] as $sea) {
            $water = (int) substr($sea['id'], 1);
            if (! $this->touchesSea($id, $water)) {
                continue;
            }
            $waterSide = $this->shoreOf($id, $water);

            return $this->shorePoint($host, $sea, $waterSide !== null ? self::DIRECTIONS[self::OPPOSITE[$waterSide]] : [$point[0] - $sea['at'][0], $point[1] - $sea['at'][1]]);
        }

        return null;
    }

    /**
     * A point just past an inland sea's edge, where its shore is drawn, in the given direction from its
     * centre. Another settlement already there moves this one along the shore, a little either way in
     * turn, so two places on one shore never stand on each other.
     */
    private function shorePoint(string $host, array $sea, array $bearing): array
    {
        $others = collect($this->landmasses[$host]['settlements'] ?? [])->filter(fn (array $settlement): bool => array_is_list($settlement['at']))->pluck('at');
        $angle = atan2($bearing[1], $bearing[0]);
        foreach ([0, 1, -1, 2, -2, 3, -3, 4, -4] as $step) {
            $turned = $angle + $step * 0.32;
            $point = [round($sea['at'][0] + cos($turned) * $sea['rx'] * 1.24, 1), round($sea['at'][1] + sin($turned) * $sea['ry'] * 1.24, 1)];
            if (! $others->contains(fn (array $at): bool => hypot($at[0] - $point[0], $at[1] - $point[1]) < 24)) {
                return $point;
            }
        }

        return $point;
    }

    /** A place the records put inside a settlement is a landmark of it, even when its own reading did not list it as a place. */
    private function adoptPlacesInsideSettlements(): void
    {
        foreach ($this->facts as $fact) {
            $inner = $fact['subject'];
            if ($this->isContainment($fact) && ($this->places[$fact['object']]['kind'] ?? null) === 'settlement' && ! isset($this->places[$inner])) {
                $this->places[$inner] = ['entry' => $inner, 'kind' => 'landmark', 'settlement' => null, 'nature' => 'physical', 'layer' => null, 'quote' => $fact['quote'], 'name' => $this->entryNames[$inner], 'record' => $fact['record']];
            }
        }
        ksort($this->places);
    }

    /** The places the records put inside a settlement, with the side each is stated to lie on. */
    private function placesInside(int $settlement): array
    {
        return collect($this->facts)
            ->filter(fn (array $fact): bool => $this->isContainment($fact) && $fact['object'] === $settlement && isset($this->places[$fact['subject']]))
            ->pluck('subject')->unique()->sort()->values()
            ->map(fn (int $id): array => ['entry' => $id, 'name' => $this->places[$id]['name'], 'side' => $this->statedSide($id, $settlement)])
            ->all();
    }

    private function reset(): void
    {
        $this->places = $this->facts = $this->parent = $this->at = $this->landmasses = $this->entities = $this->checks = $this->entryNames = [];
        $this->report = ['drawn' => [], 'proposed' => [], 'not_drawn' => [], 'issues' => [], 'unsupported' => [], 'checks' => 0];
        $this->bridges = $this->groupParts = $this->groupOf = $this->sizeProposed = $this->overLevel = $this->levelOver = $this->equatorial = [];
        $this->geography = ['version' => 1, 'territories' => [], 'networks' => [], 'features' => []];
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
                if ($place['nature'] === 'cosmological' && in_array($place['kind'], self::LAND, true)) {
                    $this->report['unsupported'][] = ($names[$place['entry']] ?? $place['entry']).' is cosmological and cannot be placed as terrestrial land.';

                    continue;
                }
                if ($names->has($place['entry'])) {
                    $this->places[$place['entry']] = [...$place, 'legacy' => $reading->contract !== 'v6', 'name' => $names[$place['entry']], 'record' => $reading->record_key];
                }
            }
            foreach ($reading->extraction['facts'] ?? [] as $fact) {
                if ($names->has($fact['subject'])
                    && ($fact['object'] === null || $names->has($fact['object']))
                    && ($fact['second_object'] === null || $names->has($fact['second_object']))) {
                    if (! $this->supportsBiomeFact($fact)) {
                        $this->report['unsupported'][] = $names[$fact['subject']].' has an unsupported '.$fact['type'].' reading: '.($fact['value'] ?? '(empty)').'.';

                        continue;
                    }
                    $this->facts[] = [...$fact, 'record' => $reading->record_key];
                }
            }
            foreach ($reading->extraction['issues'] ?? [] as $issue) {
                $this->report['issues'][] = [...$issue, 'record' => $reading->record_key, 'names' => collect($issue['entries'])->map(fn ($id) => $names[$id] ?? null)->filter()->values()->all()];
            }
        }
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
        $this->facts = collect($this->facts)->sortBy(fn (array $fact): string => implode('|', [$fact['type'], $fact['subject'], $fact['object'], $fact['second_object'], $fact['value'], $fact['number'], $fact['record']]))->values()->all();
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
        $conflicted = [...$conflicted, ...$this->removeCyclicOceanContainers($containers)];
        foreach ($containers as $subject => $parents) {
            // what is not a place is not on the map, so it cannot contradict itself there
            if (! isset($this->places[$subject])) {
                continue;
            }
            $ids = array_keys($parents);
            foreach ($ids as $a) {
                foreach ($ids as $b) {
                    // a place can lie in a region of the surface and under a continent: different levels do not compete
                    if ($this->places[$subject]['layer'] === 'undersea' && in_array($this->places[$a]['kind'] ?? null, self::WATER, true)
                        && in_array($this->places[$b]['kind'] ?? null, self::WATER, true)) {
                        continue;
                    }
                    if ($a < $b && $this->levelOfEntry($a) === $this->levelOfEntry($b)
                        && ! $this->holds($containers, $a, $b) && ! $this->holds($containers, $b, $a)) {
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
            'other_plane' => 'other_plane',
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

    // ---------------------------------------------------------------- the top level: continents and islands

    /** Land at the top of the surface: continents and islands with no drawn landmass around them. */
    private function topLandmasses(): array
    {
        return array_values(array_filter(array_keys($this->places), fn (int $id): bool => $this->layerOf($id) === 'surface' && ! $this->isGroup($id)
            && ((in_array($this->places[$id]['kind'], self::LAND, true) && $this->landAncestor($id) === null) || $this->isPortion($id) || $this->isWaterNation($id))));
    }

    /**
     * A region or territory lying in open water that holds settlements or islands is a scatter of
     * islands in that water: laid out with the land, so the layout reserves room for it.
     */
    private function isWaterNation(int $id): bool
    {
        $water = $this->parent[$id] ?? null;

        return $water !== null && in_array($this->places[$id]['kind'], ['region', 'territory'], true)
            && in_array($this->places[$water]['kind'], self::WATER, true) && ! $this->hasLandContainer($water)
            && $this->children($id, fn (int $child): bool => in_array($this->places[$child]['kind'], ['settlement', 'island'], true)) !== [];
    }

    /** A part of land drawn as its parts is one of them: its land is the group's land. */
    private function isPortion(int $id): bool
    {
        return isset($this->groupOf[$id]);
    }

    /** Land made of parts is the group they belong to, drawn as those parts. */
    private function isGroup(int $id): bool
    {
        return isset($this->groupParts[$id]);
    }

    /**
     * What a place is drawn on or in. A region the records place inside a group, but not as one of its
     * parts, lies on the part its stated side names, else on the largest part.
     */
    private function containerOf(int $id): ?int
    {
        $parent = $this->parent[$id] ?? null;

        return $parent !== null && $this->isGroup($parent) && ! $this->isPortion($id) ? $this->hostPart($id, $parent) : $parent;
    }

    private function hostPart(int $id, int $group): int
    {
        $side = collect($this->factsOf('direction_in'))->first(fn (array $fact): bool => $fact['subject'] === $id && $fact['object'] === $group)['value'] ?? null;
        $onThatSide = collect($this->groupParts[$group])->first(fn (int $part): bool => $side !== null
            && collect($this->factsOf('direction_in'))->contains(fn (array $fact): bool => $fact['subject'] === $part && $fact['object'] === $group && $fact['value'] === $side));

        return $onThatSide ?? collect($this->groupParts[$group])->sortBy(fn (int $part): array => [-($this->at[$part]['r'] ?? 0), $part])->first();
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
            'underground' => 'underground', 'undersea' => 'undersea',
            'other_plane' => 'other_plane',
        };
    }

    /**
     * Places continents and islands on the map. Land made of parts is one unit here, and its parts are
     * set inside its footprint afterwards. Stated directions between units come first; a unit linked
     * to nothing placed is set where the world's own description puts it, or else in the nearest open
     * water to the centre, which is marked as proposed.
     */
    private function layOutTopLevel(array $tops): void
    {
        $unitOf = collect($tops)->mapWithKeys(fn (int $id): array => [$id => $this->groupOf[$id] ?? $id])->all();
        $units = array_values(array_unique($unitOf));
        sort($units);
        $this->equatorial = array_values(array_filter($units, fn (int $unit): bool => collect($this->factsOf('on_equator'))->contains('subject', $unit)));
        $radius = $this->unitRadii($units, $unitOf);
        $links = $this->linksBetween($tops, $unitOf);
        $absolute = $this->absoluteSpots($units);
        [$placed, $stated] = $this->chainUnits($units, $radius, $links, $absolute);
        $placed = $this->separate($placed, $radius, $links, $absolute);
        [$placed, $radius] = $this->fitToFrame($placed, $radius);
        $placed = $this->settleOnEquator($placed, $radius, $links);
        foreach ($units as $unit) {
            $direction = $this->unitDirection($unit);
            if ($stated[$unit] || $direction === null) {
                continue;
            }
            $spot = $this->openSpotInDirection($unit, $direction, $placed, $radius);
            if ($spot !== null) {
                $placed[$unit] = $spot;
                $stated[$unit] = true;
            }
        }
        $placed = $this->varyFrontierLatitude($placed, $radius, $links);
        foreach ($units as $unit) {
            $isGroup = $this->isGroup($unit);
            $nominal = $isGroup ? $radius[$unit] / self::GROUP_FOOTPRINT : $radius[$unit];
            $this->at[$unit] = ['x' => round($placed[$unit][0], 1), 'y' => round($placed[$unit][1], 1), 'r' => round($nominal, 1), 'stated' => $stated[$unit]];
            if ($isGroup) {
                $this->placeParts($unit);
            }
        }
        // Preserve the referenced constituent when a neighbour is positioned relative to a group.
        foreach ($this->factsOf('direction_from') as $fact) {
            $subject = $fact['subject'];
            $part = $fact['object'];
            if (! isset($unitOf[$subject], $this->groupOf[$part], $this->at[$part]) || $this->isPortion($subject)) {
                continue;
            }
            [$dx, $dy] = self::DIRECTIONS[$fact['value']];
            if ($dx === 0) {
                $this->at[$subject]['x'] = $this->at[$part]['x'];
            }
            if ($dy === 0) {
                $this->at[$subject]['y'] = $this->at[$part]['y'];
            }
        }
        $this->bridges = collect($this->factsOf('connection'))->where('value', 'land_bridge')
            ->filter(fn (array $fact): bool => isset($unitOf[$fact['subject']], $unitOf[$fact['object']]))
            ->flatMap(fn (array $fact): array => [['self' => $fact['subject'], 'other' => $fact['object']], ['self' => $fact['object'], 'other' => $fact['subject']]])
            ->unique(fn (array $bridge): string => $bridge['self'].'-'.$bridge['other'])->all();
    }

    /** A western or eastern frontier can use the free latitude on its side of the map. */
    private function varyFrontierLatitude(array $placed, array $radii, array $links): array
    {
        $frontiers = array_values(array_filter(array_keys($placed), fn (int $unit): bool => in_array($this->unitDirection($unit), ['east', 'west'], true)
            && ! in_array($unit, $this->equatorial, true) && ! $this->isGroup($unit)
            && collect($links[$unit] ?? [])->every(fn (array $link): bool => $link['kind'] === 'direction' && in_array($link['direction'], ['east', 'west'], true))));
        foreach ($frontiers as $unit) {
            [$x, $y] = $placed[$unit];
            $direction = $this->unitDirection($unit);
            // Use opposite latitude belts for the two longitudes when the records leave latitude open.
            $preferred = $direction === 'west' ? self::H * 0.29 : self::H * 0.71;
            $margin = self::MARGIN + $radii[$unit];
            if ($margin >= self::H / 2) {
                continue;
            }
            $best = abs($y - $preferred);
            for ($candidate = $margin; $candidate <= self::H - $margin; $candidate += 20) {
                if (abs($candidate - $preferred) >= $best) {
                    continue;
                }
                $clear = collect($placed)->every(fn (array $point, int $other): bool => $other === $unit
                    || hypot(($point[0] - $x) / 1.15, ($point[1] - $candidate) / 0.9) >= $radii[$other] + $radii[$unit] + 75);
                if ($clear) {
                    $best = abs($candidate - $preferred);
                    $placed[$unit][1] = $candidate;
                }
            }
        }

        return $placed;
    }

    /** Spots for every unit: the stated ones first, then each from what it is linked to, else the first open spot. */
    private function chainUnits(array $units, array $radius, array $links, array $absolute): array
    {
        $placed = [];
        $stated = [];
        $order = $absolute !== [] ? array_keys($absolute) : [collect($units)->sortBy(fn (int $id): array => [-count($links[$id] ?? []), -$radius[$id], $id])->first()];
        foreach ($order as $id) {
            $placed[$id] = $absolute[$id] ?? [self::W / 2, self::H / 2];
            $stated[$id] = isset($absolute[$id]);
        }
        while (count($placed) < count($units)) {
            $next = collect($units)->reject(fn (int $id): bool => isset($placed[$id]))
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

        return [$placed, $stated];
    }

    /** Land declared to lie on the equator sits on the map's middle line; whatever it crowds gives way. */
    private function settleOnEquator(array $placed, array $radius, array $links): array
    {
        if ($this->equatorial === []) {
            return $placed;
        }
        foreach ($this->equatorial as $unit) {
            $placed[$unit][1] = self::H / 2;
        }

        return $this->separate($placed, $radius, $links, array_fill_keys($this->equatorial, true));
    }

    /**
     * The radius of each unit. A stated size always wins; continent-like land the records give no
     * size gets one in proportion to how much the records place on it, so the biggest places read as
     * the biggest land.
     */
    private function unitRadii(array $units, array $unitOf): array
    {
        $contentOf = collect($units)->filter(fn (int $unit): bool => $this->isContinentLike($unit) && $this->factValue($unit, 'size') === null && ! $this->isGroup($unit) && $this->places[$unit]['kind'] !== 'supercontinent' && ! collect($this->factsOf('larger_than'))->contains(fn ($f) => in_array($unit, [$f['subject'], $f['object']], true)))
            ->mapWithKeys(fn (int $unit): array => [$unit => $this->placesOn($unit)])->all();
        $mean = $contentOf === [] ? 1 : max(1, array_sum($contentOf) / count($contentOf));
        $radius = [];
        foreach ($units as $unit) {
            $radius[$unit] = isset($contentOf[$unit]) ? max(150.0, min(360.0, 225 * pow(max(1, $contentOf[$unit]) / $mean, 0.25))) : $this->radiusOf($unit);
            if (isset($contentOf[$unit]) && $this->isGroup($unit)) {
                $radius[$unit] = max(310.0, $radius[$unit]);
            }
            $this->sizeProposed[$unit] = isset($contentOf[$unit]);
        }
        $radius = $this->applyLargerThan($radius, $unitOf);

        return collect($radius)->map(fn (float $r, int $unit): float => $this->isGroup($unit) ? $r * self::GROUP_FOOTPRINT : $r)->all();
    }

    private function isContinentLike(int $id): bool
    {
        return in_array($this->places[$id]['kind'], ['continent', 'supercontinent'], true);
    }

    /** How many places the records put on a landmass: everything whose containment leads up to it. */
    private function placesOn(int $unit): int
    {
        return collect(array_keys($this->parent))->filter(fn (int $id): bool => $id !== $unit && $this->layerOf($id) === 'surface' && $this->lies($id, $unit))->count();
    }

    /** Whether $outer is above $id in its chain of stated containers. */
    private function lies(int $id, int $outer): bool
    {
        for ($node = $this->parent[$id] ?? null, $guard = 0; $node !== null && $guard < 20; $node = $this->parent[$node] ?? null, $guard++) {
            if ($node === $outer) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sets a group's parts inside its footprint. They share the group's area (the larger of two
     * compared parts takes the bigger share), lie on their stated sides, and are kept a narrow strait
     * apart so a bridge can cross.
     */
    private function placeParts(int $group): void
    {
        $parts = $this->groupParts[$group];
        $centre = $this->at[$group];
        $radii = $this->partRadii($group, $centre['r']);
        $placed = [];
        $stated = [];
        foreach ($parts as $part) {
            [$direction, $stated[$part]] = $this->partSide($part, $group);
            [$dx, $dy] = self::DIRECTIONS[$direction];
            $placed[$part] = [$centre['x'] + $dx * $radii[$part] * 1.03, $centre['y'] + $dy * $radii[$part] * 0.81];
        }
        $placed = $this->separate($placed, $radii, [], [], 0.12 * $centre['r']);
        // the parts together are centred on the group, the bigger part counting for more
        $shift = [0.0, 0.0];
        foreach ($placed as $part => $spot) {
            $shift[0] += ($centre['x'] - $spot[0]) * $radii[$part] / array_sum($radii);
            $shift[1] += ($centre['y'] - $spot[1]) * $radii[$part] / array_sum($radii);
        }
        foreach ($parts as $part) {
            $this->at[$part] = ['x' => round($placed[$part][0] + $shift[0], 1), 'y' => round($placed[$part][1] + $shift[1], 1), 'r' => round($radii[$part], 1), 'stated' => $stated[$part]];
        }
    }

    private function partRadii(int $group, float $groupRadius): array
    {
        $parts = $this->groupParts[$group];
        $larger = collect($this->factsOf('larger_than'))->filter(fn (array $fact): bool => in_array($fact['subject'], $parts, true) && in_array($fact['object'], $parts, true))->pluck('subject');
        $weights = collect($parts)->mapWithKeys(fn (int $part): array => [$part => $larger->contains($part) ? 1.63 : 1.0]);
        $total = $weights->sum();

        return $weights->map(function (float $weight, int $part) use ($groupRadius, $total): float {
            $size = $this->factValue($part, 'size');
            // a part's own stated size replaces its share, but never outgrows the group
            $own = $size !== null ? min($groupRadius * 0.95, self::SIZE_RADIUS[$size]) : null;

            return $own ?? $groupRadius * sqrt($weight / $total) * 0.92;
        })->all();
    }

    /** The side of its group a part lies on, and whether the records state it. */
    private function partSide(int $part, int $group): array
    {
        $siblings = $this->groupParts[$group];
        $own = collect($this->factsOf('direction_in'))->first(fn (array $fact): bool => $fact['subject'] === $part && $fact['object'] === $group && $fact['value'] !== 'centre');
        $towardSibling = collect($this->factsOf('direction_from'))->first(fn (array $fact): bool => $fact['subject'] === $part && in_array($fact['object'], $siblings, true) && $fact['object'] !== $part);
        $fromSibling = collect($this->factsOf('direction_from'))->first(fn (array $fact): bool => $fact['object'] === $part && in_array($fact['subject'], $siblings, true) && $fact['subject'] !== $part);

        return match (true) {
            $own !== null => [$own['value'], true],
            $towardSibling !== null => [$towardSibling['value'], true],
            $fromSibling !== null => [$this->opposite($fromSibling['value']), true],
            default => [['north', 'northeast', 'east', 'southeast', 'south', 'southwest', 'west', 'northwest'][crc32("part-{$part}") % 8], false],
        };
    }

    private function radiusOf(int $id): float
    {
        $size = $this->factValue($id, 'size');

        return $size !== null ? self::SIZE_RADIUS[$size] : match (true) {
            $this->isWaterNation($id) => 120.0,
            default => match ($this->places[$id]['kind']) {
                'supercontinent' => 300.0, 'continent', 'region', 'territory' => 200.0, 'archipelago' => 120.0, 'island' => 70.0,
            },
        };
    }

    /** A stated "larger than" wins over a default size: the smaller place shrinks until it holds. */
    private function applyLargerThan(array $radius, array $unitOf): array
    {
        for ($round = 0; $round < 4; $round++) {
            foreach ($this->factsOf('larger_than') as $fact) {
                [$larger, $smaller] = [$unitOf[$fact['subject']] ?? null, $unitOf[$fact['object']] ?? null];
                // two parts of one land are compared inside it, not here
                if ($larger !== null && $smaller !== null && $larger !== $smaller && $radius[$larger] < $radius[$smaller] * 1.25) {
                    $radius[$smaller] = max(40.0, $radius[$larger] / 1.25);
                }
            }
        }

        return $radius;
    }

    /** Stated spatial links between top-level places, seen from each side. */
    private function linksBetween(array $tops, array $unitOf): array
    {
        $isTop = array_flip($tops);
        $links = [];
        // a link to part of a land is a link to the land; links between parts of one land are its own layout
        $add = function (int $a, int $b, string $kind, ?string $direction) use (&$links, $unitOf): void {
            [$a, $b] = [$unitOf[$a], $unitOf[$b]];
            if ($a === $b) {
                return;
            }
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
        // A nation's own side of that water, when it agrees with where the water lies, is the more exact direction.
        $lyingIn = [...$this->factsOf('inside'), ...array_filter($this->factsOf('direction_in'), fn (array $fact): bool => $fact['object'] !== null && $this->isWaterNation($fact['subject']))];
        foreach ($lyingIn as $inside) {
            if (! isset($isTop[$inside['subject']]) || ! in_array($this->places[$inside['object']]['kind'] ?? null, self::WATER, true)) {
                continue;
            }
            foreach ($this->factsOf('direction_from') as $fact) {
                if ($fact['subject'] === $inside['object'] && isset($isTop[$fact['object']]) && $fact['object'] !== $inside['subject']) {
                    $add($inside['subject'], $fact['object'], 'direction', $this->sideWithinWater($inside, $fact['value']));
                }
            }
        }

        return $links;
    }

    /** The side of a body of water a place states for itself, kept only where it does not contradict where the water lies. */
    private function sideWithinWater(array $lying, string $waterSide): string
    {
        $own = $lying['type'] === 'direction_in' ? $lying['value'] : $this->statedSide($lying['subject'], $lying['object']);
        if ($own === null || $own === 'centre' || $waterSide === 'centre') {
            return $waterSide;
        }
        [$a, $b] = [self::DIRECTIONS[$own], self::DIRECTIONS[$waterSide]];

        return $a[0] * $b[0] + $a[1] * $b[1] > 0 ? $own : $waterSide;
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

    /**
     * Where a unit sits when the records place it in a part of the whole world, or on the equator,
     * which fixes the middle line of the map and leaves its place along it to the layout.
     */
    private function absoluteSpots(array $units): array
    {
        $spots = [];
        foreach ($units as $unit) {
            $direction = $this->unitDirection($unit, includePlaceQuotes: false);
            $onEquator = in_array($unit, $this->equatorial, true);
            if ($direction === null && ! $onEquator) {
                continue;
            }
            [$dx, $dy] = self::DIRECTIONS[$direction ?? 'centre'];
            $spots[$unit] = [self::W / 2 + $dx * self::W * 0.34, $onEquator ? self::H / 2 : self::H / 2 + $dy * self::H * 0.33];
        }
        uksort($spots, fn (int $a, int $b): int => [($this->unitDirection($a) ?? 'centre') !== 'centre', $a] <=> [($this->unitDirection($b) ?? 'centre') !== 'centre', $b]);

        return $spots;
    }

    /** The part of the world a unit lies in: its own, else the one all its parts state. */
    private function unitDirection(int $unit, bool $includePlaceQuotes = true): ?string
    {
        $own = $this->worldDirection($unit, $includePlaceQuotes);
        if ($own !== null || ! $this->isGroup($unit)) {
            return $own;
        }
        $partDirections = collect($this->groupParts[$unit])->map(fn (int $part): ?string => $this->worldDirection($part, $includePlaceQuotes));

        return $partDirections->unique()->count() === 1 ? $partDirections->first() : null;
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
            $direction < 0 => [0, 0.4], $direction > 0 => [0.6, 1], default => [0.25, 0.75],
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
    private function separate(array $placed, array $radius, array $links, array $absolute, float $gap = 60.0): array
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
                        'adjacent' => 20, 'land_bridge' => 150, default => $gap,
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
        // When there is spare space, keep stated world directions instead of recentring the group.
        $cx = max($maxX - (self::W / 2 - self::MARGIN) / $scale, min(self::W / 2, $minX + (self::W / 2 - self::MARGIN) / $scale));
        $cy = max($maxY - (self::H / 2 - self::MARGIN) / $scale, min(self::H / 2, $minY + (self::H / 2 - self::MARGIN) / $scale));
        foreach ($placed as $id => [$x, $y]) {
            $placed[$id] = [self::W / 2 + ($x - $cx) * $scale, self::H / 2 + ($y - $cy) * $scale];
            $radius[$id] *= $scale;
        }

        return [$placed, $radius];
    }

    // ---------------------------------------------------------------- landmass definitions

    private function restorePositions(array $tops, array $land): void
    {
        $ids = array_map($this->slug(...), $tops);
        if (array_diff(array_keys($land), $ids) || array_diff($ids, array_keys($land))) {
            throw ValidationException::withMessages(['conflict' => 'The set of surface landmasses changed. Review the readings or regenerate coastlines.']);
        }
        foreach ($tops as $id) {
            $def = $land[$this->slug($id)];
            $anchor = $def['anchor'] ?? [];
            $points = collect($def['members'] ?? [])->pluck('layout.at')->filter();
            $x = $anchor['x'] ?? $points->avg(0);
            $y = $anchor['y'] ?? $points->avg(1);
            $radius = isset($anchor['bounds'])
                ? round(max($x - $anchor['bounds'][0], $anchor['bounds'][2] - $x) / 1.45, 1)
                : ($this->at[$id]['r']);
            $this->at[$id] = ['x' => $x, 'y' => $y, 'r' => $radius, 'stated' => true];
            unset($this->sizeProposed[$id]);
        }
    }

    private function preserveCoasts(array $land): void
    {
        foreach ($land as $id => $approved) {
            $current = $this->landmasses[$id];
            if ($current['role'] !== $approved['role'] || array_column($current['inlandSeas'] ?? [], 'id') !== array_column($approved['inlandSeas'] ?? [], 'id')) {
                throw ValidationException::withMessages(['conflict' => $this->entities[$id]['name'].' has changed land or inland water. Review this conflict before regenerating coastlines.']);
            }
            foreach (['anchor', 'shape', 'core', 'bridges', 'terrainRegions', 'inlandSeas', 'members', 'behaviour', 'fallback'] as $key) {
                unset($current[$key]);
                if (isset($approved[$key])) {
                    $current[$key] = $approved[$key];
                }
            }
            $this->landmasses[$id] = $current;
        }
        // Resolve equal field strengths in the same order as the approved grid.
        $this->landmasses = array_replace($land, $this->landmasses);
    }

    private function addLandmass(int $id): void
    {
        $at = $this->at[$id];
        $slug = $this->slug($id);
        $kind = $this->places[$id]['kind'];
        $realm = $this->layerOf($id);
        $label = $this->label($id, $at['x'], $at['y'] - $at['r'] * 0.6, $kind === 'island' ? 'feature' : 'continent', $kind === 'island' ? 11 : 17, $kind === 'island' ? 78 : 96);
        $def = match ($this->isWaterNation($id) ? 'archipelago' : $kind) {
            'continent', 'supercontinent', 'region', 'territory' => [
                'id' => $slug, 'realm' => $realm, 'role' => 'continent', 'required' => true,
                'anchor' => $this->continentAnchor($id),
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
            'archipelago' => $this->archipelagoDef($id, $realm, $label),
        };
        if ($this->landmasses === []) {
            $def['fallback'] = true;
        }
        $this->landmasses[$slug] = $def;
        $this->entity($id, $realm);
    }

    private function continentAnchor(int $id): array
    {
        $at = $this->at[$id];
        $size = $this->factValue($id, 'size');
        $direction = ! $this->isPortion($id) && in_array($size, ['tiny', 'small'], true) ? $this->worldDirection($id) : null;
        [$width, $height] = match ($direction) {
            'west' => [1.20, 0.68],
            'east' => [0.88, 1.02],
            'south' => [1.12, 0.72],
            default => [1.10, 0.85],
        };

        return ['x' => $at['x'], 'y' => $at['y'], 'rx' => round($at['r'] * $width, 1), 'ry' => round($at['r'] * $height, 1), 'bounds' => $this->bounds($at)];
    }

    /** A large geographic division shapes its parent's land while keeping its own containment and identity. */
    private function addContinentalRegions(array $tops, array $approved): void
    {
        foreach ($tops as $host) {
            $hostSlug = $this->slug($host);
            if ($this->landmasses[$hostSlug]['role'] !== 'continent') {
                continue;
            }
            $extensions = [];
            $old = $approved[$hostSlug] ?? [];
            foreach ($old['terrainRegions'] ?? [] as $extension) {
                [$ox, $oy] = $extension['offset'];
                $label = collect($old['labels'])->first(fn ($label) => abs($label['at']['x'] - $old['anchor']['x'] - $ox) < 0.1 &&
                    abs($label['at']['y'] - $old['anchor']['y'] - $oy) < 0.1);
                if ($label) {
                    $extensions[$label['entity']] = $extension;
                }
            }
            $regions = $this->children($host, fn (int $child): bool => $this->layerOf($child) === 'surface'
                && $this->places[$child]['kind'] === 'region'
                && (isset($extensions[$this->slug($child)]) || $this->hasGeography($child, 'continental_extension', 'polar_extension') || ($this->places[$child]['legacy'] && preg_match('/\b(?:geographic(?:al)?|continental) region\b/iu', $this->places[$child]['quote']) === 1))
                && in_array($this->statedSide($child, $host), ['north', 'south', 'east', 'west'], true));
            foreach ($regions as $region) {
                $this->addContinentalRegion($region, $host, $hostSlug, $extensions[$this->slug($region)] ?? null);
            }
        }
    }

    private function addContinentalRegion(int $id, int $host, string $hostSlug, ?array $extension): void
    {
        $side = $this->statedSide($id, $host);
        [$dx, $dy] = self::DIRECTIONS[$side];
        $parent = $this->at[$host];
        $radius = max(100.0, $parent['r'] * 0.69);
        $farNorth = $side === 'north' && ($this->hasGeography($id, 'polar_extension') || ($this->places[$id]['legacy'] && preg_match('/\b(?:far northern|polar|arctic)\b/iu', $this->places[$id]['quote']) === 1));
        $reach = $farNorth ? $parent['y'] - 154 : ($dy !== 0 ? $parent['r'] + $radius * 0.8 : $parent['r'] * 0.7 + $radius * 0.65);
        $x = round(max($radius + 18, min(self::W - $radius - 18, $parent['x'] + $dx * $reach)), 1);
        $y = round(max($radius + 18, min(self::H - $radius - 18, $parent['y'] + $dy * $reach)), 1);
        $rx = round($radius * ($dy !== 0 ? 1.3 : 0.95), 1);
        $ry = round($radius * ($farNorth ? 0.65 : 0.9), 1);
        if ($extension !== null) {
            $x = $parent['x'] + $extension['offset'][0];
            $y = $parent['y'] + $extension['offset'][1];
            $rx = $extension['rx'];
            $ry = $extension['ry'];
            $radius = $extension['neck'] / 0.45;
            $farNorth = $side === 'north' && $ry < $radius * 0.75;
        }
        $this->at[$id] = ['x' => $x, 'y' => $y, 'r' => $radius, 'rx' => $rx, 'ry' => $ry, 'stated' => true];
        $def = &$this->landmasses[$hostSlug];
        $def['terrainRegions'][] = ['offset' => [$x - $parent['x'], $y - $parent['y']], 'rx' => $rx, 'ry' => $ry, 'neck' => round($radius * 0.45, 1)];
        $def['labels'][] = $this->label($id, $x, $y, 'region', 15, 91);
        $this->entity($id, 'surface');
        $this->checks[] = [
            'id' => 'region-'.$this->slug($id), 'type' => 'continentalRegion', 'subject' => $this->slug($id),
            'landmass' => $hostSlug, 'side' => $side, 'radius' => [round($rx / 3, 1), round($ry / 3, 1)],
            'label' => $this->nameOf($id).' occupies the '.$side.' of '.$this->nameOf($host), 'rule' => $this->ruleOf([$id]),
        ];
        if ($farNorth) {
            $rules = &$def['climate']['rules'];
            array_splice($rules, 3, 0, [['biome' => 'tundra', 'when' => ['area' => ['at' => [$x, $y], 'rx' => $rx, 'ry' => $ry]]]]);
        }
    }

    private function archipelagoDef(int $id, string $realm, array $label): array
    {
        $at = $this->at[$id];
        $ports = $this->children($id, fn (int $child): bool => $this->places[$child]['settlement'] === 'port');
        if ($realm === 'surface' && count($ports) === 2) {
            return $this->harbourArchipelago($id, $ports, $label);
        }

        return [
            'id' => $this->slug($id), 'realm' => $realm, 'role' => 'archipelago-nation', 'behaviour' => 'fixed',
            'members' => [['archetype' => 'high', 'count' => 7, 'size' => [round(max(8, $at['r'] * 0.12)), round(max(12, $at['r'] * 0.2))], 'layout' => ['type' => 'scatter', 'at' => [$at['x'], $at['y']], 'spread' => round($at['r'] * 0.8), 'minGap' => round(max(20, $at['r'] * 0.25))]]],
            'labels' => [$label],
        ];
    }

    private function harbourArchipelago(int $id, array $ports, array $label): array
    {
        $at = $this->at[$id];
        $radius = min(105.0, $at['r']);
        $relation = collect($this->factsOf('direction_from'))->first(fn (array $fact): bool => in_array($fact['subject'], $ports, true)
            && in_array($fact['object'], $ports, true) && $fact['subject'] !== $fact['object'] && $fact['value'] !== 'centre');
        $direction = $relation['value'] ?? 'east';
        [$firstPort, $secondPort] = $relation === null ? $ports : [$relation['object'], $relation['subject']];
        [$dx, $dy] = self::DIRECTIONS[$direction];
        $members = [];
        foreach ([-1, 1] as $side) {
            $members[] = [
                'archetype' => 'ria', 'count' => 1, 'size' => round($radius * ($side < 0 ? 0.16 : 0.22), 1),
                'tag' => 'harbour', 'harbour' => $this->slug($side < 0 ? $firstPort : $secondPort),
                'layout' => ['type' => 'point', 'at' => [round($at['x'] + $side * $dx * 0.45 * $radius, 1), round($at['y'] + $side * $dy * 0.45 * $radius, 1)]],
            ];
            $members[] = [
                'archetype' => 'chalk', 'count' => 1, 'size' => round($radius * 0.07, 1),
                'layout' => ['type' => 'point', 'at' => [round($at['x'] - $side * $dy * 0.40 * $radius, 1), round($at['y'] + $side * $dx * 0.40 * $radius, 1)]],
            ];
        }
        $this->checks[] = [
            'id' => 'harbour-channel-'.$this->slug($id), 'type' => 'harbourChannel', 'group' => $this->slug($id),
            'label' => $this->nameOf($id).' has two harbour islands with water between them', 'rule' => 'Generated harbour geometry',
        ];

        return [
            'id' => $this->slug($id), 'realm' => 'surface', 'role' => 'archipelago-nation', 'behaviour' => 'fixed',
            'members' => $members, 'labels' => [$label],
        ];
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
            'badlands' => 'mesa country', 'farmland' => 'farmland',
            default => null,
        };
    }

    /** Land drawn as its parts: its name over the middle of them. */
    private function addGroups(): void
    {
        foreach ($this->groupParts as $id => $parts) {
            $parts = array_values(array_filter($parts, fn (int $part): bool => isset($this->at[$part])));
            if ($parts === []) {
                continue;
            }
            $x = collect($parts)->avg(fn (int $part) => $this->at[$part]['x']);
            $labelY = collect($parts)->avg(fn (int $part) => $this->at[$part]['y'])
                - collect($parts)->min(fn (int $part) => $this->at[$part]['r']) * 0.45;
            $label = $this->label($id, $x, max(40, $labelY), 'continent', 13, 99);
            $label['offsets'] = [[0, 0], [0, -18], [0, 18], [0, -36], [0, 36]];
            $this->landmasses[$this->slug($parts[0])]['labels'][] = $label;
            $this->entity($id, 'surface');
        }
    }

    /** Sky and underground places that sit over or under the surface: each is land of its own level. */
    private function addLayerLandmasses(bool $final): void
    {
        $sharing = $this->sharingTarget();
        $ids = array_keys($this->places);
        usort($ids, fn (int $a, int $b): int => ($this->skyFootprint($b) <=> $this->skyFootprint($a)) ?: ($a <=> $b));
        foreach ($ids as $id) {
            $layer = $this->layerOf($id);
            if (! in_array($layer, ['sky', 'underground'], true) || isset($this->at[$id]) || $this->placedOnOwnLevel($id) || ! $this->drawableOnLevel($id)) {
                continue;
            }
            // what it lies over may itself be set in the interior pass that follows: wait for it once
            if (! $final && $this->awaitsLevelTarget($id)) {
                continue;
            }
            if ($this->isSkyCorridor($id) || $this->places[$id]['layer'] === 'undersea' || $this->embeddedHost($id) !== null) {
                continue;
            }
            $over = $this->overTarget($id);
            $sharers = $over !== null ? ($sharing[$layer.'|'.$over] ?? 1) : 1;
            $r = $over !== null ? max(18.0, max(24.0, min(70.0, ($this->at[$over]['r'] ?? 80) * 0.45)) / sqrt($sharers)) : 40.0;
            // what holds settlements or other places needs room for them
            $r = $this->children($id) !== [] ? max($r, 40.0) : $r;
            if ($layer === 'underground' && $this->places[$id]['kind'] !== 'settlement') {
                $r = match ($this->factValue($id, 'size')) {
                    'tiny' => 26.0, 'small' => 52.0, 'large' => 144.0, 'vast' => 180.0,
                    default => max(60.0, min(142.0, ($this->at[$over]['r'] ?? 150) * 0.8)),
                };
            }
            $skyRadius = $this->skyFootprint($id);
            $r = $skyRadius ?? $r;
            // Nothing says what it lies over: a stable open spot on its own level, marked proposed.
            $centre = match (true) {
                $over === null => $this->openLevelSpot($layer, $r),
                $skyRadius !== null => $this->skyFormationPoint($id, $over, $r),
                default => $this->spreadOver($id, $over, $sharers, $layer, $r),
            };
            $r = $centre['r'] ?? $r;
            $this->at[$id] = ['x' => $centre['x'], 'y' => $centre['y'], 'r' => $r, 'stated' => $over !== null];
            if ($over !== null) {
                $this->levelOver[$id] = $over;
            }
            $slug = $this->slug($id);
            $this->landmasses[$slug] = $this->skyFormation($id, $r) ?? [
                'id' => $slug, 'realm' => $layer, 'role' => 'island',
                'anchor' => ['x' => $centre['x'], 'y' => $centre['y'], 'r' => round($r, 1)],
                'climate' => $layer === 'sky' ? [['biome' => 'fragment meadow', 'when' => ['noise' => ['scale' => 12, 'oct' => 2, 'gt' => 0.05]]], ['biome' => 'pale stone']] : [['biome' => 'crystal ridge', 'when' => ['elev' => ['gt' => 0.42]]], ['biome' => 'violet forest']],
                'labels' => $this->places[$id]['kind'] === 'settlement' ? [] : [$this->label($id, $centre['x'], $centre['y'] + $r + 14, 'feature', 11, 80)],
            ];
            if ($this->places[$id]['kind'] === 'settlement') {
                $this->addSettlement($id, $this->landmasses[$slug], $centre['x'], $centre['y']);
            }
            $this->entity($id, $layer);
        }
    }

    private function isSkyCorridor(int $id): bool
    {
        return $this->layerOf($id) === 'sky' && ($this->hasGeography($id, 'corridor', 'network')
            || ($this->places[$id]['kind'] === 'sky_area' && collect($this->factsOf('connection'))
                ->filter(fn ($f) => $f['value'] === 'sky_route' && in_array($id, [$f['subject'], $f['object']], true))
                ->map(fn ($f) => $f['subject'] === $id ? $f['object'] : $f['subject'])->unique()->count() >= 2));
    }

    private function embeddedHost(int $id): ?int
    {
        $host = collect($this->factsOf('embedded_in'))->firstWhere('subject', $id)['object'] ?? $this->parent[$id] ?? null;

        return $host && isset($this->places[$host]) && $this->layerOf($id) === 'underground' && $this->layerOf($host) === 'sky' ? $host : null;
    }

    private function resolveEnvironments(): void
    {
        foreach ($this->places as $id => $place) {
            $slug = $this->slug($id);
            $host = $this->embeddedHost($id);
            $submerged = $place['layer'] === 'undersea' || $this->hasGeography($id, 'submerged');
            if ($submerged) {
                $waters = collect([...$this->factsOf('inside'), ...$this->factsOf('below')])
                    ->where('subject', $id)->pluck('object')->unique()->filter(fn ($water) => isset($this->at[$water])
                        && in_array($this->places[$water]['kind'], self::WATER, true));
                foreach ($waters as $water) {
                    $this->geography['features'][] = ['id' => $slug, 'realm' => 'surface', 'host' => $this->slug($water),
                        'kind' => 'submerged', 'at' => $this->coordinates($water),
                        'bearing' => self::DIRECTIONS[$this->statedSide($id, $water) ?? 'centre']];
                }
                if ($waters->isNotEmpty()) {
                    $this->at[$id] = $this->at[$waters->first()];
                    $this->entity($id, 'surface');
                }

                continue;
            }
            if ($host !== null) {
                if (! isset($this->at[$host])) {
                    continue;
                }
                $realm = 'sky';
                $this->at[$id] = $this->at[$host];
                $this->geography['features'][] = ['id' => $slug, 'realm' => $realm, 'host' => $this->slug($host),
                    'kind' => 'embedded', 'at' => $this->coordinates($host),
                    'bearing' => self::DIRECTIONS[$this->statedSide($id, $host) ?? 'centre']];
                $this->entity($id, $realm);

                continue;
            }
            if ($this->isSkyCorridor($id)) {
                $ends = collect($this->factsOf('connection'))->where('value', 'sky_route')
                    ->filter(fn ($f) => in_array($id, [$f['subject'], $f['object'], $f['second_object']], true))
                    ->flatMap(fn ($f) => [$f['subject'], $f['object']])->unique()->reject(fn ($end) => $end === $id || ! isset($this->at[$end]));
                if ($ends->isNotEmpty()) {
                    $this->at[$id] = ['x' => $ends->avg(fn ($end) => $this->at[$end]['x']), 'y' => $ends->avg(fn ($end) => $this->at[$end]['y']), 'r' => 0, 'stated' => true];
                    $this->entity($id, 'sky');
                }

                continue;
            }
            if (! isset($this->landmasses[$slug])) {
                continue;
            }
            $def = &$this->landmasses[$slug];
            if ($def['realm'] === 'underground') {
                $def['role'] = 'cavern';
                $def['depth'] = collect(['abyssal', 'deep', 'shallow'])->first(fn ($trait) => $this->hasGeography($id, $trait));
                $def['uncharted'] = $this->hasGeography($id, 'uncharted');
                $def['footprints'] = $this->cavernFootprints($id, $def);
            }
            if ($def['realm'] === 'sky' && $this->hasGeography($id, 'mobile')) {
                $def['chartReference'] = $this->coordinates($id);
                $this->entities[$slug]['proposedNote'] = 'Mobile formation shown at its chart reference. No travel schedule is implied.';
            }
            unset($def);
        }
        $this->compileNetworks();
        foreach ($this->landmasses as $slug => &$def) {
            if ($def['realm'] !== 'underground') {
                continue;
            }
            foreach ($this->geography['networks'] as $network) {
                if ($network['id'] !== $slug || $network['realm'] !== 'underground') {
                    continue;
                }
                foreach ($network['nodes'] as $host => $at) {
                    if (! collect($def['footprints'])->contains('host', $host)) {
                        $def['footprints'][] = ['at' => $at, 'host' => $host, 'r' => $def['anchor']['r'] * 0.65];
                    }
                }
            }
        }
        unset($def);
    }

    private function coordinates(int $id): array
    {
        return [$this->at[$id]['x'], $this->at[$id]['y']];
    }

    private function cavernFootprints(int $id, array $def): array
    {
        $hosts = collect($this->factsOf('below'))->where('subject', $id)->pluck('object')->unique()
            ->filter(fn ($target) => isset($this->at[$target]) && $this->layerOf($target) === 'surface');
        $parts = [];
        if ($hosts->count() > 1) {
            foreach ($hosts as $host) {
                $parts[] = ['host' => $this->slug($host), 'at' => $this->coordinates($host), 'r' => max(28, $this->at[$host]['r'] * 0.8)];
            }
        } else {
            $parts[] = ['at' => $this->coordinates($id), 'r' => $def['anchor']['r']];
        }
        foreach ($def['settlements'] ?? [] as $town) {
            if (array_is_list($town['at'])) {
                $parts[] = ['at' => $town['at'], 'r' => max(24, $def['anchor']['r'] * 0.36), 'city' => $town['id']];
            }
        }

        return $parts;
    }

    /** Endpoint positions are projections. Never turn a passage beneath two continents into a surface road. */
    private function compileNetworks(): void
    {
        $networks = [];
        foreach ($this->factsOf('connection') as $fact) {
            $realm = match ($fact['value']) {
                'sky_route' => 'sky', 'underground_passage' => 'underground', default => null,
            };
            if ($realm === null) {
                continue;
            }
            [$a, $b] = [$fact['subject'], $fact['object']];
            $record = str_starts_with($fact['record'], 'entry:') ? (int) substr($fact['record'], 6) : null;
            $owner = $fact['second_object'];
            if ($owner === null && $realm === 'sky') {
                $owner = collect([$a, $b])->first(fn ($end) => isset($this->places[$end]) && $this->isSkyCorridor($end));
            }
            if ($owner === null && $realm === 'underground') {
                $owner = collect([$a, $b])->first(fn ($end) => $this->hasGeography($end, 'network') ||
                    collect($this->factsOf('connection'))->contains(fn ($f) => $f['value'] === 'underground_passage' && $f['record'] === 'entry:'.$end && ! in_array($end, [$f['subject'], $f['object']], true)));
            }
            if ($owner === null && isset($this->places[$record]) && $this->layerOf($record) === $realm && ! in_array($record, [$a, $b], true)) {
                $owner = $record;
            }
            $key = $owner ? $this->slug($owner) : $realm.'-'.$a.'-'.$b;
            $network = &$networks[$realm.'-'.$key];
            $network ??= ['id' => $key, 'realm' => $realm, 'nodes' => [], 'edges' => [], 'schematic' => true];
            foreach ([$a, $b] as $end) {
                if (isset($this->at[$end])) {
                    $network['nodes'][$this->slug($end)] = $this->coordinates($end);
                }
            }
            $network['edges'][$a.'-'.$b] = [$this->slug($a), $this->slug($b)];
            unset($network);
        }
        foreach ($networks as $network) {
            $owner = (int) substr($network['id'], 1);
            if (isset($network['nodes'][$network['id']]) && $network['realm'] === 'underground') {
                foreach ($this->factsOf('below') as $below) {
                    $projection = $this->slug($below['object']);
                    if ($below['subject'] === $owner && isset($network['nodes'][$projection])) {
                        $network['edges']['projection-'.$projection] = [$network['id'], $projection];
                    }
                }
            }
            // An endpoint named at group scale intersects the group's charted
            // branches. This is a junction in the diagram, not a surveyed tunnel.
            foreach ($this->groupParts as $group => $parts) {
                $groupSlug = $this->slug($group);
                if (! isset($network['nodes'][$groupSlug])) {
                    continue;
                }
                foreach ($parts as $part) {
                    $partSlug = $this->slug($part);
                    if (isset($network['nodes'][$partSlug])) {
                        $network['edges']['group-'.$part] = [$groupSlug, $partSlug];
                    }
                }
            }
            $network['edges'] = array_values($network['edges']);
            $this->geography['networks'][] = $network;
        }
    }

    private function skyFootprint(int $id): ?float
    {
        if ($this->layerOf($id) !== 'sky') {
            return null;
        }
        $place = $this->places[$id];

        return match ($this->skyFormationKind($id)) {
            'scatter' => match ($this->factValue($id, 'size')) {
                'tiny' => 40.0, 'small' => 76.0, 'large' => 155.0, 'vast' => 185.0,
                default => $place['legacy'] && preg_match('/\b(?:largest|vast|enormous)\b/iu', $place['quote']) ? 165.0 : 122.0,
            },
            'chain' => 55.0,
            'water' => 78.0,
            default => 28.0,
        };
    }

    private function skyFormationKind(int $id): ?string
    {
        $place = $this->places[$id];
        $quote = $place['legacy'] ? $place['quote'] : '';

        return match (true) {
            in_array($place['kind'], ['sea', 'lake'], true) => 'water',
            $place['kind'] === 'archipelago' || $this->hasGeography($id, 'archipelago') || preg_match('/\b(?:archipelago|airborne islands|floating islands)\b/iu', $quote) === 1 => 'scatter',
            $this->hasGeography($id, 'chain') || preg_match('/\b(?:terraces|chain)\b/iu', $quote) === 1
                || ($place['kind'] === 'landmark' && collect($this->facts)->contains(fn (array $fact): bool => $fact['subject'] === $id
                    && ($fact['type'] === 'between' || $place['legacy'] && preg_match('/\b(?:lower approach|floating terraces)\b/iu', $fact['quote']) === 1))) => 'chain',
            default => null,
        };
    }

    private function skyFormationPoint(int $id, int $over, float $radius): array
    {
        $host = $this->at[$over];
        $anchor = $this->landmasses[$this->slug($over)]['anchor'] ?? [];
        // A formation can straddle a regional coastline while remaining close to its stated host.
        $rx = $anchor['rx'] ?? (isset($host['rx']) ? $host['rx'] * 1.55 : max(24.0, $host['r']));
        $ry = $anchor['ry'] ?? (isset($host['ry']) ? $host['ry'] * 1.55 : max(24.0, $host['r']));
        $staysOverLand = $this->skyMustStayOverGround($id, $over);
        $side = $this->skySideOver($id, $over);
        [$dx, $dy] = self::DIRECTIONS[$side];
        $preferred = [
            $host['x'] + $dx * ($staysOverLand ? $host['rx'] : $rx) * 0.65,
            $host['y'] + $dy * ($staysOverLand ? $host['ry'] : $ry) * 0.65,
        ];
        $taken = collect($this->landmasses)->where('realm', 'sky')->flatMap(fn (array $def): array => isset($def['members'])
            ? $this->skyClearanceDisks($def['members'])
            : [[$def['anchor']['x'], $def['anchor']['y'], $def['anchor']['r']]])->all();
        $footprint = $this->skyClearanceDisks($this->skyMembers($id, 0, 0, $radius));
        if ($footprint === []) {
            $footprint = [[0, 0, $radius]];
        }
        // A sky sea of unstated size can fit the available space without losing its stated position.
        $ground = $staysOverLand ? $this->landmasses[$this->hostLandmass($over)]['anchor'] : null;
        $isWater = $this->skyFormationKind($id) === 'water';
        $canResize = $staysOverLand && $isWater && $this->factValue($id, 'size') === null;
        $scales = $canResize ? [1, 0.85, 0.7, 0.55] : [1];
        $steps = $staysOverLand ? 16 : 8;
        $targets = collect($this->factsOf('above'))->where('subject', $id)->pluck('object')->unique()
            ->filter(fn ($target) => isset($this->at[$target]) && ! isset($this->landmasses[$this->slug($target)]))->all();
        $best = [INF, true, INF, INF, INF];
        [$x, $y] = $preferred;
        $point = ['x' => max($radius, min(self::W - $radius, $x)), 'y' => max($radius, min(self::H - $radius, $y)), 'r' => $radius];
        for ($row = -$steps; $row <= $steps; $row++) {
            for ($column = -$steps; $column <= $steps; $column++) {
                if (hypot($column, $row) > $steps || ($dx !== 0 && $column * $dx <= 0) || ($dy !== 0 && $row * $dy <= 0)) {
                    continue;
                }
                $x = $host['x'] + $column * $rx / $steps;
                $y = $host['y'] + $row * $ry / $steps;
                if ($x < $radius || $x > self::W - $radius || $y < $radius || $y > self::H - $radius) {
                    continue;
                }
                // A formation stated above both a coastal region and its continent needs a centre
                // inside the region, with room for the generated coastline to recede.
                if ($staysOverLand && hypot(($x - $host['x']) / $host['rx'], ($y - $host['y']) / $host['ry']) > ($isWater ? 1.46 : 0.8)) {
                    continue;
                }
                if ($ground && abs($x - $ground['x']) > $ground['rx'] * 1.38) {
                    continue;
                }
                $distance = hypot($x - $preferred[0], $y - $preferred[1]);
                foreach ($scales as $index => $scale) {
                    $crowding = $this->skyCrowding($x, $y, $footprint, $taken, $scale);
                    $score = $isWater
                        ? [$crowding > 0, $crowding, $index, $distance]
                        : [false, 0, 0, $distance + $crowding];
                    $miss = 0;
                    foreach ($targets as $target) {
                        $site = $this->at[$target];
                        $reach = max(40.0, $site['r'] * 1.2) + $radius * $scale * 0.5;
                        $miss = max($miss, hypot($x - $site['x'], $y - $site['y']) - $reach);
                    }
                    array_unshift($score, $miss);
                    if ($score < $best) {
                        $best = $score;
                        $point = ['x' => $x, 'y' => $y, 'r' => $radius * $scale];
                    }
                }
            }
        }

        return ['x' => round($point['x'], 1), 'y' => round($point['y'], 1), 'r' => $point['r']];
    }

    private function skyCrowding(float $x, float $y, array $footprint, array $taken, float $scale): float
    {
        $crowding = 0.0;
        foreach ($footprint as [$offsetX, $offsetY, $islandRadius]) {
            foreach ($taken as [$otherX, $otherY, $otherRadius]) {
                $overlap = max(0, $islandRadius * $scale + $otherRadius + 8 - hypot($x + $offsetX * $scale - $otherX, $y + $offsetY * $scale - $otherY));
                $crowding += $overlap * $overlap;
            }
        }

        return $crowding;
    }

    private function skyMustStayOverGround(int $id, int $over): bool
    {
        if (! isset($this->at[$over]['rx'], $this->at[$over]['ry'])) {
            return false;
        }
        $ground = $this->hostLandmass($over);

        return $ground !== null && collect($this->factsOf('above'))->contains(fn (array $fact): bool => $fact['subject'] === $id
            && $this->slug($fact['object']) === $ground);
    }

    /** Reserve room around the islands themselves, including gaps between a formation's members. */
    private function skyClearanceDisks(array $members): array
    {
        $disks = [];
        foreach ($members as $member) {
            $size = is_array($member['size']) ? max($member['size']) : $member['size'];
            $radius = $size * match ($member['archetype']) {
                'high-main', 'chalk' => 2.15,
                'spire', 'sky-lagoon' => 1.5,
                default => 2.0,
            };
            $layout = $member['layout'];
            if ($layout['type'] === 'point') {
                $disks[] = [...$layout['at'], $radius];

                continue;
            }
            [$first, , $last] = $layout['points'];
            for ($index = 0; $index < $member['count']; $index++) {
                $fraction = ($index + 0.5) / $member['count'];
                $disks[] = [$first[0] + ($last[0] - $first[0]) * $fraction, $first[1] + ($last[1] - $first[1]) * $fraction, $radius + 4];
            }
        }

        return $disks;
    }

    private function skySideOver(int $id, int $over): string
    {
        $side = $this->statedSide($id, $over);
        if ($side !== null) {
            return $side;
        }
        if (! $this->places[$id]['legacy']) {
            return 'centre';
        }
        $host = preg_quote($this->places[$over]['name'], '/');
        $pattern = '/\babove\s+(north|south|east|west)(?:ern|-central)\s+'.$host.'\b/iu';
        foreach ($this->factsOf('above') as $fact) {
            if ($fact['subject'] === $id && $fact['object'] === $over && preg_match($pattern, $fact['quote'], $match)) {
                return strtolower($match[1]);
            }
        }
        if (preg_match($pattern, $this->places[$id]['quote'], $match)) {
            return strtolower($match[1]);
        }

        return 'centre';
    }

    private function skyFormation(int $id, float $radius): ?array
    {
        if ($this->layerOf($id) !== 'sky' || ($kind = $this->skyFormationKind($id)) === null) {
            return null;
        }
        ['x' => $x, 'y' => $y] = $this->at[$id];
        $label = $this->label($id, $x, $y, $kind === 'water' ? 'region sea' : 'feature', 12, 85);

        return [
            'id' => $this->slug($id), 'realm' => 'sky', 'role' => 'archipelago-nation', 'behaviour' => 'fixed',
            'anchor' => ['x' => $x, 'y' => $y, 'r' => $radius], 'members' => $this->skyMembers($id, $x, $y, $radius), 'labels' => [$label],
        ];
    }

    private function skyMembers(int $id, float $x, float $y, float $radius): array
    {
        return match ($this->skyFormationKind($id)) {
            'scatter' => $this->skyIslandMembers($id, $x, $y, $radius),
            'chain' => [['archetype' => 'spire', 'count' => 4, 'size' => [5, 8], 'layout' => ['type' => 'chain', 'points' => [[$x - 0.85 * $radius, $y + 0.55 * $radius], [$x - 0.10 * $radius, $y + 0.18 * $radius], [$x + 0.85 * $radius, $y - 0.55 * $radius]]]]],
            'water' => [['archetype' => 'sky-lagoon', 'count' => 1, 'size' => $radius * 0.66, 'layout' => ['type' => 'point', 'at' => [$x, $y]]]],
            null => [],
        };
    }

    private function skyIslandMembers(int $id, float $x, float $y, float $radius): array
    {
        $large = $radius >= 100;
        $members = [[
            'archetype' => $large ? 'high-main' : 'chalk', 'count' => 1, 'size' => round($radius * 0.34, 1),
            'layout' => ['type' => 'point', 'at' => [$x, $y]],
            'climate' => [
                ['biome' => 'high peaks', 'when' => ['elev' => ['gt' => 0.7]]],
                ['biome' => 'mountains', 'when' => ['elev' => ['gt' => 0.54]]],
                ['biome' => 'forest', 'when' => ['noise' => ['scale' => 18, 'oct' => 3, 'gt' => 0.1]]],
                ['biome' => 'farmland', 'when' => ['shore' => ['gt' => 8]]],
                ['biome' => 'fragment meadow'],
            ],
        ]];
        $count = $large ? 6 : 3;
        $angle = crc32('sky-profile-'.$id) % 360 * M_PI / 180;
        for ($index = 0; $index < $count; $index++) {
            $heading = $angle + $index * 2 * M_PI / $count;
            $distance = $radius * ($large ? ($index % 2 === 0 ? 0.91 : 1.02) : 0.89);
            $members[] = [
                'archetype' => $large && $index % 2 === 0 ? 'chalk' : 'spire', 'count' => 1, 'size' => round($radius * (0.095 + 0.025 * ($index % 3)), 1),
                'layout' => ['type' => 'point', 'at' => [round($x + cos($heading) * $distance, 1), round($y + sin($heading) * $distance, 1)]],
            ];
        }

        return $members;
    }

    private function addSkySpacingCheck(): void
    {
        $formations = collect($this->landmasses)->where('realm', 'sky')->where('role', 'archipelago-nation')->pluck('id')->values()->all();
        if (count($formations) >= 2) {
            $this->checks[] = [
                'id' => 'sky-spacing', 'type' => 'skySpacing', 'formations' => $formations,
                'label' => 'Sky formations have visible space between them', 'rule' => 'Generated sky geometry',
            ];
        }
    }

    /** How close counts as under or over a point: its own reach, and some allowance for the land drawing the subject, whose centre the generator moves a little. */
    private function levelReach(int $id, int $over): float
    {
        $host = $this->hostLandmass($id);
        $hostRadius = $host !== null ? ($this->at[(int) substr($host, 1)]['r'] ?? 0) : 0;

        return round(max(40.0, $this->at[$over]['r'] * 1.2) + $hostRadius * 0.5, 1);
    }

    private function awaitsLevelTarget(int $id): bool
    {
        return collect($this->facts)->contains(fn (array $fact): bool => in_array($fact['type'], ['above', 'below'], true) && $fact['subject'] === $id
            && isset($this->places[$fact['object']]) && ! isset($this->at[$fact['object']]) && isset($this->parent[$fact['object']]));
    }

    /**
     * Every drawn place on the sky or underground level that is stated over or under another place is
     * checked against that place: inside its footprint when it is a landmass, else within reach of its point.
     */
    private function addLevelChecks(): void
    {
        $targets = [];
        foreach ([...$this->factsOf('above'), ...$this->factsOf('below')] as $fact) {
            if (isset($this->at[$fact['object']])) {
                $targets[$fact['subject']][$fact['object']] = true;
            }
        }
        foreach (array_keys($this->places) as $id) {
            if (! isset($this->at[$id]) || ! in_array($this->layerOf($id), ['sky', 'underground', 'undersea'], true)) {
                continue;
            }
            $over = $this->levelOver[$id] ?? $this->levelTarget($id);
            if ($over !== null) {
                $targets[$id][$over] = true;
            }
            foreach (array_keys($targets[$id] ?? []) as $target) {
                $check = [...$this->levelIdentity($id, $target), 'type' => 'above', 'subject' => $this->slug($id), 'landmass' => $this->slug($target)];
                if (! $this->isLandmass($target) || ($this->landmasses[$this->slug($target)]['role'] ?? null) === 'archipelago-nation') {
                    $check['within'] = $this->levelReach($id, $target);
                }
                $this->checks[] = $check;
            }
        }
    }

    private function levelIdentity(int $id, int $over): array
    {
        return ['id' => 'level-'.$this->slug($id).'-'.$this->slug($over), 'label' => $this->places[$id]['name'].' lies '.($this->layerOf($id) === 'sky' ? 'above ' : 'beneath ').$this->places[$over]['name'], 'rule' => $this->ruleOf([$id])];
    }

    /** How many places on one level lie over the same surface place, so they can be spread across it. */
    private function sharingTarget(): array
    {
        $count = [];
        foreach (array_keys($this->places) as $id) {
            $layer = $this->layerOf($id);
            if (in_array($layer, ['sky', 'underground'], true) && $this->drawableOnLevel($id) && ($over = ($this->placedOnOwnLevel($id) ? $this->levelTarget($id) : $this->overTarget($id))) !== null) {
                $count[$layer.'|'.$over] = ($count[$layer.'|'.$over] ?? 0) + 1;
            }
        }

        return $count;
    }

    /**
     * Where a place over a surface place sits on that place's footprint: on the side its records state,
     * else, when others share the target, at a stable spot of its own, turned until it is not on another's anchor.
     */
    private function spreadOver(int $id, int $over, int $sharers, string $layer, float $r): array
    {
        $target = $this->at[$over];
        // a settlement or landmark has no footprint to spread across: give what lies under it some room
        $target['r'] = max($target['r'], 30.0);
        $side = collect($this->factsOf('direction_in'))->first(fn (array $fact): bool => $fact['subject'] === $id && $fact['object'] === $over && $fact['value'] !== 'centre')['value'] ?? null;
        $angle = (crc32('atlas-'.$id) % 3600) / 3600 * 2 * M_PI;
        [$reach, $dx, $dy] = match (true) {
            $side !== null => [0.55, ...self::DIRECTIONS[$side]],
            $sharers > 1 => [0.35 + (crc32('reach-'.$id) % 100) / 100 * 0.25, cos($angle), sin($angle)],
            default => [0.0, 0.0, 0.0],
        };
        $taken = collect($this->landmasses)->filter(fn (array $def): bool => $def['realm'] === $layer && isset($def['anchor']));
        for ($turn = 0; $turn < 8; $turn++) {
            $x = round($target['x'] + $dx * $target['r'] * 1.1 * $reach, 1);
            $y = round($target['y'] + $dy * $target['r'] * 0.85 * $reach, 1);
            if (! $taken->contains(fn (array $def): bool => hypot($def['anchor']['x'] - $x, $def['anchor']['y'] - $y) < $r)) {
                break;
            }
            // on top of another's anchor: step off the centre, or turn around the target
            [$reach, $dx, $dy] = $reach === 0.0
                ? [0.35, cos($angle), sin($angle)]
                : [$reach, $dx * cos(0.8) - $dy * sin(0.8), $dx * sin(0.8) + $dy * cos(0.8)];
        }

        return ['x' => $x, 'y' => $y];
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
        $kind = $this->places[$id]['kind'];

        return in_array($kind, [...self::LAND, ...self::AREA_KINDS, 'settlement'], true)
            || ($this->layerOf($id) === 'sky' && in_array($kind, ['sea', 'lake'], true));
    }

    /** The surface place a sky or underground place lies over or under, from above/below facts or its container. */
    private function overTarget(int $id): ?int
    {
        // only with nothing stated over or under it does the container it lies in stand for the target
        $parent = $this->parent[$id] ?? null;

        return $this->levelTarget($id) ?? ($parent !== null && $this->pointOf($parent) !== null ? $parent : null);
    }

    /** What a place on the sky or underground level is stated to lie over or under, when that is already set on the map. */
    private function levelTarget(int $id): ?int
    {
        if (! in_array($this->layerOf($id), ['sky', 'underground'], true)) {
            return null;
        }
        $target = null;
        foreach ($this->facts as $fact) {
            if (in_array($fact['type'], ['above', 'below'], true) && $fact['subject'] === $id && isset($this->places[$fact['object']]) && $this->pointOf($fact['object']) !== null) {
                $candidate = $fact['object'];
                if ($target === null || $this->lies($candidate, $target)) {
                    $target = $candidate;
                }
            }
        }
        $other = $this->overLevel[$id] ?? null;

        return $target ?? ($other !== null && $this->pointOf($other) !== null ? $other : null);
    }

    // ---------------------------------------------------------------- what lies inside a landmass

    /** Settlements, regions, ranges, inland water and landmarks, placed inside their container by stated direction. */
    private function addInterior(): void
    {
        $pending = array_values(array_filter(array_keys($this->places), fn (int $id): bool => ! isset($this->at[$id]) && isset($this->parent[$id])
            && $this->layerOf($id) !== 'undersea' && $this->layerOf($id) === $this->layerOf($this->parent[$id])));
        for ($round = 0; $round < self::INTERIOR_ROUNDS && $pending !== []; $round++) {
            // inland water first, so a settlement set beside it can be moved off it
            usort($pending, fn (int $a, int $b): int => [! in_array($this->places[$a]['kind'], ['lake', 'sea'], true), $a] <=> [! in_array($this->places[$b]['kind'], ['lake', 'sea'], true), $b]);
            $left = [];
            foreach ($pending as $id) {
                $parent = $this->containerOf($id);
                if (! isset($this->at[$parent]) || $this->awaitsReference($id, $pending, $round)) {
                    $left[] = $id;

                    continue;
                }
                $this->placeInside($id, $parent);
            }
            $pending = $left;
        }
    }

    /**
     * A place measured from another place that is still to be set waits for it. Of two places stated
     * from each other the lower id goes first, and the last round places whatever is left, so a ring
     * of references cannot hold anything back.
     */
    private function awaitsReference(int $id, array $pending, int $round): bool
    {
        if ($round >= self::INTERIOR_ROUNDS - 1) {
            return false;
        }

        return collect($this->factsOf('direction_from'))->contains(fn (array $fact): bool => $fact['subject'] === $id && $fact['object'] !== $id
            && ! isset($this->at[$fact['object']]) && in_array($fact['object'], $pending, true)
            && ! (collect($this->factsOf('direction_from'))->contains(fn (array $back): bool => $back['subject'] === $fact['object'] && $back['object'] === $id) && $id < $fact['object']));
    }

    private function placeInside(int $id, int $parent): void
    {
        $kind = $this->places[$id]['kind'];
        $host = $this->hostLandmass($parent);
        if ($host === null || $kind === 'river' || $this->layerOf($id) === 'other_plane') {
            return;
        }
        $point = $this->interiorPoint($id, $parent, $host);
        [$x, $y, $stated, $bearing] = $point;
        if ($kind === 'settlement') {
            [$x, $y] = $this->settledPoint($id, $host, [$x, $y], $bearing);
            [$x, $y] = $this->onInlandShore($id, $host, [$x, $y]) ?? [$x, $y];
        }
        $homeland = $this->isAncestralRegion($id);
        $r = $this->interiorRadius($id, $parent, $host);
        if ($homeland && $this->factValue($id, 'size') === null) {
            $r = max($r, 0.36 * $this->at[$parent]['r']);
        }
        $this->at[$id] = ['x' => $x, 'y' => $y, 'r' => $r, 'stated' => $stated];
        if ($kind === 'settlement' && $this->landmasses[$host]['role'] === 'archipelago-nation') {
            // it stands on one of the group's islands, which the engine picks: the group is where it lies
            $group = $this->at[(int) substr($host, 1)];
            $this->at[$id] = ['x' => $group['x'], 'y' => $group['y'], 'r' => round($group['r'] * 0.8, 1), 'stated' => $stated];
        }
        $slug = $this->slug($id);
        $hostDef = &$this->landmasses[$host];
        match (true) {
            $kind === 'settlement' => $this->addSettlement($id, $hostDef, $x, $y, ($point[4] ?? false) && ! $this->onLand($hostDef, $x, $y)),
            $kind === 'landmark' && $this->places[$parent]['kind'] === 'settlement' => $this->addLandmarkOf($id, $parent, $hostDef),
            in_array($kind, ['lake', 'sea'], true) && in_array($hostDef['role'], ['continent', 'island', 'cavern'], true) => $hostDef['inlandSeas'][] = ['id' => $slug, 'at' => [$x, $y], 'rx' => round($r * 1.1, 1), 'ry' => round($r * 0.9, 1), 'enclosed' => true],
            default => null,
        };
        if (in_array($kind, ['lake', 'sea'], true) && in_array($hostDef['role'], ['continent', 'island', 'cavern'], true)) {
            if (isset($hostDef['core'])) {
                $this->keepCoreOnLand($hostDef, $x, $y, $r * 1.1, $r * 0.9);
            }
            $this->checks[] = [...$this->inlandSeaIdentity($id, $parent), 'type' => 'inlandSea', 'landmass' => $host, 'index' => count($hostDef['inlandSeas']) - 1];
        }
        if (in_array($kind, self::AREA_KINDS, true) && isset($hostDef['climate'])) {
            $this->addArea($id, $hostDef, $x, $y, $r);
        }
        if ($kind !== 'settlement' && ! ($kind === 'landmark' && $this->places[$parent]['kind'] === 'settlement')) {
            [$labelX, $labelY] = $this->clearOfLabels($hostDef['labels'] ?? [], $x, $y);
            $hostDef['labels'][] = $this->label($id, $labelX, $labelY, in_array($kind, self::WATER, true) ? 'region sea' : ($kind === 'landmark' ? 'feature' : 'region'), $homeland ? 13 : ($kind === 'landmark' ? 10 : 11), $homeland ? 81 : ($kind === 'landmark' ? 58 : 66));
        }
        unset($hostDef);
        $this->entity($id, $this->landmasses[$host]['realm']);
    }

    private function isAncestralRegion(int $id): bool
    {
        if (! in_array($this->places[$id]['kind'], ['region', 'territory', 'mountain_range', 'hills'], true)) {
            return false;
        }
        if (! $this->places[$id]['legacy']) {
            return $this->hasGeography($id, 'homeland', 'sovereign') || collect($this->factsOf('min_land_percent'))->contains('subject', $id);
        }
        $pattern = '/\b(?:ancestral (?:domain|territory|homeland)|homeland)\b/iu';
        if (preg_match($pattern, $this->places[$id]['quote'])) {
            return true;
        }

        return collect($this->factsOf('inside'))->contains(fn (array $fact): bool => $fact['subject'] === $id && preg_match($pattern, $fact['quote']));
    }

    private function inlandSeaIdentity(int $sea, int $container): array
    {
        return ['id' => 'inland-'.$this->slug($sea), 'label' => $this->places[$sea]['name'].' lies inside '.$this->places[$container]['name'], 'rule' => $this->ruleOf([$sea])];
    }

    /** A landmass's protected core is land the engine will not let water take, so an inland sea stated over it moves the core aside. */
    private function keepCoreOnLand(array &$hostDef, float $x, float $y, float $rx, float $ry): void
    {
        $hostAnchor = $hostDef['anchor'];
        foreach ($hostDef['core'] ?? [] as $index => $core) {
            $keepOut = 1.3 * max($rx, $ry) + $core['r'] + 8;
            if (hypot($core['at'][0] - $x, $core['at'][1] - $y) >= $keepOut) {
                continue;
            }
            $away = [$hostAnchor['x'] - $x, $hostAnchor['y'] - $y];
            $length = hypot(...$away);
            [$ux, $uy] = $length > 1 ? [$away[0] / $length, $away[1] / $length] : [cos(crc32($hostDef['id']) % 628 / 100), sin(crc32($hostDef['id']) % 628 / 100)];
            $moved = [round($x + $ux * $keepOut, 1), round($y + $uy * $keepOut, 1)];
            // a core pushed out toward the coast would not be inland any more; the landmass then simply has none
            $inland = hypot(($moved[0] - $hostAnchor['x']) / $hostAnchor['rx'], ($moved[1] - $hostAnchor['y']) / $hostAnchor['ry']) < 0.75;
            $hostDef['core'][$index] = $inland ? [...$core, 'at' => $moved] : null;
        }
        if (isset($hostDef['core'])) {
            $hostDef['core'] = array_values(array_filter($hostDef['core']));
        }
    }

    /** A stated size is a share of the landmass the place lies on, not of the place that holds it; unstated, a third of its container. */
    private function interiorRadius(int $id, int $container, string $host): float
    {
        $size = $this->factValue($id, 'size');
        $hostRadius = $this->at[(int) substr($host, 1)]['r'] ?? $this->at[$container]['r'];

        return max(10.0, $size !== null ? $hostRadius * self::SIZE_SHARE[$size] : $this->at[$container]['r'] * 0.3);
    }

    /** A label that would sit on another of the same landmass is moved down until it is clear. */
    private function clearOfLabels(array $labels, float $x, float $y): array
    {
        for ($step = 0; $step < 4; $step++) {
            $crowded = collect($labels)->contains(fn (array $label): bool => hypot(($label['at']['x'] ?? -9999) - $x, ($label['at']['y'] ?? -9999) - $y) < 14);
            if (! $crowded) {
                break;
            }
            $y += 22;
        }

        return [$x, $y];
    }

    /** The drawn landmass a place lies on: its container, or the nearest container above it that is drawn as land. */
    private function hostLandmass(int $id): ?string
    {
        for ($node = $id, $guard = 0; $node !== null && $guard < 20; $node = $this->containerOf($node), $guard++) {
            $slug = $this->slug($node);
            if (isset($this->landmasses[$slug])) {
                return $slug;
            }
        }

        return null;
    }

    /**
     * Inside its container. In order: the place's stated direction from places already set on the same
     * land (or on another level), the stated part of its container, a stable spot from its id (proposed).
     * The fourth value is the bearing the point lies along, for keeping places apart.
     */
    private function interiorPoint(int $id, int $parent, string $host): array
    {
        $box = $this->at[$parent];
        $coastal = $this->isCoastal($id);
        $side = $this->statedSide($id, $parent);
        $relativeSide = $this->relativeSide($id);
        $targets = $this->relativeTargets($id, $host);

        return match (true) {
            $coastal && $relativeSide !== null => $this->coastPoint($host, $relativeSide),
            $targets !== [] => [
                round(collect($targets)->avg(0), 1), round(collect($targets)->avg(1), 1), true,
                [collect($targets)->avg(2), collect($targets)->avg(3)],
            ],
            ($under = $this->levelPoint($id, $host)) !== null => $under,
            $side !== null => $this->sidePoint($box, $side === 'centre' && $relativeSide !== null ? $relativeSide : $side, $coastal, $side === 'centre' && $relativeSide !== null, $this->isLandmass($parent)),
            default => $this->stablePoint($id, $box, $coastal),
        };
    }

    /**
     * A place on the sky or underground level lies under or over what the records say, even when it is
     * also held by a place of its own level: the stated physical relation places it. Water and areas keep
     * to their land, which has to hold them, and so follow the target only where it falls on that land.
     */
    private function levelPoint(int $id, string $host): ?array
    {
        $over = $this->levelTarget($id);
        if ($over === null) {
            return null;
        }
        $sharers = collect($this->sharingTarget())->get($this->layerOf($id).'|'.$over, 1);
        $point = $this->spreadOver($id, $over, $sharers, $this->layerOf($id), 0.0);
        $this->levelOver[$id] = $over;
        $anchor = $this->landmasses[$host]['anchor'] ?? null;
        $onHost = $anchor !== null && isset($anchor['rx']) && hypot(($point['x'] - $anchor['x']) / $anchor['rx'], ($point['y'] - $anchor['y']) / $anchor['ry']) < 1;

        return $this->places[$id]['kind'] === 'settlement' || $onHost ? [$point['x'], $point['y'], true, [0, 0], true] : null;
    }

    private function statedSide(int $id, int $container): ?string
    {
        return collect($this->factsOf('direction_in'))->first(fn (array $fact): bool => $fact['subject'] === $id && $fact['object'] === $container)['value'] ?? null;
    }

    /** The side a place states from another place, when it states one. */
    private function relativeSide(int $id): ?string
    {
        return collect($this->factsOf('direction_from'))->first(fn (array $fact): bool => $fact['subject'] === $id && $fact['value'] !== 'centre')['value'] ?? null;
    }

    /**
     * Where each stated direction from a place that is already set puts this one, measured from that
     * place's resolved point so the map shows what the records say. Only places on the same land count,
     * or on another level, where land is not shared.
     */
    private function relativeTargets(int $id, string $host): array
    {
        $distance = max(34.0, 0.28 * ($this->at[(int) substr($host, 1)]['r'] ?? 0));
        $targets = [];
        foreach ($this->factsOf('direction_from') as $fact) {
            $other = $this->at[$fact['object']] ?? null;
            if ($fact['subject'] !== $id || $fact['value'] === 'centre' || $other === null || $fact['object'] === $id
                || ($this->layerOf($fact['object']) === $this->layerOf($id) && $this->hostLandmass($fact['object']) !== $host)) {
                continue;
            }
            [$dx, $dy] = self::DIRECTIONS[$fact['value']];
            $targets[] = [$other['x'] + $dx * $distance * 1.1, $other['y'] + $dy * $distance * 0.85, $dx, $dy];
        }

        return $targets;
    }

    /** A coastal place stated from another one sits near the coast of its land on the side it states, because the relation is what a check tests; the coast snap could carry it across the other place. */
    private function coastPoint(string $host, string $side): array
    {
        $land = $this->at[(int) substr($host, 1)];
        [$dx, $dy] = self::DIRECTIONS[$side];

        return [round($land['x'] + $dx * $land['r'] * 1.1 * 0.92, 1), round($land['y'] + $dy * $land['r'] * 0.85 * 0.92, 1), true, [$dx, $dy]];
    }

    private function sidePoint(array $box, string $side, bool $coastal, bool $pulled, bool $onLandmass): array
    {
        [$dx, $dy] = self::DIRECTIONS[$side];
        // at the centre of its container, drawn a little toward the side it is stated from something not set
        $reach = match (true) {
            $pulled => 0.2, $coastal => 0.95, $onLandmass => 0.55, default => 0.6,
        };

        return [round($box['x'] + $dx * $box['r'] * 1.1 * $reach, 1), round($box['y'] + $dy * $box['r'] * 0.85 * $reach, 1), true, [$dx, $dy]];
    }

    private function stablePoint(int $id, array $box, bool $coastal): array
    {
        $angle = (crc32('atlas-'.$id) % 3600) / 3600 * 2 * M_PI;
        $reach = $coastal ? 0.95 : 0.2 + (crc32('reach-'.$id) % 100) / 100 * 0.35;

        return [round($box['x'] + cos($angle) * $box['r'] * 1.1 * $reach, 1), round($box['y'] + sin($angle) * $box['r'] * 0.85 * $reach, 1), false, [cos($angle), sin($angle)]];
    }

    /**
     * A settlement's point as the map will show it: apart from every other settlement of its land,
     * and out of any inland sea, so what is placed from it uses the point that is drawn.
     */
    private function settledPoint(int $id, string $host, array $point, array $bearing): array
    {
        if (($this->landmasses[$host]['role'] ?? null) === 'archipelago-nation') {
            return $point;
        }
        $length = hypot(...$bearing);
        [$ux, $uy] = $length > 0.01 ? [$bearing[0] / $length, $bearing[1] / $length] : [cos((crc32('atlas-'.$id) % 3600) / 3600 * 2 * M_PI), sin((crc32('atlas-'.$id) % 3600) / 3600 * 2 * M_PI)];
        $others = collect($this->landmasses[$host]['settlements'] ?? [])->filter(fn (array $settlement): bool => array_is_list($settlement['at']))->pluck('at');
        for ($push = 0; $push < 4 && $others->contains(fn (array $at): bool => hypot($at[0] - $point[0], $at[1] - $point[1]) < 20); $push++) {
            $point = [$point[0] + $ux * 26, $point[1] + $uy * 26];
        }

        // Averaging several references must not reverse a stated bearing to another town.
        foreach ($this->factsOf('direction_from') as $fact) {
            $other = $fact['object'];
            if ($fact['subject'] !== $id || ! isset($this->at[$other]) || ($this->places[$other]['kind'] ?? null) !== 'settlement'
                || $this->hostLandmass($other) !== $host) {
                continue;
            }
            foreach (self::DIRECTIONS[$fact['value']] as $axis => $sign) {
                $origin = $this->at[$other][$axis === 0 ? 'x' : 'y'];
                if ($sign && ($point[$axis] - $origin) * $sign < 10) {
                    $point[$axis] = $origin + 22 * $sign;
                }
            }
        }

        return $this->clearOfInlandSeas($id, $host, $point);
    }

    /** A point inside an inland sea (with room for its shore) moves out beyond the sea's edge, on the side the records state, else straight out. */
    private function clearOfInlandSeas(int $id, string $host, array $point): array
    {
        foreach ($this->landmasses[$host]['inlandSeas'] ?? [] as $sea) {
            [$rx, $ry] = [$sea['rx'] * 1.15, $sea['ry'] * 1.15];
            [$nx, $ny] = [($point[0] - $sea['at'][0]) / $rx, ($point[1] - $sea['at'][1]) / $ry];
            if (hypot($nx, $ny) >= 1) {
                continue;
            }
            $point = $this->shorePoint($host, $sea, $this->shoreBearing($id, $sea['id'], $nx, $ny));
        }

        return $point;
    }

    /** Which way out of a sea: the side stated from that sea, else away from its centre, else the first side the place states from anything, else west. */
    private function shoreBearing(int $id, string $seaSlug, float $nx, float $ny): array
    {
        $statedFrom = collect($this->factsOf('direction_from'))->filter(fn (array $fact): bool => $fact['subject'] === $id && $fact['value'] !== 'centre');
        $ofSea = $statedFrom->first(fn (array $fact): bool => $this->slug($fact['object']) === $seaSlug)['value'] ?? null;

        return match (true) {
            $ofSea !== null => self::DIRECTIONS[$ofSea],
            hypot($nx, $ny) > 0.01 => [$nx, $ny],
            $statedFrom->isNotEmpty() => self::DIRECTIONS[$statedFrom->first()['value']],
            default => self::DIRECTIONS['west'],
        };
    }

    private function onLand(array $hostDef, float $x, float $y): bool
    {
        $anchor = $hostDef['anchor'];

        return isset($anchor['rx']) && hypot(($x - $anchor['x']) / $anchor['rx'], ($y - $anchor['y']) / $anchor['ry']) < 1;
    }

    /** $keepPoint: stated to lie under or over something away from its land, so the engine must not snap it back onto that land. */
    private function addSettlement(int $id, array &$hostDef, float $x, float $y, bool $keepPoint = false): void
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
            'archipelago-nation' => ['at' => $this->islandSettlementSite($id, $hostDef['id'])],
            default => ['at' => [$x, $y], 'snap' => match (true) {
                $keepPoint => 'none',
                ($this->isCoastal($id) || $kind === 'port') && $this->relativeSide($id) === null => 'coast',
                default => 'land',
            }],
        };
        if (($settlement['snap'] ?? null) === 'land') {
            $constraint = $this->crossLevelSettlementBearing($id);
            if ($constraint !== null) {
                $settlement['snapBearing'] = $constraint;
            }
        }
        $hostDef['settlements'][] = $settlement;
    }

    private function islandSettlementSite(int $id, string $group): array
    {
        $side = $this->statedSide($id, (int) substr($group, 1)) ?? $this->relativeSide($id);
        $count = max(1, array_sum(array_column($this->landmasses[$group]['members'] ?? [], 'count')));
        if (($this->landmasses[$group]['members'][0]['archetype'] ?? null) === 'high-main') {
            [$dx, $dy] = self::DIRECTIONS[$side ?? 'centre'];
            $span = $this->landmasses[$group]['members'][0]['size'] * 0.28;

            return ['group' => $group, 'index' => 0, 'dx' => $dx * $span, 'dy' => $dy * $span];
        }

        return match ($side) {
            null, 'centre' => ['group' => $group, 'index' => crc32('isle-'.$id) % $count],
            default => ['group' => $group, 'bearing' => self::DIRECTIONS[$side]],
        };
    }

    private function crossLevelSettlementBearing(int $id): ?array
    {
        foreach ($this->factsOf('direction_from') as $fact) {
            $other = $fact['object'];
            if ($fact['subject'] !== $id || $fact['value'] === 'centre' || ! isset($this->at[$other])
                || ($this->places[$other]['kind'] ?? null) !== 'settlement' || $this->layerOf($id) === $this->layerOf($other)) {
                continue;
            }

            return ['reference' => $this->slug($other), 'direction' => self::DIRECTIONS[$fact['value']]];
        }

        return null;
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
        $extent = collect($this->facts)->filter(fn ($fact) => $fact['subject'] === $id
            && in_array($fact['type'], ['min_land_percent', 'max_land_percent'], true)
            && $this->slug($fact['object']) === $hostDef['id'])->pluck('number', 'type');
        $forest = $this->places[$id]['kind'] === 'forest';
        if ($hostDef['realm'] === 'surface' && ($this->places[$id]['kind'] === 'territory' || $extent->isNotEmpty() || $forest || $this->isAncestralRegion($id) || $this->hasGeography($id, 'sovereign'))) {
            $this->geography['territories'][] = [
                'id' => $this->slug($id), 'host' => $hostDef['id'], 'centre' => [$x, $y],
                'min' => $extent['min_land_percent'] ?? null, 'max' => $extent['max_land_percent'] ?? null,
                'radius' => $r, 'biome' => $biome, 'elongated' => $this->places[$id]['kind'] === 'mountain_range' || $this->hasGeography($id, 'elongated'),
                'sovereign' => $this->hasGeography($id, 'sovereign') || $this->places[$id]['nature'] === 'political',
            ];
        }
        if ($biome === null) {
            return;
        }
        $rules = &$hostDef['climate'];
        $list = isset($rules['rules']) ? $rules['rules'] : $rules;
        // after the peaks, mountains and beach, before the general mix
        $area = ['at' => [$x, $y], 'rx' => round($r, 1), 'ry' => round($r * 0.8, 1)];
        array_splice($list, 3, 0, [['biome' => $biome, 'when' => ['area' => $area]]]);
        isset($rules['rules']) ? $rules['rules'] = $list : $rules = $list;
        unset($rules);
        $this->checks[] = ['id' => 'terrain-'.$this->slug($id), 'type' => 'hasBiomes', 'label' => $this->places[$id]['name'].' is '.$biome.' on '.$this->places[$this->parent[$id]]['name'], 'rule' => $this->ruleOf([$id]), 'landmass' => $hostDef['id'], 'area' => $area, 'groups' => [['biomes' => [$biome], 'minShare' => 0.05, 'label' => $biome]]];
    }

    private function addSettlementChecks(): void
    {
        foreach ($this->landmasses as $slug => $def) {
            $ids = collect($def['settlements'] ?? [])->filter(fn (array $s): bool => is_array($s['at']) && array_is_list($s['at']) && ($s['snap'] ?? null) !== 'none')->pluck('id')->all();
            if ($ids !== [] && in_array($def['role'], ['continent', 'island', 'cavern'], true)) {
                $this->checks[] = ['id' => 'settlements-'.$slug, 'type' => 'settlementOn', 'label' => 'Settlements of '.$this->landmassName($slug).' stand on it', 'rule' => 'Containment stated in the records', 'landmass' => $slug, 'settlements' => $ids];
            }
        }
        $settled = collect($this->landmasses)->flatMap(fn (array $def) => collect($def['settlements'] ?? [])->pluck('id'))->flip();
        foreach ($this->factsOf('direction_from') as $fact) {
            $a = $this->slug($fact['subject']);
            $b = isset($this->places[$fact['object']]) ? $this->slug($fact['object']) : null;
            if ($b !== null && isset($settled[$a], $settled[$b])) {
                foreach ($this->cardinals($fact['value']) as $direction) {
                    $this->checks[] = [...$this->settlementRelativeIdentity($fact, $direction), 'type' => 'settlementRelative', 'subject' => $a, 'of' => $b, 'direction' => $direction, 'margin' => 0];
                }
            }
        }
    }

    private function settlementRelativeIdentity(array $fact, string $direction): array
    {
        return [
            'id' => 'rel-'.$this->slug($fact['subject']).'-'.$this->slug($fact['object']).'-'.$direction,
            'label' => $this->places[$fact['subject']]['name'].' lies '.$direction.' of '.$this->places[$fact['object']]['name'],
            'rule' => $this->ruleOf([$fact['subject']]),
        ];
    }

    // ---------------------------------------------------------------- open water

    /**
     * Oceans and seas outside any landmass: a label in the water where the records place it. Water
     * that lies inside land is placed with the land's interior; what is left over once that is done
     * is labelled here too, so it is not lost.
     */
    private function addOpenWater(bool $openOnly = false, array $approved = []): void
    {
        foreach (array_keys($this->places) as $id) {
            if (! in_array($this->places[$id]['kind'], self::WATER, true) || isset($this->at[$id]) || $this->layerOf($id) !== 'surface'
                || ($openOnly && $this->hasLandContainer($id))) {
                continue;
            }
            $affiliation = collect($this->factsOf('coastal_water'))->first(fn (array $fact): bool => $fact['subject'] === $id && isset($this->landmasses[$this->slug($fact['object'])])
            );
            $coast = $affiliation['object'] ?? null;
            $direction = $this->worldDirection($id) ?? ($coast !== null ? $this->worldDirection($coast) : null);
            [$x, $y, $stated] = $this->waterPoint($id, $coast);
            if (! $stated) {
                $prior = collect($approved)->flatMap(fn ($land) => $land['labels'] ?? [])->firstWhere('entity', $this->slug($id));
                if (isset($prior['at']['x'], $prior['at']['y'])) {
                    [$x, $y] = [$prior['at']['x'], $prior['at']['y']];
                }
            }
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

    /** Whether anything but water holds this water: a region or territory around it is land enough. */
    private function hasLandContainer(int $id): bool
    {
        for ($node = $this->parent[$id] ?? null, $guard = 0; $node !== null && $guard < 20; $node = $this->parent[$node] ?? null, $guard++) {
            if (! in_array($this->places[$node]['kind'], self::WATER, true)) {
                return true;
            }
        }

        return false;
    }

    private function waterPoint(int $id, ?int $coast): array
    {
        // A charted crossing between named coasts locates otherwise unpositioned water.
        if ($this->worldDirection($id) === null && ! collect($this->factsOf('direction_from'))->contains('subject', $id)) {
            $above = collect($this->factsOf('above'))->where('object', $id)->pluck('subject');
            $span = collect($this->factsOf('between'))->first(fn ($fact) => $above->contains($fact['subject'])
                && isset($this->at[$fact['object']], $this->at[$fact['second_object']]));
            if ($span) {
                $a = $this->at[$span['object']];
                $b = $this->at[$span['second_object']];

                return $this->inFrame(($a['x'] + $b['x']) / 2, ($a['y'] + $b['y']) / 2, true);
            }
        }
        $shore = collect($this->factsOf('offshore_of'))->where('subject', $id)->pluck('object')
            ->sortBy(fn ($target) => $this->at[$target]['ry'] ?? INF)->first();
        if ($shore && isset($this->at[$shore]['rx'])) {
            $bearing = $this->directionBetween($id, $shore);
            [$dx, $dy] = self::DIRECTIONS[$bearing];
            $region = $this->at[$shore];

            return $this->inFrame($region['x'] + $dx * ($region['rx'] + 32), $region['y'] + $dy * ($region['ry'] + 32), true);
        }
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
            // the engine measures where a landmass lies, which a scatter of islands has no single place to do
            if (isset($isTop[$fact['subject']], $isTop[$fact['object']]) && ! $this->isArchipelago($fact['subject']) && ! $this->isArchipelago($fact['object'])) {
                foreach ($this->cardinals($fact['value']) as $direction) {
                    $this->checks[] = ['id' => 'rel-'.$this->slug($fact['subject']).'-'.$this->slug($fact['object']).'-'.$direction, 'type' => 'relative', 'label' => $this->places[$fact['subject']]['name'].' lies '.$direction.' of '.$this->places[$fact['object']]['name'], 'rule' => $this->ruleOf([$fact['subject']]), 'subject' => $this->slug($fact['subject']), 'of' => $this->slug($fact['object']), 'direction' => $direction, 'margin' => 0.01];
                }
            }
        }
        foreach ($tops as $id) {
            $direction = $this->worldDirection($id);
            if ($direction !== null && ! $this->isArchipelago($id)) {
                $this->checks[] = [
                    ...$this->locatedIdentity($id, $id, $direction), 'type' => 'located', 'subject' => $this->slug($id),
                    ...$this->locatedWindows($direction),
                ];
            }
        }
        $continents = array_filter($tops, fn ($id) => $this->landmasses[$this->slug($id)]['role'] === 'continent');
        foreach ($continents as $id) {
            $separate = array_filter($continents, fn ($other) => $other > $id && ! collect($this->bridges)->contains(fn ($bridge) => $bridge['self'] === $id && $bridge['other'] === $other)
                && ($this->groupOf[$id] ?? $id) !== ($this->groupOf[$other] ?? $other));
            if ($separate) {
                $this->checks[] = ['id' => 'detached-'.$id, 'type' => 'detached', 'subject' => $this->slug($id), 'from' => array_values(array_map($this->slug(...), $separate)),
                    'label' => $this->nameOf($id).' remains separated from '.implode(', ', array_map($this->nameOf(...), $separate)), 'rule' => 'Continental separation'];
            }
        }
        $this->addEquatorChecks();
        $this->addGroupLocatedChecks();
        foreach ($this->factsOf('larger_than') as $fact) {
            if (isset($isTop[$fact['subject']], $isTop[$fact['object']]) && ! $this->isArchipelago($fact['subject']) && ! $this->isArchipelago($fact['object'])) {
                $this->checks[] = [...$this->largerIdentity($fact), 'type' => 'larger', 'subject' => $this->slug($fact['subject']), 'than' => [$this->slug($fact['object'])], 'factor' => 1.05];
            }
        }
        foreach ($this->bridges as $bridge) {
            [$a, $b] = [$bridge['self'], $bridge['other']];
            if ($a < $b) {
                $this->addBridge($a, $b);
            }
        }
    }

    /** What names a check that a land lies in a part of the world: the id is the drawn land's, the words are its declaring place's. */
    private function locatedIdentity(int $drawn, int $declaring, string $direction): array
    {
        return ['id' => 'located-'.$this->slug($drawn), 'label' => $this->places[$declaring]['name'].' lies in the '.$direction.' of the world', 'rule' => $this->ruleOf([$declaring])];
    }

    /**
     * A cardinal direction constrains only the axis it names; the centre constrains both.
     */
    private function locatedWindows(string $direction): array
    {
        [$dx, $dy] = self::DIRECTIONS[$direction];
        $openUnnamed = $direction !== 'centre';

        return [
            'x' => $openUnnamed && $dx === 0 ? [0, 1] : $this->coordinateWindow($dx),
            'y' => $openUnnamed && $dy === 0 ? [0, 1] : $this->coordinateWindow($dy),
        ];
    }

    private function largerIdentity(array $fact): array
    {
        return ['id' => 'larger-'.$this->slug($fact['subject']).'-'.$this->slug($fact['object']), 'label' => $this->places[$fact['subject']]['name'].' is larger than '.$this->places[$fact['object']]['name'], 'rule' => $this->ruleOf([$fact['subject']])];
    }

    /** A scatter of islands, whether the records name it so or it is a nation in open water. */
    private function isArchipelago(int $id): bool
    {
        return $this->places[$id]['kind'] === 'archipelago' || $this->isWaterNation($id);
    }

    /** Land declared to lie on the equator is checked on the middle band of the map; a land of parts is checked on each part. */
    private function addEquatorChecks(): void
    {
        foreach ($this->equatorial as $unit) {
            foreach ($this->groupParts[$unit] ?? [$unit] as $subject) {
                if ($this->isArchipelago($subject)) {
                    continue;
                }
                $this->checks[] = [...$this->equatorIdentity($subject, $unit), 'type' => 'located', 'subject' => $this->slug($subject), 'x' => [0, 1], 'y' => [0.32, 0.68]];
            }
        }
    }

    private function equatorIdentity(int $drawn, int $declaring): array
    {
        return [
            'id' => 'equator-'.$this->slug($drawn),
            'label' => $this->places[$drawn]['name'].' lies on the equator'.($drawn !== $declaring ? ' with '.$this->places[$declaring]['name'] : ''),
            'rule' => $this->ruleOf([$declaring]),
        ];
    }

    /** A part of the world stated for a whole land of parts holds for each of its parts. */
    private function addGroupLocatedChecks(): void
    {
        foreach ($this->groupParts as $group => $parts) {
            $direction = $this->unitDirection($group);
            if ($direction === null) {
                continue;
            }
            foreach ($parts as $part) {
                $this->checks[] = [
                    ...$this->locatedIdentity($part, $group, $direction), 'type' => 'located', 'subject' => $this->slug($part),
                    ...$this->locatedWindows($direction),
                ];
            }
        }
    }

    // ---------------------------------------------------------------- checks the facts require

    /**
     * Every relation the records state that a check can test is required, drawn or not. A relation
     * the compiler did not manage to draw has no real check, so it gets one that always fails and says
     * why: a missing feature must not make the map report fewer failures.
     */
    private function addUndrawnChecks(): void
    {
        $present = collect($this->checks)->pluck('id')->flip();
        foreach ($this->requiredChecks() as $required) {
            if (! isset($present[$required['identity']['id']])) {
                $present[$required['identity']['id']] = true;
                $this->checks[] = [...$required['identity'], 'type' => 'undrawn', 'detail' => $this->undrawnDetail($required['places'])];
            }
        }
    }

    /** @return array<int, array{identity: array, places: int[]}> the identity (id, label, rule) of each check the facts call for */
    private function requiredChecks(): array
    {
        $required = [];
        $isPlace = fn (int $id, array $kinds): bool => in_array($this->places[$id]['kind'] ?? null, $kinds, true);
        $landish = [...self::LAND, 'region', 'territory'];
        $land = array_diff(self::LAND, ['archipelago']);
        foreach ($this->facts as $fact) {
            [$subject, $object] = [$fact['subject'], $fact['object']];
            if (! isset($this->places[$subject])) {
                continue;
            }
            $found = match ($fact['type']) {
                'connection' => $fact['value'] === 'land_bridge' && $object !== null && $isPlace($subject, $landish) && $isPlace($object, $landish)
                    ? [[$this->joinedIdentity(min($subject, $object), max($subject, $object)), [$subject, $object]]] : [],
                'larger_than' => $object !== null && $isPlace($subject, $land) && $isPlace($object, $land) && ! $this->isArchipelago($subject) && ! $this->isArchipelago($object)
                    ? [[$this->largerIdentity($fact), [$subject, $object]]] : [],
                'direction_in' => $isPlace($subject, self::LAND) && ($object === null || $isPlace($object, ['world', 'plane']))
                    ? collect($this->groupParts[$subject] ?? [$subject])->map(fn (int $drawn): array => [$this->locatedIdentity($drawn, $subject, $fact['value']), [$drawn]])->all() : [],
                'on_equator' => collect($this->groupParts[$subject] ?? [$subject])->map(fn (int $drawn): array => [$this->equatorIdentity($drawn, $subject), [$drawn]])->all(),
                'inside' => $object !== null && $isPlace($subject, ['sea', 'lake']) && $isPlace($object, $landish) && $this->layerOf($subject) === $this->layerOf($object)
                    ? [[$this->inlandSeaIdentity($subject, $this->containerOf($subject) ?? $object), [$subject]]] : [],
                'above', 'below' => $object !== null && isset($this->places[$object]) && in_array($this->layerOf($subject), ['sky', 'underground', 'undersea'], true)
                    ? [[$this->levelIdentity($subject, $object), [$subject, $object]]] : [],
                'direction_from' => $object !== null && $isPlace($subject, ['settlement']) && $isPlace($object, ['settlement'])
                    ? collect($this->cardinals($fact['value']))->map(fn (string $direction): array => [$this->settlementRelativeIdentity($fact, $direction), [$subject, $object]])->all() : [],
                default => [],
            };
            foreach ($found as [$identity, $places]) {
                $required[] = ['identity' => $identity, 'places' => $places];
            }
        }

        return $required;
    }

    private function undrawnDetail(array $ids): string
    {
        $missing = collect($ids)->first(fn (int $id): bool => isset($this->report['not_drawn'][$id]));

        return $missing !== null
            ? $this->nameOf($missing).' is not drawn: '.Str::lcfirst($this->report['not_drawn'][$missing]['reason'])
            : 'The atlas cannot draw this relation yet.';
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
            // a neck, in proportion to the smaller of the two lands it joins
            'width' => round(max(18, min(40, 0.12 * min($pa['r'], $pb['r']))), 1),
        ];
        $this->checks[] = [...$this->joinedIdentity($a, $b), 'type' => 'joined', 'a' => $sa, 'b' => $sb, 'maxWidth' => 90];
    }

    private function joinedIdentity(int $a, int $b): array
    {
        return ['id' => 'joined-'.$this->slug($a).'-'.$this->slug($b), 'label' => $this->places[$a]['name'].' and '.$this->places[$b]['name'].' are joined by a land bridge', 'rule' => $this->ruleOf([$a, $b])];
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
                'geography' => $this->geography,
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
            if (! in_array($fact['value'], ['entrance', 'realm_crossing'], true) || ! isset($this->at[$fact['subject']], $this->at[$fact['object']])) {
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
        $sizeNote = ($this->sizeProposed[$id] ?? false) ? ' Its size is proposed from how much its records place on it.' : '';
        $quotes = collect($this->facts)->filter(fn (array $f): bool => $f['subject'] === $id)->pluck('quote')->prepend($place['quote'])->unique()->values()->all();
        $this->entities[$this->slug($id)] = [
            'name' => $place['name'], 'type' => Str::of($place['settlement'] ?? $place['kind'])->replace('_', ' ')->ucfirst()->toString(),
            'status' => $stated ? 'canon' : 'proposed', 'entryId' => $id, 'rules' => [$this->ruleOf([$id])], 'facts' => $quotes, 'realm' => $realm,
            'proposedNote' => ($stated ? 'Its records state where it lies; its shape and exact position are generated.' : 'Its records do not say where it lies; this position is proposed.').$sizeNote,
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
                in_array($place['kind'], self::WATER, true) && in_array($this->layerOf($id), ['sky', 'underground'], true) => 'Water on the sky or underground level is not drawn yet.',
                $place['kind'] === 'river' => 'Rivers are generated by the terrain; a named river is not drawn yet.',
                $place['kind'] === 'plane' || $this->layerOf($id) === 'other_plane' => 'Places on another plane are not drawn on this map.',
                ! isset($this->parent[$id]) => 'Its records do not say which landmass or water it belongs to.',
                in_array($this->places[$this->parent[$id]]['kind'], self::WATER, true) && isset($this->at[$this->parent[$id]]) => 'It lies in '.$this->nameOf($this->parent[$id]).' and has no mapped landmass or island group.',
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
        $routes = collect($this->factsOf('connection'))->whereIn('value', ['road', 'river', 'sea_route']);
        if ($routes->isNotEmpty()) {
            $this->report['unsupported'][] = $routes->count().' stated roads, rivers and sea routes are not drawn yet.';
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

    private function hasGeography(int $id, string ...$traits): bool
    {
        return collect($this->factsOf('geography'))->contains(fn (array $fact) => $fact['subject'] === $id && in_array($fact['value'], $traits, true));
    }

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
