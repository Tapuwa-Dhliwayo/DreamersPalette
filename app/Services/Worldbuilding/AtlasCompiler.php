<?php

namespace App\Services\Worldbuilding;

use App\Enums\AtlasTemplate;
use App\Models\World;
use App\Models\WorldCalendar;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Compiles stored evidence without provider calls. A run owns its chart state.
 * Reset it before reuse, including after a failed or empty compilation.
 */
class AtlasCompiler
{
    use Atlas\PlacesOtherRealms;
    use Atlas\PlacesSurfaceLand;
    use Atlas\ProjectsGeography;
    use Atlas\ReadsGeography;
    use Atlas\ShapesIslands;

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

    // Built-in appearance presets and legacy display order. Topology owns chart identity.
    private const LAYER_STYLES = [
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

    /** Local to the active set of facts. The evidence graph stays intact. */
    private ?array $factIndex = null;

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

    public function compile(World $world, string $seed, ?Collection $readings = null, ?array $baseline = null, ?array $previous = null): array
    {
        $extraction = app(GeographyExtraction::class);
        $readings ??= $extraction->currentReadings($world);
        $source = $extraction->sourceFingerprint($readings);
        $this->reset();
        $this->load($world, $readings);
        $topology = (new Atlas\WorldTopology)->resolve($this->places, $this->facts, $world->name);
        foreach ($topology['review'] as [$id, $reason, $sourceClaim]) {
            $this->report['issues'][] = ['type' => 'classification_review', 'entries' => [$id], 'names' => [$this->nameOf($id)], 'record' => $sourceClaim['record'],
                'detail' => $reason.' “'.$sourceClaim['quote'].'” ('.$sourceClaim['record'].').'];
        }
        foreach ($topology['relativePhrases'] as $claim) {
            $this->report['issues'][] = ['type' => 'ambiguous_reference', 'entries' => [$claim['subject']],
                'names' => [$this->nameOf($claim['subject'])], 'record' => $claim['record'],
                'detail' => 'A relative bearing was read as a position within an area. It was not used to establish containment. “'.$claim['quote'].'” ('.$claim['record'].').'];
        }
        foreach ($topology['reversed'] as $claim) {
            $entries = [$claim['subject'], $claim['object']];
            $this->report['issues'][] = ['type' => 'extraction_disagreement', 'entries' => $entries,
                'names' => array_map($this->nameOf(...), $entries), 'record' => $claim['record'],
                'detail' => 'The same passage was read in both directions. Another source supports placing '.$this->nameOf($claim['object']).' within '.$this->nameOf($claim['subject']).'. Review “'.$claim['quote'].'” ('.$claim['record'].').'];
        }
        $this->facts = $topology['current'];
        $this->factIndex = null;
        // Only older reading sets and established surface masks need the original
        // surface solver. New physical traits must never switch a world's layout algorithm.
        $project = $baseline === null && $readings->contains('contract', 'v7');
        // Movement, counts and other placement facts can request projections even
        // when additions still belong to the established world's only surface.
        $surfaceProposal = isset($baseline['proposal']) && array_keys($topology['graph']['spaces']) === [0]
            && isset($topology['views'][0]['surface']);
        if ($project || ($topology['project'] && ! $surfaceProposal) || ! collect($this->places)->contains(fn ($p) => in_array($p['kind'], self::LAND, true) && in_array($p['layer'], [null, 'surface'], true))) {
            if (($previous['seed'] ?? null) === $seed) {
                $this->previousCharts = collect($previous['realms'] ?? [])->keyBy('id')->all();
            }
            $definition = $this->projectedWorld($world, $seed, $topology, $baseline);

            return ['definition' => $definition, 'report' => $this->finishedReport(), 'source' => $source];
        }
        $this->removeContradictions();
        $this->adoptPlacesInsideSettlements();
        $this->findContainers();
        $this->findGroups();

        $tops = $this->topLandmasses();
        if ($tops === []) {
            $definition = $this->projectedWorld($world, $seed, $topology, $baseline);

            return ['definition' => $definition, 'report' => $this->finishedReport(), 'source' => $source];
        }
        $this->layOutTopLevel($tops);
        if ($baseline !== null) {
            $this->restorePositions($tops, $baseline['land'], isset($baseline['proposal']));
        } else {
            $this->fitFinalAnchors($tops);
        }
        foreach ($tops as $id) {
            $this->addLandmass($id);
        }
        $this->addContinentalRegions($tops, $baseline['land'] ?? []);
        if ($baseline === null) {
            $this->clearContinentalExtensions($tops);
        }
        $this->addGroups();
        // open water first, so what lies in it can be set by it
        $this->addOpenWater(openOnly: true, approved: $baseline['land'] ?? []);
        // surface interiors first, so a sky or underground place can sit over a region or a settlement
        $this->addInterior();
        $this->addLayerLandmasses(final: false);
        $this->addInterior();
        $this->addLayerLandmasses(final: true);
        $this->addInterior();
        $this->addOpenWater(approved: $baseline['land'] ?? []);
        $this->resolveEnvironments();
        $this->addSettlementChecks();
        $this->addLevelChecks();
        $this->addSkySpacingCheck();
        $this->addTopLevelChecks($tops);
        if ($baseline !== null) {
            // Missing readings do not retire established land. The proposal engine
            // retains archived features and their geometry from the parent.
            $land = $baseline['land'];
            $this->preserveCoasts(isset($baseline['proposal']) ? array_intersect_key($land, $this->landmasses) : $land);
        }
        $this->reportUndrawn();
        $this->addUndrawnChecks();

        $definition = $this->definition($world, $seed);
        $definition['rules']['evidence'] = $topology['graph'];
        $definition['rules']['compilationReport'] = $this->finishedReport();
        if ($baseline !== null && ! isset($baseline['proposal'])) {
            $definition['rules']['baseline'] = ['revision' => $baseline['revision'], 'hash' => $baseline['hash']];
        }

        $compiled = ['definition' => $definition, 'report' => $this->finishedReport(), 'source' => $source];
        if ($surfaceProposal) {
            $compiled['surfaceKeys'] = array_map($this->slug(...), array_keys($topology['views'][0]['surface']));
        }

        return $compiled;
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
        $graph = (new Atlas\WorldTopology)->resolve($this->places, $this->facts, $world->name);
        $this->facts = $graph['current'];
        $this->factIndex = null;
        $this->places = array_filter($this->places, fn ($place) => ($place['state'] ?? 'current') === 'current');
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
        $definition['id'] = 'city-'.$world->id.'-'.$settlement;
        $definition['city'] = [
            'size' => $size, 'walls' => 1, 'water' => $coast === null ? 0 : 2, 'districts' => $districts,
            'settlement' => $settlement, 'coast' => $coast, 'places' => $this->placesInside($settlement),
        ];

        $definition['features']['canonChecks'] = true;
        $definition['rules']['canonChecks'] = collect($definition['city']['places'])->map(fn ($site) => [
            'id' => 'city-'.$site['entry'], 'type' => 'citySite', 'label' => $site['name'], 'entry' => $site['entry'],
            'side' => $site['side'], 'rule' => $this->places[$site['entry']]['record'].' · '.$this->places[$site['entry']]['quote'],
        ])->all();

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
            ->filter(fn (array $fact): bool => $this->isContainment($fact) && $fact['object'] === $settlement && isset($this->places[$fact['subject']])
                && ! in_array($this->places[$fact['subject']]['kind'], self::WATER, true))
            ->pluck('subject')->unique()->sort()->values()
            ->map(fn (int $id): array => ['entry' => $id, 'name' => $this->places[$id]['name'], 'side' => $this->statedSide($id, $settlement)
                ?? (preg_match('/\bcentral (?:[\pL-]+ ){0,3}(?:district|ward|quarter|part|'.preg_quote($this->nameOf($settlement), '/').')\b/iu', $this->places[$id]['quote']) ? 'centre' : null), 'kind' => $this->places[$id]['kind']])
            ->all();
    }

    private function reset(): void
    {
        $this->previousCharts = $this->measuredSites = $this->routed = [];
        $this->suggestedExtents = $this->alternatives = [];
        $this->projection = null;
        $this->places = $this->facts = $this->parent = $this->at = $this->landmasses = $this->entities = $this->checks = $this->entryNames = [];
        $this->report = ['drawn' => [], 'proposed' => [], 'not_drawn' => [], 'issues' => [], 'unsupported' => [], 'checks' => 0];
        $this->bridges = $this->groupParts = $this->groupOf = $this->sizeProposed = $this->overLevel = $this->levelOver = $this->equatorial = [];
        $this->geography = ['version' => 1, 'territories' => [], 'networks' => [], 'features' => []];
        $this->factIndex = null;
    }

    // ---------------------------------------------------------------- landmass definitions

    /**
     * This draft provides placements only. The engine copies selected additions
     * into the established manifest. Never save the draft as a replacement map.
     */
    public function proposeAdditions(World $world, Collection $readings, array $establishedDefinition): array
    {
        $land = collect($establishedDefinition['anchors']['landmasses'])->where('realm', 'surface')->keyBy('id')->all();
        $draft = $this->compile($world, $establishedDefinition['seed'], $readings, ['land' => $land, 'proposal' => true]);
        $known = $establishedDefinition['rules']['entities'];
        $references = [];
        foreach ($land as $host) {
            foreach ($host['labels'] ?? [] as $label) {
                if (isset($label['entity'], $label['at']['x'], $label['at']['y'])) {
                    $references[$label['entity']] = $label['at'];
                }
            }
            if (isset($host['anchor']['x'], $host['anchor']['y'])) {
                $references[$host['id']] = $host['anchor'];
            }
        }
        $additions = [];
        foreach ($draft['definition']['anchors']['landmasses'] ?? [] as $index => $mass) {
            if ($mass['realm'] !== 'surface' || ! in_array($mass['role'], ['continent', 'island'], true)) {
                continue;
            }
            if ($mass['role'] === 'island' && ! isset($known[$mass['id']])) {
                $additions[] = $mass['id'];
                // Use the saved reference even for regions inside a continent.
                foreach ($this->factsOf('direction_from') as $fact) {
                    $reference = $references[$this->slug($fact['object'])] ?? null;
                    if ($this->slug($fact['subject']) !== $mass['id'] || ! $reference) {
                        continue;
                    }
                    $draft['definition']['anchors']['landmasses'][$index]['bearings'][] = [
                        'from' => [$reference['x'], $reference['y']],
                        'direction' => self::DIRECTIONS[$fact['value']],
                    ];
                }
            }
            foreach ($mass['settlements'] ?? [] as $site) {
                if (! isset($known[$site['id']])) {
                    $additions[] = $site['id'];
                    foreach ($site['landmarks'] ?? [] as $landmark) {
                        if (! isset($known[$landmark])) {
                            $additions[] = $landmark;
                        }
                    }
                }
            }
        }

        // The legacy solver defaults unresolved layers to surface. Only propose
        // identities that the current snapshot actually resolves on that layer.
        $eligible = array_intersect(array_unique($additions), $draft['surfaceKeys'] ?? []);
        unset($draft['surfaceKeys']);

        return [...$draft, 'additions' => array_values($eligible)];
    }

    private function restorePositions(array $tops, array $land, bool $proposal): void
    {
        $ids = array_map($this->slug(...), $tops);
        $new = array_diff($ids, array_keys($land));
        if (! $proposal && ($new || array_diff(array_keys($land), $ids))) {
            throw ValidationException::withMessages(['conflict' => 'The set of surface landmasses changed. Review the readings or regenerate coastlines.']);
        }
        foreach ($tops as $id) {
            if (! isset($land[$this->slug($id)])) {
                if ($this->places[$id]['kind'] !== 'island') {
                    throw ValidationException::withMessages(['conflict' => 'Adding a new continent requires a layout review.']);
                }

                continue;
            }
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

    private function addLandmass(int $id, bool $reposition = false): void
    {
        $at = $this->at[$id];
        $slug = $this->slug($id);
        $kind = $this->places[$id]['kind'];
        $realm = $this->projection ?? $this->layerOf($id);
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
        if (! $reposition) {
            $this->entity($id, $realm);
        }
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
            // Some readings describe the physical divisions by bearing and contents
            // but omit an extent. Only propose a shape for peer divisions on new land.
            $divisions = $old ? [] : $this->proposedDivisions($host);
            $regions = $this->children($host, fn (int $child): bool => $this->layerOf($child) === 'surface'
                && $this->places[$child]['kind'] === 'region'
                && (isset($divisions[$child]) || isset($extensions[$this->slug($child)]) || $this->hasGeography($child, 'continental_extension', 'polar_extension') || ($this->places[$child]['legacy'] && preg_match('/\b(?:geographic(?:al)?|continental) region\b/iu', $this->places[$child]['quote']) === 1))
                && in_array($this->statedSide($child, $host), ['north', 'south', 'east', 'west'], true));
            foreach ($regions as $region) {
                $this->addContinentalRegion($region, $host, $hostSlug, $extensions[$this->slug($region)] ?? null);
                if (isset($divisions[$region]) && ! $this->hasGeography($region, 'continental_extension', 'polar_extension')) {
                    $this->entities[$this->slug($region)]['proposedNote'] .= ' Its extent is proposed from neighbouring physical divisions and their contents.';
                }
            }
        }
    }

    private function proposedDivisions(int $host): array
    {
        $peers = [];
        foreach ($this->children($host) as $id) {
            $place = $this->places[$id];
            if ($place['kind'] !== 'region' || $place['nature'] !== 'physical' || $this->layerOf($id) !== 'surface'
                || $this->factValue($id, 'size') !== null || $this->isAncestralRegion($id)
                || $this->children($id, fn ($child) => $this->layerOf($child) === 'surface') === []) {
                continue;
            }
            $side = $this->statedSide($id, $host);
            if (in_array($side, ['north', 'south', 'east', 'west'], true)) {
                $peers[$side][] = $id;
            }
        }
        if (count($peers) < 2) {
            return [];
        }

        return collect($peers)->filter(fn ($ids) => count($ids) === 1)->flatten()->flip()->all();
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
        $this->entity($id, $def['realm']);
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
        if ($this->projection && $this->hasGeography($id, 'archipelago') && ! collect($this->factsOf('island_count'))->contains('subject', $id)) {
            $ports = $this->children($id, fn ($child) => $this->places[$child]['kind'] === 'settlement' && ($this->isCoastal($child) || $this->hasGeography($child, 'island_base')));
        }
        if (($realm === 'surface' || str_ends_with($realm, '-surface')) && count($ports) === 2) {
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
        $radius = min(105.0, $this->projection ? max(78.0, $at['r']) : $at['r']);
        $relation = collect($this->factsOf('direction_from'))->first(fn (array $fact): bool => in_array($fact['subject'], $ports, true)
            && in_array($fact['object'], $ports, true) && $fact['subject'] !== $fact['object'] && $fact['value'] !== 'centre');
        $direction = $relation['value'] ?? 'east';
        [$firstPort, $secondPort] = $relation === null ? $ports : [$relation['object'], $relation['subject']];
        [$dx, $dy] = self::DIRECTIONS[$direction];
        $members = [];
        $flank = $this->projection ? 0.72 : 0.40;
        foreach ([-1, 1] as $side) {
            $members[] = [
                'archetype' => 'ria', 'count' => 1, 'size' => round($radius * ($side < 0 ? 0.16 : 0.22), 1),
                'tag' => 'harbour', 'harbour' => $this->slug($side < 0 ? $firstPort : $secondPort),
                'layout' => ['type' => 'point', 'at' => [round($at['x'] + $side * $dx * 0.45 * $radius, 1), round($at['y'] + $side * $dy * 0.45 * $radius, 1)]],
            ];
            $members[] = [
                'archetype' => 'chalk', 'count' => 1, 'size' => round($radius * 0.07, 1),
                'layout' => ['type' => 'point', 'at' => [round($at['x'] - $side * $dy * $flank * $radius, 1), round($at['y'] + $side * $dx * $flank * $radius, 1)]],
            ];
        }
        $this->checks[] = [
            'id' => 'harbour-channel-'.$this->slug($id), 'type' => 'harbourChannel', 'group' => $this->slug($id),
            'label' => $this->nameOf($id).' has two harbour islands with water between them', 'rule' => 'Generated harbour geometry',
        ];

        return [
            'id' => $this->slug($id), 'realm' => $this->projection ?? 'surface', 'role' => 'archipelago-nation', 'behaviour' => 'fixed',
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
                // Early rules should leave terrain for the other named
                // landscapes when several share an unspecified extent.
                $threshold = $this->projection && $terrains->count() > 1 ? 0.08 : -0.15;
                $rules[] = ['biome' => $biome, 'when' => ['noise' => ['scale' => 140, 'oct' => 3, 'off' => [37 * ($i + 1), 0], 'gt' => $threshold]]];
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
        if (isset($this->measuredSites[$id])) {
            $site = $this->at[$id];
            [$x, $y, $stated] = [$site['x'], $site['y'], true];
        }
        if ($this->projection && $kind === 'region' && ! $this->isCoastal($id) && ! isset($this->measuredSites[$id])) {
            [$x, $y] = $this->separateRegionalCentres($id, $parent, $x, $y);
        }
        $homeland = $this->isAncestralRegion($id);
        $r = $this->interiorRadius($id, $parent, $host);
        if ($this->projection && ! $stated && $kind === 'lake' && isset($this->landmasses[$host]['anchor']['rx'])) {
            // A proposed inland position needs room for the entire basin and
            // a hinterland. Otherwise the enforced rim becomes a circular cape.
            $anchor = $this->landmasses[$host]['anchor'];
            $reach = hypot($x - $anchor['x'], $y - $anchor['y']);
            $inland = max(0, min($anchor['rx'], $anchor['ry']) - 1.32 * $r);
            $scale = min(1, $inland / max(1, $reach));
            $x = round($anchor['x'] + ($x - $anchor['x']) * $scale, 1);
            $y = round($anchor['y'] + ($y - $anchor['y']) * $scale, 1);
        }
        if ($homeland && $this->factValue($id, 'size') === null) {
            $r = max($r, 0.36 * $this->at[$parent]['r']);
        }
        $this->at[$id] = ['x' => $x, 'y' => $y, 'r' => $r, 'stated' => $stated];
        if ($kind === 'settlement' && $this->landmasses[$host]['role'] === 'archipelago-nation') {
            // it stands on one of the group's islands, which the engine picks: the group is where it lies
            $group = $this->at[(int) substr($host, 1)];
            $this->at[$id] = ['x' => $group['x'], 'y' => $group['y'], 'r' => round($group['r'] * 0.8, 1), 'stated' => $stated];
        }
        $lake = $this->projection && $kind === 'lake';
        $waterRadiusX = round($r * ($lake ? 1.0 : 1.1), 1);
        $waterRadiusY = round($r * ($lake ? 0.72 : 0.9), 1);
        $slug = $this->slug($id);
        $hostDef = &$this->landmasses[$host];
        match (true) {
            $kind === 'settlement' => $this->addSettlement($id, $hostDef, $x, $y, ($point[4] ?? false) && ! $this->onLand($hostDef, $x, $y)),
            $kind === 'landmark' && $this->places[$parent]['kind'] === 'settlement' => $this->addLandmarkOf($id, $parent, $hostDef),
            in_array($kind, ['lake', 'sea'], true) && in_array($hostDef['role'], ['continent', 'island', 'cavern'], true) => $hostDef['inlandSeas'][] = ['id' => $slug, 'at' => [$x, $y], 'rx' => $waterRadiusX, 'ry' => $waterRadiusY, 'enclosed' => true, ...($lake ? ['shore' => 0.235] : [])],
            default => null,
        };
        if (in_array($kind, ['lake', 'sea'], true) && in_array($hostDef['role'], ['continent', 'island', 'cavern'], true)) {
            if (isset($hostDef['core'])) {
                $this->keepCoreOnLand($hostDef, $x, $y, $waterRadiusX, $waterRadiusY);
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
        // A group can select a different host part from its canonical parent.
        $seen = [];
        for ($node = $id; $node !== null && ! isset($seen[$node]); $node = $this->containerOf($node)) {
            $seen[$node] = true;
            $slug = $this->slug($node);
            if (isset($this->landmasses[$slug])) {
                return $slug;
            }
        }

        return null;
    }

    /** Distinct regions may share a sector and still have a local bearing. */
    private function separateRegionalCentres(int $id, int $parent, float $x, float $y): array
    {
        $gap = min(0.12 * $this->at[$parent]['r'], 35);
        $point = ['x' => $x, 'y' => $y];
        foreach ($this->factsOf('direction_from') as $claim) {
            $peer = $claim['object'];
            if ($claim['subject'] !== $id || ! isset($this->at[$peer]) || ($this->parent[$peer] ?? null) !== $parent
                || ! isset($this->entities[$this->slug($peer)]) || $claim['value'] === 'centre') {
                continue;
            }
            foreach (['x', 'y'] as $index => $axis) {
                $sign = self::DIRECTIONS[$claim['value']][$index];
                $reference = $this->at[$peer][$axis];
                if ($sign && abs($point[$axis] - $reference) <= $gap) {
                    $point[$axis] = $reference + $sign * $gap;
                }
            }
        }

        return [$point['x'], $point['y']];
    }

    /** The fourth value is the bearing used to keep neighbouring sites apart. */
    private function interiorPoint(int $id, int $parent, string $host): array
    {
        $box = $this->at[$parent];
        $coastal = $this->isCoastal($id);
        $side = $this->statedSide($id, $parent);
        if ($this->projection) {
            foreach ($this->factsOf('between') as $claim) {
                if ($claim['subject'] !== $id || ! isset($this->at[$claim['object']], $this->at[$claim['second_object']])) {
                    continue;
                }
                $first = $this->at[$claim['object']];
                $second = $this->at[$claim['second_object']];
                $x = ($first['x'] + $second['x']) / 2;
                $y = ($first['y'] + $second['y']) / 2;
                if (hypot($x - $box['x'], $y - $box['y']) <= $box['r']) {
                    return [$x, $y, true, self::DIRECTIONS[$side ?? 'centre']];
                }
            }
            if ($side === 'centre') {
                $toward = collect($this->factsOf('direction_in'))->first(fn ($fact) => $fact['subject'] === $id
                    && $fact['object'] === $parent && $fact['value'] !== 'centre')['value'] ?? null;
                if ($toward) {
                    return $this->sidePoint($box, $toward, $coastal, true, $this->isLandmass($parent));
                }
            }
        }
        $relativeSide = $this->relativeSide($id);
        $targets = $this->relativeTargets($id, $host);

        return match (true) {
            $this->projection && $side !== null && ! $coastal => $this->sidePoint($box, $side, false, false, $this->isLandmass($parent)),
            $this->projection && $coastal && $side && $side !== 'centre' && $this->places[$id]['kind'] === 'region' && ! in_array($this->places[$parent]['kind'], self::WATER, true) => $this->sidePoint($box, $side, true, false, false),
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
        return collect($this->factsOf('direction_in', $id))->first(fn (array $fact): bool => $fact['object'] === $container)['value'] ?? null;
    }

    /** The side a place states from another place, when it states one. */
    private function relativeSide(int $id): ?string
    {
        return collect($this->factsOf('direction_from', $id))->first(fn (array $fact): bool => $fact['value'] !== 'centre')['value'] ?? null;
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
        // Outlying physical divisions need land under their own features, even
        // when a continental part lies between them and the coastline owner.
        $anchor = $hostDef['anchor'] ?? [];
        if ($this->projection && $this->places[$id]['kind'] === 'region' && $this->places[$id]['nature'] === 'physical'
            && isset($anchor['rx']) && $hostDef['role'] === 'continent' && $this->children($id)
            && $this->statedSide($id, $this->parent[$id] ?? 0)
            && hypot(($x - $anchor['x']) / $anchor['rx'], ($y - $anchor['y']) / $anchor['ry']) > 0.75) {
            $hostDef['terrainRegions'][] = [
                'offset' => [$x - $anchor['x'], $y - $anchor['y']],
                'rx' => round(1.1 * $r, 1), 'ry' => round($r, 1), 'neck' => round(0.65 * $r, 1),
            ];
        }
        $snow = $this->places[$id]['kind'] === 'mountain_range' && in_array($this->factValue($id, 'climate'), ['cold', 'polar'], true);
        $rx = $r;
        $ry = $r * 0.8;
        if ($this->places[$id]['kind'] === 'mountain_range' && isset($hostDef['anchor']['rx'])) {
            $dx = $r * 0.2;
            $dy = $r * 0.6;
            // A directional range follows the edge of its host, leaving the
            // opposite lowlands under their own climate.
            if ($snow) {
                $bearing = $this->factValue($id, 'direction_in');
                [$dx, $dy] = match ($bearing) {
                    'north','south' => [$r * 2.25, $r * 0.2],
                    'east','west' => [$r * 0.2, $r * 2.25],
                    default => [$dx, $dy],
                };
                $rx = $r * 1.25 + abs($dx) * 0.8;
                $ry = $r * 1.25 + abs($dy) * 0.8;
            }
            if ($this->projection && $snow) {
                // Keep the mountain belt on continuous land even when the
                // procedural coastline would cut a bay through its centre.
                $hostDef['bridges'][] = ['from' => [round($x - $dx * 0.72, 6), round($y - $dy * 0.72, 6)], 'to' => [round($x + $dx * 0.72, 6), round($y + $dy * 0.72, 6)], 'width' => round(1.75 * $r)];
            }
            $hostDef['relief']['ridges'][] = ['path' => [[round($x - $dx, 1), round($y - $dy, 1)], [$x, $y], [round($x + $dx, 1), round($y + $dy, 1)]], 'width' => round(max(18, $r * ($snow ? 0.57 : 0.35))), 'height' => 0.85, 'scale' => 80];
        }
        $claims = collect($this->factsAbout($id))->filter(fn ($fact) => $fact['object'] !== $id
            && in_array($fact['type'], ['min_land_percent', 'max_land_percent'], true))
            ->groupBy(fn ($fact) => $this->slug($fact['object']));
        $suggested = $this->projection && $claims->isEmpty() && isset($this->suggestedExtents[$id]);
        if ($suggested) {
            $claims = collect($this->suggestedExtents[$id])->groupBy(fn ($fact) => $this->slug($fact['object']))
                ->filter(function ($bounds) {
                    $min = $bounds->where('type', 'min_land_percent')->pluck('number')->unique();
                    $max = $bounds->where('type', 'max_land_percent')->pluck('number')->unique();

                    return $min->count() === 1 && $max->count() === 1 && $min->first() <= $max->first();
                });
        }
        $denominator = $hostDef['id'];
        $parts = $claims->only(array_keys($hostDef['partShares'] ?? []));
        if (! $claims->has($denominator) && $parts->count() === 1) {
            $denominator = $parts->keys()->first();
        }
        $extent = $claims->get($denominator, collect())->pluck('number', 'type');
        $forest = $this->places[$id]['kind'] === 'forest';
        if (($hostDef['realm'] === 'surface' || str_ends_with($hostDef['realm'], '-surface')) && ($this->places[$id]['kind'] === 'territory' || $extent->isNotEmpty() || $forest || $this->isAncestralRegion($id) || $this->hasGeography($id, 'sovereign'))) {
            $this->geography['territories'][] = [
                'id' => $this->slug($id), 'host' => $hostDef['id'], 'centre' => [$x, $y],
                'min' => $extent['min_land_percent'] ?? null, 'max' => $extent['max_land_percent'] ?? null,
                ...($suggested && $extent->isNotEmpty() ? ['suggested' => true] : []),
                ...($denominator === $hostDef['id'] ? [] : ['division' => $denominator, 'fraction' => $hostDef['partShares'][$denominator]]),
                'radius' => $r, 'biome' => $biome, 'elongated' => $this->places[$id]['kind'] === 'mountain_range' || $this->hasGeography($id, 'elongated'),
                'sovereign' => $this->hasGeography($id, 'sovereign') || $this->places[$id]['nature'] === 'political',
            ];
        }
        if ($biome === null) {
            return;
        }
        $rules = &$hostDef['climate'];
        $list = isset($rules['rules']) ? $rules['rules'] : $rules;
        $area = ['at' => [$x, $y], 'rx' => round($rx, 1), 'ry' => round($ry, 1)];
        if ($snow) {
            // Snow cover is a local surface condition, independent of the
            // height field. Apply it before generic rock and peak colours.
            $area['wobble'] = max(4, round(0.38 * $r));
            // A mountain fact for the whole continent may be the same
            // range. Don't also scatter mountain colours over the lowlands.
            $list = array_values(array_filter($list, fn ($rule) => $rule['biome'] !== 'mountains' || ! isset($rule['when']['noise'])));
            array_unshift($list,
                ['biome' => 'ice', 'when' => ['area' => $area, 'elev' => ['gt' => 0.41]]],
                ['biome' => 'ice', 'when' => ['area' => $area, 'noise' => ['scale' => 38, 'oct' => 3, 'gt' => -0.08]]],
                ['biome' => 'tundra', 'when' => ['area' => $area]]
            );
            $biome = 'ice';
        } else {
            array_splice($list, 3, 0, [['biome' => $biome, 'when' => ['area' => $area]]]);
        }
        // Smaller named terrain patches inside a snow belt retain their
        // own surface. A volcanic vent can occupy a frozen mountain range.
        $snowfield = collect($list)->first(fn ($rule) => $rule['biome'] === 'ice' && isset($rule['when']['area']['rx']));
        if ($snowfield) {
            $field = $snowfield['when']['area'];
            $smaller = [];
            foreach ($list as $key => $rule) {
                $patch = $rule['when']['area'] ?? null;
                if (isset($patch['rx']) && $patch['rx'] * $patch['ry'] < $field['rx'] * $field['ry']) {
                    $smaller[] = $rule;
                    unset($list[$key]);
                }
            }
            $list = [...$smaller, ...$list];
        }
        isset($rules['rules']) ? $rules['rules'] = $list : $rules = $list;
        unset($rules);
        $this->checks[] = ['id' => 'terrain-'.$this->slug($id), 'type' => 'hasBiomes', 'label' => $snow ? $this->places[$id]['name'].' has snow cover' : $this->places[$id]['name'].' is '.$biome.' on '.$this->places[$this->parent[$id]]['name'], 'rule' => $this->ruleOf([$id]), 'landmass' => $hostDef['id'], 'area' => $area, 'groups' => [['biomes' => [$biome], 'minShare' => $snow ? 0.25 : 0.05, 'label' => $biome]]];
    }

    private function addSettlementChecks(): void
    {
        foreach ($this->landmasses as $slug => $def) {
            if ($this->projection && $def['realm'] !== $this->projection) {
                continue;
            }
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
        $waterLabels = [];
        foreach ($approved as $host => $mass) {
            foreach ($mass['labels'] ?? [] as $label) {
                if (($label['at']['type'] ?? null) === 'open-water' && isset($label['entity'])) {
                    $waterLabels[$label['entity']] = [$host, $label];
                }
            }
        }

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
            [$establishedHost, $prior] = $waterLabels[$this->slug($id)] ?? [null, null];
            if (! $stated) {
                if (isset($prior['at']['x'], $prior['at']['y'])) {
                    [$x, $y] = [$prior['at']['x'], $prior['at']['y']];
                }
            }
            [$dx, $dy] = self::DIRECTIONS[$direction ?? 'centre'];
            $this->at[$id] = ['x' => $x, 'y' => $y, 'r' => 0, 'stated' => $stated];
            // A nearer island must never inherit a sea label from an existing coast.
            $host = $establishedHost ?? $this->nearestLandmass($x, $y);
            if (! isset($this->landmasses[$host])) {
                // The archived host still carries its label in the frozen parent.
                continue;
            }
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
        foreach ($this->ancestorsOf($id) as $node) {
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
        $bearings = collect($this->factsOf('direction_from'))->where('subject', $id)
            ->filter(fn ($fact) => isset($this->at[$fact['object']]))->pluck('value', 'object');
        $shore = collect([...$this->factsOf('offshore_of'), ...$this->factsOf('coastal_water')])
            ->where('subject', $id)->pluck('object')->unique()
            ->filter(fn ($target) => $bearings->has($target) && isset($this->at[$target]['rx']))
            ->sortBy(fn ($target) => $this->at[$target]['ry'])->first();
        if ($shore && isset($this->at[$shore]['rx'])) {
            $bearing = $this->directionBetween($id, $shore);
            [$dx, $dy] = self::DIRECTIONS[$bearing];
            $region = $this->at[$shore];

            return $this->inFrame($region['x'] + $dx * ($region['rx'] + 32), $region['y'] + $dy * ($region['ry'] + 32), true);
        }
        // Opposing bearings describe a channel between named shores. A group
        // centroid can be far inland, so use the actual facing constituents.
        foreach ([['east', 'west'], ['south', 'north']] as [$forward, $back]) {
            $a = $bearings->search($forward);
            $b = $bearings->search($back);
            if ($a === false || $b === false) {
                continue;
            }
            $first = $this->at[$a];
            $second = $this->at[$b];
            [$dx, $dy] = self::DIRECTIONS[$forward];
            $difference = $first['r'] - $second['r'];

            return $this->inFrame(($first['x'] + $second['x'] + $dx * $difference * 1.1) / 2,
                ($first['y'] + $second['y'] + $dy * $difference * 0.85) / 2, true);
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
            if ($separate && $this->projection === null) {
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

    private function definition(World $world, string $seed, ?array $projections = null): array
    {
        $realms = collect($this->landmasses)->pluck('realm')->unique();
        $realmList = $projections ?? collect(self::LAYER_STYLES)->filter(fn ($realm, $id) => $realms->contains($id))->map(fn (array $realm, string $id): array => [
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
            'anchors' => ['format' => 3, 'landmasses' => array_values($this->landmasses), 'entrances' => $projections === null ? $this->entrances() : [], 'routes' => []],
        ];
        if ($projections === null && count($realmList) > 1) {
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
        $quotes = collect($this->factsAbout($id))->pluck('quote')->prepend($place['quote'])->unique()->values()->all();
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
        $this->reportMissingIdentities();
    }

    private function reportMissingIdentities(): void
    {
        // Preserve first citation order within each entry, even across duplicates.
        $missing = [];
        foreach ($this->facts as $fact) {
            foreach ([$fact['subject'], $fact['object'], $fact['second_object']] as $id) {
                if ($id && ! isset($this->places[$id])) {
                    $missing[$id][$fact['record']] = true;
                }
            }
        }
        ksort($missing);
        foreach ($missing as $id => $records) {
            $this->report['issues'][] = [
                'type' => 'missing_identity', 'entries' => [$id], 'names' => [$this->entryNames[$id] ?? "entry {$id}"],
                'detail' => 'Geographical facts reference an entry without a place classification. '.implode(', ', array_keys($records)),
            ];
        }
        $routes = collect($this->factsOf('connection'))->whereIn('value', ['road', 'river', 'sea_route'])
            ->reject(fn ($route) => isset($this->routed[$route['record'].'|'.$route['value']]));
        if ($routes->isNotEmpty()) {
            $this->report['unsupported'][] = $routes->count().' recorded route claims have no local path on this chart.';
        }
    }

    private function notDrawn(int $id, string $reason): void
    {
        $this->report['not_drawn'][$id] = ['entry' => $id, 'name' => $this->places[$id]['name'], 'reason' => $reason];
    }

    private function finishedReport(): array
    {
        $other = array_diff_key($this->places, array_flip($this->report['drawn']), $this->report['not_drawn']);

        return [
            'context' => array_values(array_map(fn ($place) => $place['name'], $other)),
            'drawn' => count(array_unique($this->report['drawn'])),
            'proposed' => array_values(collect($this->report['proposed'])->unique('entry')->all()),
            'not_drawn' => array_values($this->report['not_drawn']),
            'issues' => $this->report['issues'],
            'unsupported' => array_values(array_unique($this->report['unsupported'])),
            'checks' => $this->report['checks'],
            'places' => count($this->places),
        ];
    }

    // ---------------------------------------------------------------- small lookups

    private function hasGeography(int $id, string ...$traits): bool
    {
        foreach ($this->factsOf('geography', $id) as $claim) {
            if (in_array($claim['value'], $traits, true)) {
                return true;
            }
        }

        return false;
    }

    /** Preserve accepted order. Several rules deliberately use the first matching claim. */
    private function indexFacts(): void
    {
        $this->factIndex = [];
        foreach ($this->facts as $fact) {
            $this->factIndex['type'][$fact['type']][] = $fact;
            $this->factIndex['subject'][$fact['subject']][] = $fact;
            $this->factIndex['local'][$fact['subject']][$fact['type']][] = $fact;
        }
    }

    private function factsOf(string $type, ?int $subject = null): array
    {
        if ($this->factIndex === null) {
            $this->indexFacts();
        }

        return $subject === null ? ($this->factIndex['type'][$type] ?? []) : ($this->factIndex['local'][$subject][$type] ?? []);
    }

    private function factsAbout(int $id): array
    {
        if ($this->factIndex === null) {
            $this->indexFacts();
        }

        return $this->factIndex['subject'][$id] ?? [];
    }

    private function factValue(int $id, string $type): ?string
    {
        return $this->factsOf($type, $id)[0]['value'] ?? null;
    }

    private function isContradicted(int $id): bool
    {
        return collect($this->report['issues'])->contains(fn (array $issue): bool => $issue['type'] === 'contradiction' && in_array($id, $issue['entries'], true));
    }

    private function isCoastal(int $id): bool
    {
        return $this->factsOf('coastal', $id) !== [] || $this->places[$id]['settlement'] === 'port';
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
        return 'e'.$id.($this->projection === null ? '' : '-'.$this->projection);
    }

    private function nameOf(int $id): string
    {
        return $this->places[$id]['name'] ?? "entry {$id}";
    }
}
