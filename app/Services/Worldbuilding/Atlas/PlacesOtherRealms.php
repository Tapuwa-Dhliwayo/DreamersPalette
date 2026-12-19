<?php

namespace App\Services\Worldbuilding\Atlas;

trait PlacesOtherRealms
{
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
                    default => max(60.0, min(142.0, ($over === null ? 150 : ($this->at[$over]['r'] ?? 150)) * 0.8)),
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
            $network['members'] = array_values(array_unique(array_merge(...array_values($network['edges']))));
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
}
