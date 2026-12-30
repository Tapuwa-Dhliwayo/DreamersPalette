<?php

namespace App\Services\Worldbuilding\Atlas;

use App\Models\World;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait ProjectsGeography
{
    private array $previousCharts = [];

    private array $routed = [];

    private array $measuredSites = [];

    private array $suggestedExtents = [];

    private array $alternatives = [];

    private ?string $projection = null;

    private function chart(int $space, string $name, string $layer): array
    {
        // Saved edits refer to chart IDs. A new palette must never rename an existing chart.
        $suffix = match ($layer) {
            'surface', 'sky', 'underground', 'undersea' => $layer,
            default => substr(hash('sha256', $layer), 0, 14),
        };
        $style = self::LAYER_STYLES[$layer] ?? self::LAYER_STYLES['surface'];
        $label = Str::ucfirst(str_replace('_', ' ', $layer));

        return [
            'id' => 's'.$space.'-'.$suffix,
            'space' => 's'.$space,
            'spaceName' => $name,
            'layer' => $label,
            'name' => $name.' · '.$label,
            'label' => $label,
            'title' => Str::upper($name).' · '.Str::upper($label),
            'subtitle' => '',
            'tone' => $style['tone'],
            'terrainPalette' => $style['palette'],
            'editable' => true,
            'riverThreshold' => 150,
            'labels' => [],
        ];
    }

    private function projectedWorld(World $world, string $seed, array $topology, ?array $baseline): ?array
    {
        if ($baseline !== null) {
            throw ValidationException::withMessages(['conflict' => 'The saved surface cannot be transferred to a different set of geographical spaces. Draw a separate layout to keep the original intact.']);
        }
        $graph = $topology['graph'];
        foreach ($graph['facts'] as $fact) {
            if ($fact['type'] === 'inlet_count' && ! $this->hasGeography($fact['subject'], 'polar_continuity')) {
                $this->report['unsupported'][] = $this->nameOf($fact['subject']).' · inlet geometry is currently limited to joined polar coastlines. “'.$fact['quote'].'” ('.$fact['record'].').';
            }
            if (in_array($fact['type'], ['crosses', 'inland', 'min_land_percent', 'max_land_percent', 'embedded_in'], true)) {
                $this->report['unsupported'][] = $this->nameOf($fact['subject']).' · '.str_replace('_', ' ', $fact['type']).' requires verification against the final terrain. “'.$fact['quote'].'” ('.$fact['record'].').';
            }
        }
        $realms = [];
        foreach ($topology['unplaced'] as $id => $reason) {
            if (isset($this->places[$id])) {
                $this->notDrawn($id, $reason);
                $this->report['not_drawn'][$id]['evidence'] = $this->places[$id]['record'].' · '.$this->places[$id]['quote'];
                $dependency = collect($graph['parents'][$id] ?? [])->first(fn ($parent) => isset($topology['unplaced'][$parent]));
                if ($dependency) {
                    $this->report['not_drawn'][$id]['dependency'] = $this->nameOf($dependency);
                }
            }
        }
        // Preserve record order within each identity for citations and movement evidence.
        $topology['evidence'] = collect($graph['facts'])->groupBy('subject');
        foreach ($topology['views'] as $space => $layers) {
            ksort($layers);
            if (isset($layers['surface'])) {
                $layers = ['surface' => $layers['surface']] + $layers;
            }
            $surface = [];
            $surfaceIndex = null;
            foreach ($layers as $layer => $ids) {
                $layer = (string) $layer;
                $realm = $this->chart($space, $graph['spaces'][$space], $layer);
                $this->projection = $realm['id'];
                $this->projectLayer($realm, $ids, $topology, $space, $layer, $seed, $surface);
                if ($layer === 'surface') {
                    $surface = $this->at;
                    $surfaceIndex = count($realms);
                }
                if ($layer === 'sky' && $surfaceIndex !== null && isset($realm['landings'])) {
                    $realms[$surfaceIndex]['landings'] = $realm['landings'];
                }
                $realms[] = $realm;
            }
        }
        $this->projection = null;
        $this->facts = $topology['current'];
        $this->factIndex = null;
        $this->reportMissingIdentities();
        foreach ($graph['spaces'] as $space => $name) {
            if (! $space || isset($topology['unplaced'][$space])) {
                continue;
            }
            if (isset($topology['views'][$space]) || in_array($space, $this->report['drawn'], true)) {
                $this->report['drawn'][] = $space;
            } else {
                $this->notDrawn($space, 'This space has no resolved features in the current snapshot.');
            }
        }
        if (! $realms) {
            return null;
        }
        $definition = $this->definition($world, $seed, $realms);
        $overlays = [['evidence', 'Placement sources']];
        $definition['layersOff'][] = 'evidence';
        $layers = collect($realms)->groupBy('space');
        if ($layers->contains(fn ($views) => $views->contains('layer', 'Sky') && $views->contains('layer', 'Surface'))) {
            $overlays[] = ['projection', 'Sky over surface'];
            $definition['layersOff'][] = 'projection';
        }
        $moving = collect($this->landmasses)->contains(fn ($mass) => ($mass['behaviour'] ?? 'fixed') !== 'fixed'
            || collect($mass['members'] ?? [])->contains(fn ($member) => ($member['behaviour'] ?? 'fixed') !== 'fixed'));
        if ($moving) {
            $definition['features']['motion'] = true;
            $overlays[] = ['positions', 'Movement & possible positions'];
        }
        if (collect($realms)->contains(fn ($realm) => ! empty($realm['seaLinks']) || ! empty($realm['roads']) || ! empty($realm['corridors'])) || collect($this->landmasses)->contains(fn ($mass) => ! empty($mass['passage']))) {
            $overlays[] = ['passages', 'Proposed routes'];
        }
        $definition['layerGroups'][] = ['label' => 'Geography', 'layers' => $overlays];
        $wrapped = collect($realms)->where('wrap', 'y')->pluck('id')->all();
        if ($wrapped) {
            $definition['features']['seamWrap'] = ['realms' => $wrapped, 'label' => 'Join polar edges'];
        }
        // The browser checks these generated shapes in addition to the
        // record-based assertions. Keep the history total consistent with it.
        foreach ($this->landmasses as $mass) {
            $this->report['checks'] += (int) (isset($mass['positions']) || isset($mass['morphology']));
            $this->report['checks'] += (int) ! empty($mass['passage']);
        }
        foreach ($realms as $realm) {
            $this->report['checks'] += count($realm['seaLinks'] ?? []) + count($realm['roads'] ?? []);
        }
        $definition['rules']['topology'] = $graph;
        $periods = $this->historicalRecords($graph);
        if ($periods) {
            $definition['rules']['past'] = $periods;
        }
        $definition['rules']['compilationReport'] = $this->finishedReport();

        return $definition;
    }

    /** An undated past statement cannot put two lost places in the same era. */
    private function historicalRecords(array $graph): array
    {
        $records = [];
        foreach ([...$graph['nodes'], ...$graph['facts']] as $claim) {
            if (($claim['state'] ?? null) !== 'historical' || ($claim['confidence'] ?? 'certain') !== 'certain') {
                continue;
            }
            $id = $claim['subject'] ?? $claim['entry'];
            if (isset($graph['nodes'][$id])) {
                $records[$id.'-'.$claim['record']] ??= ['entry' => $id, 'record' => $claim['record'], 'name' => $graph['nodes'][$id]['name'], 'quote' => $claim['quote']];
            }
        }

        return array_values($records);
    }

    /** Use the stored evidence, even if the author's live records have since changed.
     * Other features appear only as references named in the past account. */
    public function historicalView(World $world, array $definition, int $index): ?array
    {
        $this->reset();
        $graph = $definition['rules']['topology'] ?? null;
        $period = $definition['rules']['past'][$index] ?? null;
        if (! $graph || ! $period) {
            return null;
        }
        $id = $period['entry'];
        $named = [$id => true];
        foreach ($graph['facts'] as $fact) {
            if ($fact['subject'] !== $id || $fact['record'] !== $period['record']
                || ($fact['state'] ?? null) !== 'historical' || ($fact['confidence'] ?? 'certain') !== 'certain') {
                continue;
            }
            $this->facts[] = [...$fact, 'state' => 'current'];
            foreach (array_filter([$fact['space'] ?? null, $fact['object'], $fact['second_object']]) as $reference) {
                $named[$reference] = true;
            }
        }
        $this->places = array_intersect_key($graph['nodes'], $named);
        if (! isset($this->places[$id])) {
            return null;
        }
        $this->places[$id]['state'] = 'current';
        if (($graph['nodes'][$id]['state'] ?? 'current') !== 'historical') {
            $this->places[$id]['layer'] = null;
            $this->places[$id]['motion'] = null;
            $this->places[$id]['quote'] = $period['quote'];
            $this->places[$id]['record'] = $period['record'];
        }
        $this->entryNames = array_column($this->places, 'name', 'entry');
        $topology = (new WorldTopology)->resolve($this->places, $this->facts, $definition['name']);
        $past = $this->projectedWorld($world, $definition['seed'], $topology, null);
        if (! $past || ! collect($past['rules']['entities'])->contains('entryId', $id)) {
            return null;
        }
        $past['name'] = $period['name'].' · Past';
        $past['rules']['past'] = $definition['rules']['past'];
        $past['rules']['period'] = $index;

        return $past;
    }

    private function projectLayer(array &$realm, array $ids, array $topology, int $space, string $layer, string $seed, array $surface): void
    {
        $places = array_intersect_key($this->places, $ids);
        [$references, $facing] = $this->selectChartFacts($topology, $ids, $places, $space, $layer, $surface);
        $this->resolvePolarExtents();
        $this->selectSnapshot();
        $this->factIndex = null;
        if ($layer === 'sky') {
            $this->chartSkyCorridors($realm, $ids);
        }
        $this->parent = [];
        $this->findContainers();
        $bays = $this->solveChart($realm, $places, $references, $seed);
        $this->alignToSurface($references);

        // Shape overrides belong to this manifestation. Restore the canonical
        // classification before another chart sees the same identity.
        $land = $this->projectLand($realm, $places, $layer, $bays, $topology['relativePhrases']);
        $this->placeContinentalParts($places, $land);
        $this->placeProjectedInteriors($places, $land, $facing);
        $this->alignChartSites($places, $land);
        $this->addProjectionChecks($ids, $land);
        $this->addSettlementChecks();
        $this->chartRoads($realm, $places);
        $this->chartSeaLinks($realm, $ids);
        $this->chartEnvironment($realm, $places, $topology['current'], $space, $layer, $land);
        $this->describeChart($realm, $places, $land, $references, $topology, $space, $layer);
        $realm = (new Strata)->project($realm, $this->entities, $topology['current']);
        $this->places = array_replace($this->places, $places);
    }

    /** Keep local constraints separate from surface references and named facing sides. */
    private function selectChartFacts(array $topology, array $ids, array $places, int $space, string $layer, array $surface): array
    {
        $this->facts = [];
        $this->factIndex = null;
        $references = $facing = [];
        foreach ($topology['current'] as $fact) {
            if (! isset($ids[$fact['subject']]) || ($fact['space'] ?? $space) !== $space || ($fact['layer'] ?? $layer) !== $layer) {
                continue;
            }
            if ($fact['object'] === $space && in_array($fact['type'], ['inside', 'part_of', 'member_of'], true)) {
                continue;
            }
            if ($fact['object'] !== null && ! isset($ids[$fact['object']]) && $fact['object'] !== $space) {
                if (isset($surface[$fact['object']]) && in_array($fact['type'], ['above', 'below', 'inside', 'direction_in', 'between'], true)) {
                    $references[$fact['subject']][$fact['object']] = $surface[$fact['object']];
                    if (isset($surface[$fact['second_object']])) {
                        $references[$fact['subject']][$fact['second_object']] = $surface[$fact['second_object']];
                    }
                }

                continue;
            }
            if ($fact['type'] === 'direction_in' && $fact['object'] && preg_match('/\bside of\b/iu', $fact['quote'])) {
                // A named side of a host faces a neighbour. A compass value
                // supplied by the reader for this phrase may be wrong.
                $neighbours = array_filter($this->places, fn ($place) => preg_match('/(?<![\pL\pN])'.preg_quote($place['name'], '/').'\s+side of\b/iu', $fact['quote']));
                if (count($neighbours) === 1) {
                    $facing[$fact['subject']] = [$fact['object'], array_key_first($neighbours), $fact['quote']];
                    $fact['type'] = 'inside';
                    $fact['value'] = null;
                }
            }
            if ($fact['object'] === $space && $fact['type'] === 'direction_from') {
                // A space has no point from which to measure an external bearing.
                // Keep the original claim in the graph. Only in-space directions place it.
                continue;
            }
            $ocean = ($places[$fact['object']]['kind'] ?? null) === 'ocean';
            // A bearing inside a named ocean is local to that ocean. Its
            // eastern islands may still lie west of the world centre.
            $oceanFrame = $ocean && isset($topology['graph']['spaces'][$fact['object']]);
            if ($ocean && ! $oceanFrame && $fact['type'] === 'direction_in' && $fact['object'] !== $space) {
                $fact['type'] = 'direction_from';
                $this->facts[] = $fact;

                continue;
            }
            if (($fact['object'] === $space || $oceanFrame) && $fact['type'] === 'direction_in') {
                $fact['object'] = null;
            }
            if ($ocean && $fact['type'] === 'direction_from' && in_array($places[$fact['subject']]['kind'], ['continent', 'supercontinent'], true)) {
                // An ocean's label is not a fixed centre for a detached continent.
                $fact['object'] = null;
                $fact['type'] = 'direction_in';
            }
            if ($ocean && in_array($fact['type'], ['inside', 'member_of', 'part_of', 'adjacent_to'], true)) {
                continue;
            }
            if (in_array($fact['type'], ['member_of', 'part_of'], true)) {
                $fact['relation'] = $fact['type'];
                $fact['type'] = 'inside';
            }
            $this->facts[] = $fact;
        }
        // Possible sites inform an illustrative movement study, never a fixed bearing.
        $this->alternatives = array_values(array_filter($topology['graph']['facts'], fn ($fact) => in_array($fact['type'], ['position', 'between'], true)
            && ($fact['state'] ?? 'current') === 'current'
            && ($fact['space'] ?? $space) === $space && ($fact['layer'] ?? $layer) === $layer
            && isset($ids[$fact['subject']])
            && ($fact['object'] === null || isset($ids[$fact['object']]))
            && ($fact['second_object'] === null || isset($ids[$fact['second_object']]))));
        // A quoted approximate range may guide a proposed footprint. It
        // cannot establish membership or override a certain measurement.
        $this->suggestedExtents = [];
        foreach ($topology['graph']['facts'] as $claim) {
            if (in_array($claim['type'], ['min_land_percent', 'max_land_percent'], true)
                && ($claim['confidence'] ?? null) === 'uncertain' && ($claim['state'] ?? 'current') === 'current'
                && ($claim['space'] ?? $space) === $space && ($claim['layer'] ?? $layer) === $layer
                && isset($ids[$claim['subject']], $ids[$claim['object']])
                && $claim['subject'] !== $claim['object'] && $claim['number'] > 0 && $claim['number'] <= 100
                && str_contains($claim['quote'], '%')) {
                $this->suggestedExtents[$claim['subject']][] = $claim;
            }
        }

        return [$references, $facing];
    }

    private function solveChart(array &$realm, array $places, array $references, string $seed): array
    {
        $previous = $this->previousCharts[$realm['id']]['layout'] ?? [];
        $keys = $this->layoutSignatures($places, $references);
        $prior = [];
        foreach ($keys as $id => $key) {
            if (($previous[$id]['key'] ?? null) === $key) {
                $prior[$id] = $previous[$id]['point'];
            }
        }
        $layout = (new SpatialLayout)->solve($places, $this->facts, $seed.'-'.$realm['id'], $prior);
        foreach ($keys as $id => $key) {
            $realm['layout'][$id] = ['key' => $key, 'point' => $layout['points'][$id]];
        }
        $this->measuredSites = [];
        if (isset($layout['scale'])) {
            $realm['scale'] = $layout['scale'];
            foreach ($this->factsOf('distance_km') as $measurement) {
                $this->measuredSites[$measurement['subject']] = $this->measuredSites[$measurement['object']] = true;
            }
        }
        $this->at = $layout['points'];
        foreach ($layout['issues'] as $issue) {
            $this->report['issues'][] = $issue + ['names' => array_map($this->nameOf(...), $issue['entries'])];
        }

        return $layout['bays'];
    }

    private function alignToSurface(array $references): void
    {
        foreach ($references as $id => $anchors) {
            if ($this->at[$id]['stated']) {
                continue;
            }
            $origin = $this->at[$id];
            $centres = collect($anchors);
            $dx = ($centres->min('x') + $centres->max('x')) / 2 - $origin['x'];
            $dy = ($centres->min('y') + $centres->max('y')) / 2 - $origin['y'];
            // Move the full local hierarchy once, including settlements nested
            // inside regions of a layer aligned to an external reference.
            $branch = [$id => true];
            $queue = [$id];
            while ($queue) {
                foreach ($this->children(array_pop($queue)) as $child) {
                    if (! isset($branch[$child]) && isset($this->at[$child])) {
                        $branch[$child] = true;
                        $queue[] = $child;
                    }
                }
            }
            foreach ($branch as $child => $_) {
                $point = &$this->at[$child];
                $point['x'] = round(max(40, min(self::W - 40, $point['x'] + $dx)), 6);
                $point['y'] = round(max(40, min(self::H - 40, $point['y'] + $dy)), 6);
            }
            unset($point);
            // A group spanning several hosts needs a footprint covering their centres.
            if (count($anchors) > 1 && $this->hasGeography($id, 'archipelago', 'island_region')) {
                $centre = $this->at[$id];
                $extent = collect($anchors)->max(fn ($anchor) => hypot($anchor['x'] - $centre['x'], $anchor['y'] - $centre['y']));
                $available = min($centre['x'], self::W - $centre['x'], $centre['y'], self::H - $centre['y']) * 0.85;
                $this->at[$id]['r'] = max($centre['r'], min($available, $extent));
            }
            $this->at[$id]['stated'] = true;
        }
    }

    private function projectLand(array &$realm, array $places, string $layer, array $bays, array $relativePhrases): array
    {
        $land = [];
        // A joined boundary occupies physical space on both sides of the chart.
        // Reserve its coastline before placing independent island groups.
        foreach ($places as $id => $place) {
            if ($this->hasGeography($id, 'polar_continuity') && $this->projectPole($realm, $id, null)) {
                $land[] = $id;
                $this->reserveApproaches($id, $places);
            }
        }
        foreach ($places as $id => $place) {
            if (in_array($id, $land, true)) {
                continue;
            }
            if (in_array($place['kind'], ['region', 'territory'], true) && $this->hasGeography($id, 'island_region', 'archipelago')) {
                $this->places[$id]['kind'] = 'archipelago';
            }
            if (($place['kind'] === 'continent') && collect($this->factsOf('inside'))->contains(fn ($f) => ($f['relation'] ?? null) === 'part_of' && $f['subject'] === $id && $this->hasGeography($f['object'], 'polar_continuity'))) {
                $this->places[$id]['kind'] = 'region';
                $pole = collect($this->factsOf('inside'))->first(fn ($f) => $f['subject'] === $id && $this->hasGeography($f['object'], 'polar_continuity'))['object'];
                [$this->at[$id]['x'],$this->at[$id]['y']] = $this->seamSite($pole, $id);
                $this->at[$id]['stated'] = false;
                $this->report['unsupported'][] = $place['name'].' is part of a continuous polar landmass. Its exact shoreline is unresolved.';
            }
            $islandGroup = $this->parent[$id] ?? null;
            if ($this->hasGeography($id, 'island_base') && ! ($islandGroup && $this->hasGeography($islandGroup, 'archipelago')) && in_array($place['kind'], ['landmark', 'settlement', 'structure'], true)) {
                $this->places[$id]['kind'] = 'island';
                $this->at[$id]['r'] = max(110, $this->at[$id]['r']);
            }
            $edge = $this->declaredPolarEdge($place);
            if (($edge || $this->hasGeography($id, 'polar_extension', 'polar_continuity')) && $this->projectPole($realm, $id, $edge)) {
                $land[] = $id;

                continue;
            }
            if ($place['kind'] === 'continent' && ($layer === 'undersea' || ($layer === 'underground' && ($this->hasGeography($id, 'cavern') || preg_match('/\b(?:cavern|cave|chamber)\b/iu', $place['quote']))))) {
                $this->places[$id]['kind'] = 'region';
            }
            if (! in_array($this->places[$id]['kind'], self::LAND, true)) {
                continue;
            }
            if ($place['kind'] === 'island' && $this->hasGeography($id, 'dominant')) {
                $this->at[$id]['r'] *= 1.32;
            }
            $this->addLandmass($id);
            if ($place['kind'] === 'continent') {
                $this->landmasses[$this->slug($id)]['naturalRelief'] = true;
            }
            if ($place['kind'] === 'island') {
                $this->positionMobileIsland($id, $places, $land);
            }
            if ($this->isArchipelago($id)) {
                $this->applyGroupCounts($id);
                $this->shapeIslandChain($id, $relativePhrases);
            }
            $land[] = $id;
        }
        foreach ($bays as $island => $host) {
            $this->shelterIsland($island, $host);
        }
        if ($layer === 'surface') {
            $this->addContinentalRegions($land, []);
        }

        return $land;
    }

    private function chartSeaLinks(array &$realm, array $ids): void
    {
        foreach ($this->factsOf('connection') as $link) {
            if ($link['value'] !== 'sea_route' || ! isset($ids[$link['object']]) || $link['subject'] === $link['object']) {
                continue;
            }
            $this->routed[$link['record'].'|sea_route'] = true;
            $ends = [$this->slug($link['subject']), $this->slug($link['object'])];
            sort($ends);
            if (! in_array($ends, $realm['seaLinks'] ?? [], true)) {
                $realm['seaLinks'][] = $ends;
            }
        }
    }

    private function describeChart(array &$realm, array $places, array $land, array $references, array $topology, int $space, string $layer): void
    {
        foreach ($places as $id => $place) {
            if (! in_array($id, $land, true)) {
                $point = $this->at[$id];
                $water = in_array($place['kind'], self::WATER, true);
                if (! isset($this->entities[$this->slug($id)])) {
                    $realm['labels'][] = $this->label($id, $point['x'], $point['y'], $water ? 'region sea' : 'feature', $water ? 15 : 12, $water ? 85 : 70);
                    $this->entity($id, $realm['id']);
                }
            }
            $entity = &$this->entities[$this->slug($id)];
            $host = $this->parent[$id] ?? null;
            if (($places[$host]['kind'] ?? null) === 'settlement' && in_array($place['kind'], ['landmark', 'structure', 'region', 'district'], true)) {
                $side = $this->statedSide($id, $host);
                $entity['localSite'] = ['host' => $this->slug($host), 'bearing' => self::DIRECTIONS[$side ?? 'centre']];
                if ($side !== null) {
                    $entity['proposedNote'] .= ' Its side of the settlement is recorded. The separation is illustrative at this scale.';
                }
            }
            if (collect($realm['corridors'] ?? [])->contains('id', $this->slug($id))) {
                $entity['proposedNote'] .= ' The route visits the recorded regions. Its order and path are proposed for the charted snapshot.';
            }
            $entity['type'] = Str::headline($place['settlement'] ?? $place['kind']);
            $entity['position'] = array_map(fn ($coordinate) => is_float($coordinate) ? round($coordinate, 6) : $coordinate, $this->at[$id]);
            if ($layer === 'sky' && isset($references[$id]) && $this->hasGeography($id, 'ascending', 'sea_landing')
                && ($this->hasGeography($id, 'sea_landing') || collect($topology['current'])->contains(fn ($fact) => ($fact['subject'] === $id || $fact['object'] === $id)
                    && preg_match('/\b(?:landing|descent|descends?|touch(?:es)? down)\b/iu', $fact['quote'])))) {
                $realm['landings'][] = ['key' => $this->slug($id), 'at' => $entity['position']];
                $entity['proposedNote'] .= ' The surface overlay marks a possible landing in a different state of this place.';
            }
            $entity['proposedNote'] .= ' '.$realm['name'].' ('.$topology['graph']['membershipSources'][$id][$space].').';
            $claims = $topology['evidence']->get($id, collect());
            $entity['facts'] = $claims->flatMap(fn ($f) => collect([$f, ...($f['sources'] ?? [])])->map(fn ($source) => $source['record'].' · '.$source['quote']))->prepend($place['record'].' · '.$place['quote'])->unique()->values()->all();
            if ($layer === 'surface' && ! isset($place['layer']) && $claims->contains(fn ($claim) => $claim['type'] === 'below' && ($claim['state'] ?? 'current') === 'current')) {
                $entity['proposedNote'] .= ' The marker shows the horizontal location only. The records place this feature below another, but the surrounding environment is unresolved.';
                $entity['status'] = 'illustrative';
                $this->report['unsupported'][] = $place['name'].' · depth unresolved. The marker is projected onto the host chart.';
            }
            $motion = $place['motion'] ?? $claims->firstWhere('type', 'movement')['value'] ?? null;
            if (! $motion && $this->hasGeography($id, 'mobile')) {
                $motion = 'mobile';
            }
            if ($motion && ! in_array(mb_strtolower($motion), ['fixed', 'stable', 'stationary'], true)) {
                $mass = $this->landmasses[$this->slug($id)] ?? [];
                $animated = ($mass['behaviour'] ?? 'fixed') !== 'fixed' || collect($mass['members'] ?? [])->contains(fn ($member) => ($member['behaviour'] ?? 'fixed') !== 'fixed');
                $entity['proposedNote'] .= $animated
                    ? ' Movement is illustrative. Timing and intermediate positions are proposed.'
                    : ' Representative snapshot only. Movement: '.$motion.'.';
                $entity['status'] = 'illustrative';
                if (! $animated) {
                    $this->report['unsupported'][] = $place['name'].' moves ('.$motion.'). One possible position is shown.';
                }
            }
            if (collect($realm['chartAreas'] ?? [])->contains('id', $this->slug($id))) {
                $entity['proposedNote'] .= ' Survey lines and shading illustrate the feature. Their exact extent is proposed.';
            }
            if (! $land && empty($realm['chartAreas']) && empty($realm['seabed']) && empty($realm['substrate'])) {
                $entity['proposedNote'] .= ' This layer shows locations only. Its physical extent is unspecified.';
            }
            unset($entity);
        }
    }

    /** Give divisions of one connected mainland room for their own inland seas
     * and settlements. The denominator is the sum of its stated component shares. */
    private function placeContinentalParts(array $places, array $land): void
    {
        $shares = [];
        foreach ($this->factsOf('min_land_percent') as $fact) {
            if ($fact['subject'] !== $fact['object'] && $fact['number'] > 0) {
                $shares[$fact['object']][$fact['subject']] = $fact['number'];
            }
        }
        foreach ($land as $host) {
            $parts = array_filter($shares[$host] ?? [], fn ($id) => ($places[$id]['kind'] ?? null) === 'region'
                && $places[$id]['nature'] === 'physical' && ($this->parent[$id] ?? null) === $host
                && collect($this->factsOf('inside'))->contains(fn ($claim) => ($claim['relation'] ?? null) === 'part_of' && $claim['subject'] === $id && $claim['object'] === $host), ARRAY_FILTER_USE_KEY);
            if (count($parts) < 2) {
                continue;
            }
            $centre = $this->at[$host];
            $mass = &$this->landmasses[$this->slug($host)];
            foreach ($parts as $id => $percent) {
                $mass['partShares'][$this->slug($id)] = $percent / array_sum($parts);
                $radius = $centre['r'] * sqrt($mass['partShares'][$this->slug($id)]);
                $side = $this->statedSide($id, $host);
                if (! $side || $side === 'centre') {
                    $side = $this->relativeSide($id) ?? 'centre';
                }
                [$dx, $dy] = self::DIRECTIONS[$side];
                $shift = 1.32 * ($centre['r'] - $radius);
                $x = round($centre['x'] + $dx * $shift, 1);
                $y = round($centre['y'] + $dy * $shift, 1);
                $this->at[$id] = ['x' => $x, 'y' => $y, 'r' => round($radius, 1), 'stated' => $side !== 'centre'];
                $mass['terrainRegions'][] = ['offset' => [$x - $centre['x'], $y - $centre['y']], 'rx' => round($radius * 0.95, 1), 'ry' => round($radius * 0.8, 1), 'neck' => round($radius * 0.3, 1)];
                $mass['labels'][] = $this->label($id, $x, $y - 0.44 * $radius, 'region', 16, 92);
                $this->entity($id, $mass['realm']);
            }
            unset($mass);
        }
    }

    /** A corridor visits several regions. Each bearing locates one leg of
     * the route, so it must not constrain the centre of the whole corridor. */
    private function chartSkyCorridors(array &$realm, array $ids): void
    {
        $stops = [];
        foreach ($this->factsOf('direction_in') as $claim) {
            $id = $claim['subject'];
            $host = $claim['object'];
            if ($id !== $host && isset($ids[$host]) && $this->hasGeography($id, 'corridor')) {
                $stops[$id][$host][$claim['value']] = $claim;
            }
        }
        foreach ($stops as $id => $hosts) {
            if (count($hosts) < 2) {
                continue;
            }
            $route = $this->slug($id);
            $waypoints = [];
            foreach ($hosts as $host => $bearings) {
                foreach ($bearings as $direction => $claim) {
                    $key = $this->slug($host);
                    $waypoints[] = ['host' => $key, 'signs' => self::DIRECTIONS[$direction]];
                    $this->checks[] = [
                        'id' => $route.'-via-'.$key.'-'.$direction, 'type' => 'corridorStop',
                        'subject' => $route, 'of' => $key, 'signs' => self::DIRECTIONS[$direction],
                        'rule' => $claim['record'], 'label' => $this->nameOf($id).' · '.$claim['quote'],
                    ];
                }
            }
            $realm['corridors'][] = ['id' => $route, 'stops' => $waypoints];
            $this->facts = array_values(array_filter($this->facts, fn ($fact) => $fact['type'] !== 'direction_in'
                || $fact['subject'] !== $id || ! isset($hosts[$fact['object']])));
            $this->factIndex = null;
        }
    }

    private function chartRoads(array &$realm, array $places): void
    {
        $routes = [];
        foreach ($this->factsOf('connection') as $link) {
            if ($link['value'] !== 'road' || ! isset($places[$link['object']])) {
                continue;
            }
            $route = (int) str_replace('entry:', '', $link['record']);
            $a = $link['subject'];
            $b = $link['object'];
            if (($places[$route]['kind'] ?? null) === 'route' && in_array($route, [$a, $b], true)) {
                $routes[$route][$a === $route ? $b : $a] = true;
            } elseif ($a !== $b && ! in_array($places[$a]['kind'], [...self::LAND, ...self::WATER], true)
                && ! in_array($places[$b]['kind'], [...self::LAND, ...self::WATER], true)) {
                $realm['roads'][] = ['ends' => [$this->slug($a), $this->slug($b)]];
                $this->routed[$link['record'].'|road'] = true;
            }
        }
        foreach ($routes as $route => $ends) {
            if (count($ends) !== 2) {
                continue;
            }
            [$a, $b] = array_keys($ends);
            foreach (['x', 'y'] as $axis) {
                $this->at[$route][$axis] = ($this->at[$a][$axis] + $this->at[$b][$axis]) / 2;
            }
            $realm['roads'][] = ['id' => $this->slug($route), 'ends' => [$this->slug($a), $this->slug($b)]];
            $this->routed['entry:'.$route.'|road'] = true;
        }
    }

    /** A name or a second citation does not move a site. A changed physical
     * dependency invalidates its descendants, without releasing unrelated anchors. */
    private function layoutSignatures(array $places, array $references): array
    {
        $claims = [];
        foreach ($this->facts as $fact) {
            $claims[$fact['subject']][] = implode('|', [$fact['type'], $fact['relation'] ?? '', $fact['object'], $fact['second_object'], $fact['number'], $fact['value']]);
        }
        $keys = [];
        foreach ($places as $id => $place) {
            $group = array_unique($claims[$id] ?? []);
            sort($group);
            $keys[$id] = hash('sha256', json_encode([$place['kind'], $place['nature'], $place['settlement'], $place['motion'] ?? null, $group, $references[$id] ?? []], JSON_THROW_ON_ERROR));
        }
        $signatures = [];
        foreach ($keys as $id => $key) {
            $seen = [$id => true];
            $host = $this->parent[$id] ?? null;
            while (isset($keys[$host]) && ! isset($seen[$host])) {
                $key .= $keys[$host];
                $seen[$host] = true;
                $host = $this->parent[$host] ?? null;
            }
            $signatures[$id] = hash('sha256', $key);
        }

        return $signatures;
    }

    /** Lower interiors after their hosts, including any adjustments made during terrain generation. */
    private function placeProjectedInteriors(array $places, array $land, array $facing): void
    {
        $intervals = array_flip(array_column($this->factsOf('between'), 'subject'));
        $pending = array_diff_key($places, array_flip($land));
        $pending = array_diff_key($pending, $intervals) + array_intersect_key($pending, $intervals);
        while ($pending) {
            $before = count($pending);
            foreach ($pending as $id => $place) {
                $host = $this->parent[$id] ?? null;
                if (isset($pending[$host])) {
                    continue;
                }
                unset($pending[$id]);
                if (isset($this->entities[$this->slug($id)]) || ! isset($places[$host])) {
                    continue;
                }
                $definition = $this->landmasses[$this->slug($host)] ?? [];
                $role = $definition['role'] ?? null;
                $mainland = $this->hostLandmass($host);
                if ($mainland && in_array($this->landmasses[$mainland]['role'], ['island', 'continent'], true)
                    && in_array($place['kind'], ['settlement', 'lake', 'sea', ...self::AREA_KINDS], true)
                    && ! in_array($places[$host]['kind'], ['settlement', 'island', 'lake', 'sea'], true)) {
                    $this->placeInside($id, $host);

                    continue;
                }
                // A town inside a mountain range still stands on the host
                // continent. Use the normal land snap and settlement checks.
                if ($place['kind'] === 'settlement' && in_array($places[$host]['kind'], self::AREA_KINDS, true)) {
                    $mainland = $this->hostLandmass($host);
                    if ($mainland && ($this->landmasses[$mainland]['role'] ?? null) === 'continent') {
                        $this->placeInside($id, $host);

                        continue;
                    }
                }
                if (! in_array($place['kind'], ['landmark', 'settlement', 'structure'], true)) {
                    continue;
                }
                $parent = $this->at[$host];
                if (in_array($place['kind'], ['landmark', 'structure'], true) && $places[$host]['kind'] === 'settlement') {
                    $mainland = $this->hostLandmass($host);
                    if ($mainland && collect($this->landmasses[$mainland]['settlements'] ?? [])->contains('id', $this->slug($host))) {
                        $this->addLandmarkOf($id, $host, $this->landmasses[$mainland]);
                        $this->at[$id]['x'] = $parent['x'];
                        $this->at[$id]['y'] = $parent['y'];
                        $this->entity($id, $this->projection);

                        continue;
                    }
                }
                $site = match (true) {
                    $places[$host]['kind'] === 'settlement' && in_array($place['kind'], ['landmark', 'structure'], true) => [$parent['x'], $parent['y']],
                    $role === 'archipelago-nation' => $this->islandLocation($id, $host, $definition['members'], $facing[$id] ?? null),
                    $role === 'seam-continent' => $this->seamSite($host, $id),
                    $places[$host]['kind'] === 'lake',
                    ($places[$host]['kind'] === 'continent' && $role === null) => [$parent['x'], $parent['y']],
                    default => null,
                };
                if ($site) {
                    [$this->at[$id]['x'], $this->at[$id]['y']] = $site;
                }
            }
            if (count($pending) === $before) {
                break;
            }
        }
    }

    private function islandLocation(int $id, int $host, array $members, ?array $facing): ?array
    {
        $fixed = collect($members)->where('layout.type', 'point');
        $harbour = $fixed->firstWhere('harbour', $this->slug($id));
        if ($harbour) {
            return $harbour['layout']['at'];
        }
        if ($fixed->isEmpty()) {
            return null;
        }
        if ($facing && $facing[0] === $host) {
            $reference = $this->at[$facing[1]] ?? null;
            if ($reference) {
                $nearest = $fixed->sortBy(fn ($part) => hypot($part['layout']['at'][0] - $reference['x'], $part['layout']['at'][1] - $reference['y']))->first();

                return $nearest['layout']['at'];
            }
            $this->report['unsupported'][] = $this->nameOf($id).' · this chart has no local reference for “'.$facing[2].'”.';
        }
        $directions = collect($this->factsOf('direction_in'))->where('subject', $id)->where('object', $host);
        if ($directions->isNotEmpty()) {
            $centre = $this->at[$host];
            $consistent = $fixed->filter(function ($part) use ($directions, $centre) {
                [$x, $y] = $part['layout']['at'];

                return $directions->every(function ($bearing) use ($centre, $x, $y) {
                    [$dx, $dy] = self::DIRECTIONS[$bearing['value']];

                    return (! $dx || ($x - $centre['x']) * $dx > 0) && (! $dy || ($y - $centre['y']) * $dy > 0);
                });
            });
            if ($consistent->isNotEmpty()) {
                $fixed = $consistent;
            }
        }
        $major = $fixed->where('size', $fixed->max('size'));
        $nearest = $major->sortBy(fn ($part) => hypot($part['layout']['at'][0] - $this->at[$id]['x'], $part['layout']['at'][1] - $this->at[$id]['y']))->first();

        return $nearest['layout']['at'];
    }

    /** Both edges are the same physical feature. Neither is a single point bearing. */
    private function resolvePolarExtents(): void
    {
        $seams = collect($this->facts)->where('type', 'geography')->where('value', 'polar_continuity')->pluck('subject')->flip();
        if ($seams->isEmpty()) {
            return;
        }
        $local = [];
        foreach ($this->facts as $fact) {
            if (isset($seams[$fact['subject']]) && $fact['type'] === 'direction_in' && in_array($fact['value'], ['north', 'south'], true)) {
                continue;
            }
            if (isset($seams[$fact['object']]) && in_array($fact['type'], ['direction_in', 'direction_from', 'between'], true)) {
                $this->report['unsupported'][] = $this->nameOf($fact['subject']).' needs a specific approach to the joined edges. “'.$fact['quote'].'” ('.$fact['record'].').';

                continue;
            }
            $local[] = $fact;
        }
        $this->facts = $local;
    }

    /** A mobile place with explicitly distinct positions needs one snapshot.
     * Keep every alternative in the graph and inspector, including unused bearings.
     */
    private function selectSnapshot(): void
    {
        $alternatives = [];
        foreach (collect($this->facts)->groupBy('subject') as $id => $claims) {
            $positions = $claims->where('type', 'position')->pluck('value')->unique();
            $mobile = $claims->contains(fn ($claim) => $claim['type'] === 'geography' && $claim['value'] === 'mobile');
            if ($positions->count() < 2 && ! $mobile) {
                continue;
            }
            $groups = [];
            foreach ($claims as $fact) {
                if (! in_array($fact['type'], ['between', 'direction_from', 'distance_from', 'direction_in'], true)) {
                    continue;
                }
                $key = $positions->first(fn ($phrase) => str_contains($fact['quote'], $phrase));
                // Older accepted readings may name a position only in their source.
                if (! $key && preg_match('/\b([\p{L}-]+) (?:position|location|phase)\b/iu', $fact['quote'], $match)) {
                    $key = mb_strtolower($match[0]);
                }
                if ($key) {
                    $groups[$key][] = $fact;
                }
            }
            if (count($groups) < 2) {
                continue;
            }
            ksort($groups);
            $chosen = array_key_first($groups);
            $this->report['unsupported'][] = $this->nameOf($id).' has alternative locations. Showing “'.$chosen.'” only.';
            unset($groups[$chosen]);
            foreach ($groups as $group) {
                foreach ($group as $fact) {
                    $alternatives[] = $fact;
                }
            }
        }
        if ($alternatives) {
            $this->facts = array_values(array_filter($this->facts, fn ($fact) => ! in_array($fact, $alternatives, true)));
        }
    }

    /** Only a direct polar classification of the region itself can supply a missing edge.
     * A relative reference to a pole, a place name or an incidental mention cannot.
     */
    private function declaredPolarEdge(array $place): ?string
    {
        if ($place['kind'] !== 'region' || $place['nature'] !== 'physical' || empty($place['quotes'])) {
            return null;
        }
        $edges = [];
        foreach ($place['quotes'] as $quote) {
            if (preg_match('/^(?:(?:[\p{L} -]+[’\x27]s|the|a)\s+)?(north|south)(?:ern)?\s+(?:pole|polar\s+(?:zone|region|cap|band))(?=[,.!;]|$)/iu', trim($quote), $match)) {
                $edges[strtolower($match[1])] = true;
            }
        }

        return count($edges) === 1 ? array_key_first($edges) : null;
    }

    private function seamSite(int $host, int $id): array
    {
        $def = $this->landmasses[$this->slug($host)] ?? null;
        $anchor = $def['anchor'] ?? null;
        if (! isset($def['inlets'])) {
            return [$this->at[$host]['x'], 62];
        }
        $count = $def['inlets']['count'];
        $bank = crc32('bank-'.$id) % ($count + 1);
        $x = $anchor['x'] + $anchor['halfSpanX'] * (2 * $bank / $count - 1);
        $y = $anchor['depth'] * 0.42;

        return [$x, $def['inlets']['edge'] === 'north' ? $y : self::H - $y];
    }

    private function reserveApproaches(int $pole, array $places): void
    {
        $def = $this->landmasses[$this->slug($pole)];
        if (! isset($def['inlets'])) {
            return;
        }
        $anchor = $def['anchor'];
        $bounds = [];
        foreach ($places as $id => $place) {
            if (! in_array($place['kind'], ['island', 'archipelago'], true) && ! $this->hasGeography($id, 'island_region', 'archipelago')) {
                continue;
            }
            $point = $this->at[$id];
            if (abs($point['x'] - $anchor['x']) > $anchor['halfSpanX'] + $point['r'] + $anchor['depth'] * 0.4) {
                continue;
            }
            $reach = $place['kind'] === 'island' ? 0.72 : 0.94;
            $north = $def['inlets']['edge'] === 'north';
            $margin = $point['r'] * $reach;
            $near = min(self::H * 0.44, $anchor['depth'] * 1.24 + $margin);
            $far = min(self::H * 0.44, $anchor['depth'] * 0.98 + $margin);
            $this->at[$id]['y'] = max($north ? $near : $far, min(self::H - ($north ? $far : $near), $point['y']));
            $bounds[$id] = [$north ? $near : $far, self::H - ($north ? $far : $near)];
        }
        // Recheck the available channel after clipping to the polar coast.
        // Only move separate island groups, and only along a stated bearing.
        foreach ($this->factsOf('direction_from') as $bearing) {
            $id = $bearing['subject'];
            $other = $bearing['object'];
            if (! isset($bounds[$id], $bounds[$other]) || ! in_array($bearing['value'], ['north', 'south'], true)
                || $places[$id]['kind'] === 'island' || $places[$other]['kind'] === 'island') {
                continue;
            }
            if (collect($this->facts)->contains(fn ($f) => in_array($f['type'], ['overlaps', 'adjacent_to', 'inside', 'distance_from'], true)
                && in_array($f['subject'], [$id, $other], true) && in_array($f['object'], [$id, $other], true))) {
                continue;
            }
            $a = $this->at[$id];
            $b = $this->at[$other];
            $width = abs($a['x'] - $b['x']);
            $clearance = 1.18 * ($a['r'] + $b['r']);
            if ($width >= $clearance || hypot($width, $a['y'] - $b['y']) >= $clearance) {
                continue;
            }
            $dy = sqrt($clearance ** 2 - $width ** 2);
            $target = $b['y'] + ($bearing['value'] === 'south' ? $dy : -$dy);
            $this->at[$id]['y'] = round(max($bounds[$id][0], min($bounds[$id][1], $target)), 2);
        }
    }

    private function polarInlets(int $id): ?array
    {
        $counts = collect($this->factsOf('inlet_count'))->where('subject', $id)->pluck('number')->unique();
        if ($counts->isEmpty()) {
            return null;
        }
        $north = $this->hasGeography($id, 'north_coast');
        $south = $this->hasGeography($id, 'south_coast');
        if ($north === $south || $counts->count() !== 1) {
            $this->report['unsupported'][] = $this->nameOf($id).' needs an unambiguous count and approach for the coastal inlets.';

            return null;
        }
        if ($counts->first() < 1 || $counts->first() > self::W / 32) {
            $this->report['unsupported'][] = $this->nameOf($id).' has an inlet count outside the resolution of this chart.';

            return null;
        }

        return ['count' => (int) $counts->first(), 'edge' => $north ? 'north' : 'south', 'narrow' => $this->hasGeography($id, 'narrow_mouth'), 'enclosed' => $this->hasGeography($id, 'enclosed_basin'), 'ridges' => $this->hasGeography($id, 'coastal_ridges')];
    }

    private function projectPole(array &$realm, int $id, ?string $declaredEdge): bool
    {
        $place = $this->places[$id];
        if ($place['nature'] !== 'physical') {
            return false;
        }
        $slug = $this->slug($id);
        $point = $this->at[$id];
        $edge = $this->worldDirection($id);
        if ($declaredEdge && $edge && $edge !== $declaredEdge) {
            $this->report['issues'][] = ['type' => 'contradiction', 'entries' => [$id], 'names' => [$place['name']], 'detail' => 'The extracted bearing differs from the region description. “'.$place['quote'].'” ('.$place['record'].').'];

            return false;
        }
        $edge ??= $declaredEdge;
        $style = ['id' => $slug, 'realm' => $realm['id'], 'required' => true, 'climate' => ['rules' => $this->climateOf($id)]];
        $continuous = $this->hasGeography($id, 'polar_continuity');
        if ($continuous) {
            $realm['wrap'] = 'y';
            $halfSpan = $point['r'] * 1.5;
            $depth = $point['r'] * 0.65;
            if ($inlets = $this->polarInlets($id)) {
                $style['inlets'] = $inlets;
                $halfSpan = min(self::W * 0.365, max($halfSpan, self::W * 0.055 * $inlets['count']));
                $depth = min(self::H * 0.204, max($depth, $halfSpan * ($this->hasGeography($id, 'elongated_inlets') ? 0.5 : 0.32)));
                $margin = $halfSpan + $depth * 0.65;
                $point['x'] = max($margin, min(self::W - $margin, $point['x']));
                $this->at[$id]['x'] = $point['x'];
                $this->at[$id]['y'] = 0;
                $this->checks[] = ['type' => 'inletChannels', 'landmass' => $slug, 'label' => $place['name'].' · separate entrances to the sea', 'rule' => $this->ruleOf([$id]), 'id' => 'channels-'.$slug];
            }
            $this->landmasses[$slug] = $style + ['role' => 'seam-continent', 'anchor' => ['x' => $point['x'], 'halfSpanX' => $halfSpan, 'depth' => round($depth, 6)],
                'labels' => [$this->label($id, $point['x'], $inlets ? self::H - $depth * 0.44 : 80, 'continent', 15, 90)]];
            $this->checks[] = ['type' => 'centredOn', 'landmass' => $slug, 'label' => $place['name'].' continues across the polar seam', 'rule' => $this->ruleOf([$id]), 'id' => 'seam-'.$slug];
            $this->entity($id, $realm['id']);

            return true;
        }
        if (in_array($edge, ['north', 'south'], true) && $place['kind'] === 'region' && collect($this->factsOf('terrain'))->contains('subject', $id)) {
            $depth = max(40, min(110, $point['r'] * 0.66));
            $y = $edge === 'north' ? 105 : self::H - 105;
            $terrain = collect($this->factsOf('terrain'))->where('subject', $id)->pluck('value');
            $dominant = $terrain->map(fn ($value) => $this->biomeOfTerrain($value))->filter()->first();
            if ($dominant) {
                $style['climate']['rules'] = [['biome' => $dominant, 'when' => ['noise' => ['scale' => 110, 'oct' => 2, 'gt' => -0.25]]], ...$style['climate']['rules']];
            }
            $this->at[$id]['y'] = $y;
            $this->landmasses[$slug] = $style + ['role' => 'polar-band', 'edge' => $edge, 'anchor' => ['depth' => round($depth, 6)],
                'polar' => ['warp' => 12, 'wobble' => 10, 'amp' => 7, 'scale' => 30],
                'elevation' => ['base' => 0.08, 'variation' => 0.16, 'scale' => 125, 'oct' => 3, 'fade' => 35],
                'labels' => [$this->label($id, $point['x'], $y, 'region', 13, 83)]];
            $this->report['unsupported'][] = $place['name'].' is shown as a polar band. Its coastline and width are proposed.';
        } else {
            $this->report['unsupported'][] = $place['name'].' has polar extent without a resolved edge or continuity in the reading. Its footprint is approximate.';

            return false;
        }
        $this->entity($id, $realm['id']);

        return true;
    }

    private function shelterIsland(int $island, int $host): void
    {
        $isle = $this->slug($island);
        $shore = $this->slug($host);
        if (($this->landmasses[$isle]['role'] ?? null) !== 'island' || ($this->landmasses[$shore]['role'] ?? null) !== 'continent') {
            $this->report['unsupported'][] = $this->nameOf($island).' needs a mainland coastline to form its sheltered approach.';

            return;
        }
        $anchor = $this->landmasses[$isle]['anchor'];
        $parent = &$this->landmasses[$shore];
        $distance = hypot($anchor['x'] - $parent['anchor']['x'], $anchor['y'] - $parent['anchor']['y']);
        if ($distance < $anchor['r'] * 2.8 + $this->at[$host]['r'] * 0.2) {
            $this->report['unsupported'][] = $this->nameOf($island).' has too little room for a continuous passage at the resolved scale.';

            return;
        }
        $parent['bays'][] = $isle;
        $this->landmasses[$isle]['labels'][0]['at']['y'] = $anchor['y'];
        $label = &$parent['labels'][0]['at'];
        if (hypot($label['x'] - $anchor['x'], $label['y'] - $anchor['y']) < 3.5 * $anchor['r']) {
            $label['x'] = $parent['anchor']['x'];
            $label['y'] = $parent['anchor']['y'];
        }
        $this->entities[$isle]['proposedNote'] .= ' The island lies offshore within the mainland coast. The direction and width of its open passage are proposed.';
        $this->checks[] = ['type' => 'shelteredIsland', 'id' => 'shelter-'.$isle, 'landmass' => $shore, 'island' => $isle, 'rule' => $this->ruleOf([$island, $host]), 'label' => $this->nameOf($island).' has open water on all sides and shelter from '.$this->nameOf($host)];
    }

    /** Resolve bearings again after continental parts and island groups have
     * moved. Only unpainted regions and external waters can still move here. */
    private function alignChartSites(array $places, array $land): void
    {
        $bearings = [];
        foreach ($this->facts as $fact) {
            $id = $fact['subject'];
            $host = $fact['object'];
            if (! in_array($fact['type'], ['direction_in', 'direction_from'], true)
                || ! isset($this->at[$host], $places[$id]) || isset($this->entities[$this->slug($id)])
                || ! in_array($places[$id]['kind'], ['region', 'sea'], true)
                || in_array($id, $land, true) || isset($this->measuredSites[$id])) {
                continue;
            }
            $bearings[$id][$host][$fact['value']] = true;
        }
        foreach ($bearings as $id => $hosts) {
            $point = $this->at[$id];
            $low = ['x' => 20, 'y' => 20];
            $high = ['x' => self::W - 20, 'y' => self::H - 20];
            foreach ($hosts as $host => $sides) {
                $reference = $this->at[$host];
                foreach (array_keys($sides) as $side) {
                    foreach (['x', 'y'] as $index => $axis) {
                        $sign = self::DIRECTIONS[$side][$index];
                        $gap = max(8, min(80, $reference['r'] * 0.38));
                        if ($sign > 0) {
                            $low[$axis] = max($low[$axis], $reference[$axis] + $gap);
                        }
                        if ($sign < 0) {
                            $high[$axis] = min($high[$axis], $reference[$axis] - $gap);
                        }
                    }
                }
            }
            foreach (['x', 'y'] as $axis) {
                if ($low[$axis] <= $high[$axis]) {
                    $this->at[$id][$axis] = max($low[$axis], min($high[$axis], $point[$axis]));
                }
            }
        }
    }

    private function addProjectionChecks(array $ids, array $land): void
    {
        foreach ($this->facts as $fact) {
            $id = $fact['subject'];
            $other = $fact['object'];
            $second = $fact['second_object'];
            if (! in_array($fact['type'], ['direction_from', 'direction_in', 'between', 'larger_than'], true)
                || ($other !== null && ! isset($ids[$other])) || ($second !== null && ! isset($ids[$second]))) {
                continue;
            }
            $key = $this->slug($id).'-'.$fact['type'].'-'.$other.'-'.$second.'-'.$fact['value'];
            $check = ['id' => $key, 'type' => 'projection', 'realm' => $this->projection, 'subject' => $this->slug($id), 'rule' => $fact['record'], 'label' => $this->nameOf($id).' · '.$fact['quote']];
            if ($fact['type'] === 'larger_than') {
                if (in_array($id, $land, true) && in_array($other, $land, true) && ! $this->isArchipelago($id) && ! $this->isArchipelago($other)) {
                    $this->checks[] = [...$check, 'type' => 'larger', 'than' => [$this->slug($other)], 'factor' => 1.0];
                }

                continue;
            }
            if ($fact['type'] === 'between' && $this->isArchipelago($id)
                && ($this->landmasses[$this->slug($other)]['role'] ?? null) === 'continent'
                && ($this->landmasses[$this->slug($second)]['role'] ?? null) === 'continent') {
                $check['channel'] = true;
            }
            $this->checks[] = $check + ['of' => $other ? $this->slug($other) : null, 'second' => $second ? $this->slug($second) : null, 'signs' => self::DIRECTIONS[$fact['value']] ?? null];
        }
    }

    private function chartEnvironment(array &$realm, array $places, array $claims, int $space, string $layer, array $land): void
    {
        $background = collect($claims)->where('subject', $space)->where('type', 'geography')->pluck('value');
        $medium = $this->places[$space]['kind'] ?? null;
        if ($layer === 'underground') {
            $realm['substrate'] = 'rock';
        }
        if ($layer === 'undersea' || ($layer === 'surface' && $medium === 'ocean')) {
            $realm['oceanic'] = $medium === 'ocean';
            $realm['seabed'] = $layer === 'surface' ? 'shelf' : 'floor';
            $this->report['unsupported'][] = $realm['name'].' uses illustrative ocean relief. Depths and routes are unverified.';
        }
        if ($layer === 'surface' && $background->contains('scattered_islands')) {
            $this->scatterOpenWater($realm, $land, $claims, $space);
        }
        if ($medium === 'ocean' && in_array($layer, ['surface', 'undersea'], true) && $background->contains('ocean_current')) {
            $realm['chartAreas'][] = ['id' => $realm['id'], 'kind' => 'ocean', 'style' => 'current',
                'x' => self::W / 2, 'y' => self::H / 2, 'rx' => self::W * 0.49, 'ry' => self::H * 0.4];
        }
        foreach ($places as $id => $place) {
            if (in_array($id, $land, true)) {
                if ($this->hasGeography($id, 'closed_route') && $this->isArchipelago($id) && empty($this->landmasses[$this->slug($id)]['members'][0]['orbit'])) {
                    $point = $this->at[$id];
                    $realm['chartAreas'][] = ['id' => $this->slug($id), 'kind' => $place['kind'], 'style' => 'orbit',
                        'x' => $point['x'], 'y' => $point['y'], 'rx' => round(min($point['x'], self::W - $point['x']) * 0.69, 6), 'ry' => round(min($point['y'], self::H - $point['y']) * 0.62, 6)];
                }

                continue;
            }
            $kind = $place['kind'];
            if ($layer === 'surface' && isset($this->entities[$this->slug($id)]) && in_array($kind, ['sea', 'forest', 'mountain_range'], true)) {
                // The host climate field already clips these regions against dry land and inland water.
                continue;
            }
            $style = match (true) {
                $layer === 'underground' && collect($claims)->contains(fn ($claim) => $claim['subject'] === $id
                    && $claim['type'] === 'embedded_in' && ($claim['space'] ?? $space) === $space) => 'range',
                $this->hasGeography($id, 'ocean_current') => 'current',
                $kind === 'lake' && $this->factValue($id, 'terrain') === 'swamp' => 'wetland',
                $kind === 'sea' && collect($this->factsOf('crosses'))->contains('subject', $id) => 'current',
                $this->hasGeography($id, 'basin') => 'basin',
                $kind === 'continent' && $layer === 'undersea' => 'range',
                $this->hasGeography($id, 'reef') => 'reef',
                $this->hasGeography($id, 'cavern') => 'cavern',
                $kind === 'sea' && $layer === 'undersea' => 'basin',
                $kind === 'sea', $kind === 'bay' => 'sea',
                $kind === 'forest' => 'forest',
                $kind === 'mountain_range' && in_array($this->factValue($id, 'climate'), ['cold', 'polar'], true) && isset($this->parent[$id]) => null,
                $kind === 'mountain_range' => 'range',
                default => null,
            };
            if (! $style) {
                continue;
            }
            $point = $this->at[$id];
            $extent = match (true) {
                $style === 'wetland' => $point['r'] * 0.48,
                $kind === 'ocean' => 0.42 * self::W,
                $this->hasGeography($id, 'extensive') => 0.2 * self::W,
                $kind === 'sea' && ! in_array($this->parent[$id] ?? null, $land, true) => 0.16 * self::W,
                $kind === 'forest' && $medium === 'ocean' => 0.105 * self::W,
                $medium === 'ocean' && $layer === 'undersea' => 0.115 * self::W,
                default => $point['r'] * 1.4,
            };
            $realm['chartAreas'][] = ['id' => $this->slug($id), 'kind' => $kind, 'style' => $style,
                'x' => $point['x'], 'y' => $point['y'], 'rx' => round($extent), 'ry' => round($extent * 0.62)];
        }
    }
}
