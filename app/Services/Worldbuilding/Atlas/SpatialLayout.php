<?php

namespace App\Services\Worldbuilding\Atlas;

use App\Services\Worldbuilding\AtlasCompiler;

/** One local chart. Zero is its fixed origin, outside the entry id space. */
final class SpatialLayout
{
    private const AXIS_SIGNS = [
        'north' => [0, -1], 'northeast' => [1, -1], 'east' => [1, 0], 'southeast' => [1, 1],
        'south' => [0, 1], 'southwest' => [-1, 1], 'west' => [-1, 0], 'northwest' => [-1, -1], 'centre' => [0, 0],
    ];

    /** @param array<int, array{x:float,y:float,r:float}> $prior Unchanged places in this projection. */
    public function solve(array $places, array $facts, string $seed, array $prior = []): array
    {
        ksort($places);
        $issues = [];
        $prior = array_filter(array_intersect_key($prior, $places), static fn ($point) => isset($point['x'], $point['y'], $point['r'])
            && is_numeric($point['x']) && is_numeric($point['y']) && is_numeric($point['r'])
            && $point['x'] >= 0 && $point['x'] <= AtlasCompiler::W && $point['y'] >= 0 && $point['y'] <= AtlasCompiler::H
            && $point['r'] > 0 && is_finite((float) $point['r']));
        $positions = [0 => [0., 0.]];
        $radius = [0 => AtlasCompiler::H / 2];
        foreach ($places as $id => $place) {
            $angle = crc32("$seed:$id") * 2 * M_PI / 4294967296;
            $spread = sqrt(crc32("$id:$seed") / 4294967296);
            $positions[$id] = [cos($angle) * 630 * $spread, sin($angle) * 320 * $spread];
            $radius[$id] = match ($place['kind']) {
                'world', 'plane', 'ocean', 'supercontinent', 'planet' => 300.,
                'continent', 'star' => 148.,
                'region', 'territory', 'underground_area', 'sky_area', 'moon' => 120.,
                'settlement', 'landmark', 'volcano', 'gateway', 'structure' => 22.,
                'island' => 56., 'lake' => 70., 'archipelago' => 90., 'sea' => 145.,
                default => 68.,
            };
        }

        $bays = [];
        foreach (WorldTopology::shelteredIslands($places, $facts) as $island => $hosts) {
            if (count($hosts) !== 1) {
                $issues[] = $this->issue('layout', 'An island spans multiple sheltered coasts. Its individual channels are unresolved.', array_filter($facts, fn ($fact) => $fact['type'] === 'offshore_of' && $fact['subject'] === $island));

                continue;
            }
            $bays[$island] = $hosts[0];
        }
        [$constraints, $orders, $larger, $contains, $overlap, $stated] = $this->readConstraints($places, $facts, $radius, $issues);
        if ($contains) {
            $this->sizeLocalFeatures($places, $contains, $radius, $prior);
        }
        foreach ($prior as $id => $anchor) {
            $radius[$id] = $anchor['r'];
        }
        foreach ($orders as $edges) {
            $this->orderedIds($positions, $edges, $issues);
        }
        $ordered = $this->orderedIds($positions, $larger, $issues);
        $groups = $this->sizeContainers($ordered, $radius, $contains, $larger, $overlap, $bays);
        // Calibrate against the space actually allocated to each host, after
        // making room for its landforms and settlements.
        $portions = $this->apportionLand($places, $facts, $radius, $prior);
        $measurements = new PhysicalScale($facts, $radius, $prior);
        $measurements->applySizes($radius, $places);
        $roots = array_pop($groups);
        $groups[] = array_filter($roots, fn ($id) => $places[$id]['kind'] !== 'ocean');

        $chartFit = $this->arrange($positions, $radius, $constraints, $orders, $contains, $roots, $groups, $overlap, $prior, $measurements, $portions);
        if ($portions) {
            $this->separateLand($positions, $radius, $portions, $constraints, $prior);
        }
        foreach ($constraints as [$id, $other, $second, $fact]) {
            if (in_array($fact['type'], ['distance_km', 'travel_hours'], true)) {
                $stated[$id] = $stated[$other] = true;
                if ($second) {
                    $stated[$second] = true;
                }
            }
        }
        // Use the solved offshore bearing, then inset just the island so
        // the coast can turn around it. Hold the rest of the chart fixed.
        foreach ($bays as $island => $host) {
            if (! isset($prior[$island])) {
                $this->space($positions, $island, $host, 0., 0.64 * $radius[$host]);
            }
        }
        $issues = array_merge($issues, $this->unmet($positions, $radius, $constraints, $contains, $bays));

        $landRoots = end($groups);
        if (! $prior && count($landRoots) === 1) {
            $host = reset($landRoots);
            if (in_array($places[$host]['kind'], ['continent', 'supercontinent'], true)) {
                $chartFit *= $this->frameMainland($positions, $radius, $host, $constraints, $facts);
            }
        }
        [$points, $fit] = $this->fit($positions, $radius, $stated, $prior);
        $scale = $measurements->report($fit * $chartFit, $points, $issues);

        foreach ($constraints as [$id, $other, $second, $fact]) {
            if ($fact['type'] === 'travel_hours') {
                $distance = fn ($end) => hypot($points[$end]['x'] - $points[$other]['x'], $points[$end]['y'] - $points[$other]['y']);
                if ($distance($id) <= $distance($second)) {
                    $issues[] = $this->issue('layout', 'The chart could not preserve the ordering of the stated travel times.', [$fact, $fact['shorter']]);
                }
            }
        }

        return ['points' => $points, 'scale' => $scale, 'bays' => $bays, 'issues' => array_values(array_unique($issues, SORT_REGULAR))];
    }

    /** Reframe the entire local chart as one rigid arrangement. A bearing
     * against the world origin must keep its own latitude and longitude. */
    private function frameMainland(array &$positions, array &$radius, int $host, array $constraints, array $facts): float
    {
        foreach ($constraints as [$id, $other, $second, $fact]) {
            if (! $other && in_array($fact['type'], ['direction_in', 'on_equator'], true)) {
                return 1.;
            }
        }
        $zoom = 1.;
        foreach ($facts as $fact) {
            if ($fact['subject'] === $host && $fact['type'] === 'geography' && $fact['value'] === 'dominant') {
                // The terrain generator adds coastal detail past the anchor.
                $zoom = max(1., (AtlasCompiler::H / 2 - 175) / $radius[$host]);
            }
        }
        [$cx, $cy] = $positions[$host];
        foreach ($positions as $id => [$x, $y]) {
            if ($id) {
                $positions[$id] = [($x - $cx) * $zoom, ($y - $cy) * $zoom];
                $radius[$id] *= $zoom;
            }
        }

        return $zoom;
    }

    /** Only a complete partition of the same land can set relative footprints.
     * Local quotas and ranges do not describe the total area of a continent. */
    private function apportionLand(array $places, array $facts, array &$radius, array $prior): array
    {
        $claims = $parents = $portions = [];
        foreach ($facts as $fact) {
            $id = $fact['subject'];
            $host = $fact['object'] ?? null;
            if (! $host || $id === $host) {
                continue;
            }
            if (($fact['relation'] ?? $fact['type']) === 'part_of') {
                $parents[$id][$host] = true;
            }
            if (in_array($fact['type'], ['min_land_percent', 'max_land_percent'], true) && ($fact['number'] ?? 0) > 0 && $fact['number'] <= 100) {
                $claims[$host][$id][$fact['type']][(string) (float) $fact['number']] = (float) $fact['number'];
            }
        }
        foreach ($claims as $entries) {
            $shares = [];
            foreach ($entries as $id => $bounds) {
                $low = $bounds['min_land_percent'] ?? [];
                $high = $bounds['max_land_percent'] ?? [];
                if (count($low) === 1 && $low === $high) {
                    $shares[$id] = reset($low);
                }
            }
            if (count($shares) < 2 || abs(array_sum($shares) - 100) > 0.0001) {
                continue;
            }
            $totals = $hostOf = [];
            foreach ($shares as $id => $share) {
                $root = $id;
                $seen = [];
                while (count($parents[$root] ?? []) === 1) {
                    if (isset($seen[$root])) {
                        continue 3;
                    }
                    $parent = array_key_first($parents[$root]);
                    if (! in_array($places[$parent]['kind'] ?? null, ['supercontinent', 'continent', 'region'], true)) {
                        break;
                    }
                    $seen[$root] = true;
                    $root = $parent;
                }
                // A denominator or a sibling on another layer need not have a
                // footprint here. Keep their stated percentage out of this view.
                if (! isset($places[$root]) || ! in_array($places[$root]['kind'], ['supercontinent', 'continent', 'region'], true)) {
                    continue;
                }
                $hostOf[$id] = $root;
                $totals[$root] = ($totals[$root] ?? 0.) + $share;
            }
            if (count($totals) < 2) {
                continue;
            }
            // Preserve the group's footprint budget, not its default size ratios.
            $area = array_sum(array_map(fn ($id) => $radius[$id] ** 2, array_keys($totals)));
            $base = sqrt($area / array_sum($totals));
            foreach ($totals as $host => $percent) {
                if (isset($prior[$host])) {
                    $base = $prior[$host]['r'] / sqrt($percent);
                    break;
                }
            }
            $portions += $hostOf;
            foreach ($hostOf as $id => $host) {
                $radius[$host] = $base * sqrt($totals[$host]);
                if ($id !== $host && isset($radius[$id])) {
                    // Invert the enclosing footprint used by sizeContainers.
                    $radius[$id] = $base * sqrt($shares[$id]) / 1.45;
                }
            }
        }

        return $portions;
    }

    private function separateLand(array &$positions, array $radius, array $portions, array $constraints, array $prior): void
    {
        $peers = array_intersect_key($radius, array_flip($portions));
        arsort($peers);
        $bearings = $corridors = [];
        foreach ($constraints as [$id, $other, $second, $fact]) {
            if (in_array($fact['type'], ['direction_from', 'direction_in'], true)) {
                $bearings[$id][$other][$fact['value']] = self::AXIS_SIGNS[$fact['value']];
            }
            if ($fact['type'] === 'between' && isset($portions[$other], $portions[$second]) && $portions[$other] !== $portions[$second]) {
                $corridors[$id] = [$other, $second];
            }
        }
        foreach ($portions as $id => $host) {
            if ($id === $host || isset($prior[$id])) {
                continue;
            }
            foreach ($bearings[$id][$host] ?? [] as $bearing) {
                foreach ($bearing as $axis => $sign) {
                    if ($sign !== 0) {
                        $positions[$id][$axis] = $positions[$host][$axis] + $sign * ($radius[$host] - $radius[$id]);
                    }
                }
            }
        }
        $occupied = array_intersect_key($peers, $prior);
        foreach ($peers as $id => $size) {
            if (! isset($prior[$id]) && $occupied) {
                $passages = [];
                foreach ($corridors as $via => [$a, $b]) {
                    if (in_array($id, [$a, $b], true)) {
                        $passages[$via] = $a === $id ? $b : $a;
                    }
                }
                $positions[$id] = $this->openCoast($positions, $id, $size, $occupied, $bearings[$id] ?? [], $passages, $radius);
            }
            $occupied[$id] = $size;
        }
        foreach ($corridors as $id => [$a, $b]) {
            if (! isset($prior[$id])) {
                $positions[$id] = [($positions[$a][0] + $positions[$b][0]) / 2, ($positions[$a][1] + $positions[$b][1]) / 2];
            }
        }
    }

    /** Water labels and political overlays can overlap a mainland. Separate
     * peer coastlines directly, even when those overlays act as shared hosts. */
    private function openCoast(array $positions, int $id, float $radius, array $occupied, array $bearings, array $passages, array $sizes): array
    {
        $width = AtlasCompiler::W / 2 - 90 - 1.3 * $radius;
        $height = AtlasCompiler::H / 2 - 90 - 1.1 * $radius;
        $nearest = INF;
        $site = $positions[$id];
        for ($x = -$width; $x <= $width; $x += 20) {
            for ($y = -$height; $y <= $height; $y += 20) {
                $score = hypot($x - $positions[$id][0], $y - $positions[$id][1]);
                if ($score >= $nearest) {
                    continue;
                }
                foreach ($occupied as $peer => $size) {
                    if (hypot(($positions[$peer][0] - $x) / 1.29, ($positions[$peer][1] - $y) / 1.06) < $radius + $size + 22) {
                        continue 2;
                    }
                }
                foreach ($passages as $via => $end) {
                    $px = ($x + $positions[$end][0]) / 2;
                    $py = ($y + $positions[$end][1]) / 2;
                    foreach ($occupied as $peer => $extent) {
                        $opening = hypot(($positions[$peer][0] - $px) / 1.35, ($positions[$peer][1] - $py) / 1.1);
                        $score += 4 * max(0., $extent + $sizes[$via] + 36 - $opening);
                    }
                }
                foreach ($bearings as $target => $directions) {
                    foreach ($directions as [$dx, $dy]) {
                        $score += 4 * max(0., $radius - $dx * ($x - $positions[$target][0])) * abs($dx)
                            + 4 * max(0., $radius - $dy * ($y - $positions[$target][1])) * abs($dy);
                    }
                }
                if ($score < $nearest) {
                    $nearest = $score;
                    $site = [$x, $y];
                }
            }
        }

        return $site;
    }

    private function sizeLocalFeatures(array $places, array $contains, array &$radius, array $prior): void
    {
        $top = $places;
        foreach ($contains as $children) {
            foreach (array_keys($children) as $id) {
                unset($top[$id]);
            }
        }
        foreach ($contains as $host => $children) {
            $sites = array_filter(array_keys($children), fn ($id) => in_array($places[$id]['kind'], ['settlement', 'landmark', 'structure', 'gateway'], true));
            $urban = $places[$host]['kind'] === 'settlement';
            if (! $urban && count($sites) < 8 && ! isset($prior[$host])) {
                continue;
            }
            if ($urban && count($top) === 1 && isset($top[$host]) && count($children) >= 8) {
                // On a local street chart the city is the frame. It can occupy
                // the available height instead of using its world marker size.
                $radius[$host] = max($radius[$host], AtlasCompiler::H * 0.29);
            }
            $hostRadius = $prior[$host]['r'] ?? $radius[$host];
            $allowance = 0.53 * $hostRadius / sqrt(max(1, count($sites)));
            foreach ($sites as $id) {
                $radius[$id] = min($radius[$id], $allowance);
            }
        }
    }

    /** Seed dense interiors inside the host to avoid stacking children along one edge. */
    private function seedInteriors(array &$positions, array $radius, array $contains, array $anchors): void
    {
        $turn = M_PI * (3 - sqrt(5));
        foreach (array_reverse($contains, true) as $host => $children) {
            if (count($children) < 8 && ! isset($anchors[$host])) {
                continue;
            }
            $members = array_keys($children);
            sort($members);
            $count = count($members);
            foreach ($members as $index => $id) {
                if (isset($anchors[$id])) {
                    continue;
                }
                $angle = $index * $turn;
                $reach = max(0., $radius[$host] - $radius[$id]) * sqrt(($index + 0.5) / $count);
                $positions[$id] = [$positions[$host][0] + $reach * cos($angle), $positions[$host][1] + $reach * sin($angle)];
            }
        }
    }

    private function readConstraints(array $places, array $facts, array &$radius, array &$issues): array
    {
        $sizes = $distances = $stated = $traits = $directions = [];
        $contains = $larger = $orders = $constraints = $overlap = [];
        foreach ($facts as $fact) {
            $id = $fact['subject'];
            $other = $fact['object'] ?? 0;
            $second = $fact['second_object'] ?? 0;
            $type = $fact['type'];
            $value = $fact['value'] ?? null;
            if (! isset($places[$id])) {
                continue;
            }
            if ($type === 'geography') {
                $traits[$id][$value] = true;

                continue;
            }
            if ($type === 'size') {
                if (isset($sizes[$id]) && $sizes[$id]['value'] !== $value) {
                    $issues[] = $this->issue('contradiction', 'Different sizes are stated for the same place.', [$sizes[$id], $fact]);

                    continue;
                }
                if (isset($sizes[$id])) {
                    continue;
                }
                $sizes[$id] = $fact;
                $radius[$id] *= match ($value) {
                    'tiny' => 0.45, 'small' => 0.7, 'medium' => 1.0, 'large' => 1.2, 'vast' => 1.45,
                };

                continue;
            }
            if ($type === 'direction_in' && ! isset($places[$other])) {
                $other = 0;
            }
            if (($other && ! isset($places[$other])) || ($type === 'between' && ! isset($places[$second]))) {
                continue;
            }

            switch ($type) {
                case 'inside':
                case 'part_of':
                case 'direction_in':
                    if ($other) {
                        $stated[$id] = true;
                        $contains[$other][$id] = $fact;
                        $larger[$other][$id] = $fact;
                    }
                    if ($type !== 'direction_in') {
                        continue 2;
                    }
                    // Direction within a host also constrains the signs of the offsets.
                    // fall through
                case 'direction_from':
                    foreach (self::AXIS_SIGNS[$value] as $axis => $sign) {
                        if ($sign === 0) {
                            continue;
                        }
                        [$before, $after] = $sign > 0 ? [$other, $id] : [$id, $other];
                        $orders[$axis][$before][$after] = $fact;
                    }
                    break;
                case 'larger_than':
                    $larger[$id][$other] = $fact;

                    continue 2;
                case 'surrounds':
                    $stated[$other] = true;
                    $larger[$id][$other] = $contains[$id][$other] = $fact;

                    continue 2;
                case 'overlaps':
                    $overlap[$id][$other] = $overlap[$other][$id] = true;
                    break;
                case 'connection':
                    if ($value !== 'land_bridge') {
                        continue 2;
                    }
                    break;
                case 'between':
                case 'adjacent_to':
                case 'offshore_of':
                case 'on_equator':
                    break;
                case 'distance_from':
                    $opposite = $value === 'near' ? 'far' : 'near';
                    if (isset($distances[$other][$id][$opposite])) {
                        $issues[] = $this->issue('contradiction', 'The same places are described as both near and far apart.', [$distances[$other][$id][$opposite], $fact]);
                    }
                    $distances[$id][$other][$value] = $distances[$other][$id][$value] = $fact;
                    break;
                default:
                    continue 2;
            }
            if ($type === 'direction_in' && ! $other) {
                foreach (self::AXIS_SIGNS[$value] as $axis => $sign) {
                    if ($sign !== 0) {
                        $directions[$id][$axis] = $sign;
                    }
                }
            }
            $stated[$id] = true;
            $constraints["$type:$id:$other:$second:$value"] = [$id, $other, $second, $fact];
        }

        foreach ($constraints as $key => [$id, $other, $second, $fact]) {
            if ($fact['type'] === 'between' && in_array($places[$id]['kind'], ['archipelago', 'island'], true)
                && in_array($places[$other]['kind'], ['continent', 'supercontinent'], true)
                && in_array($places[$second]['kind'], ['continent', 'supercontinent'], true)) {
                $constraints[$key][3]['channel'] = ! isset($overlap[$id][$other]) && ! isset($overlap[$id][$second])
                    && ! isset($distances[$id][$other]['near']) && ! isset($distances[$id][$second]['near']);
            }
            if (! $other && isset($directions[$id]) && $fact['type'] === 'direction_in') {
                $constraints[$key][3]['axes'] = $directions[$id];
            }
        }
        foreach ($traits as $id => $features) {
            if (in_array($places[$id]['kind'], ['archipelago', 'region'], true) && array_intersect(['parallel_chains', 'broken_arc', 'lagoon', 'central_island'], array_keys($features)) && ! isset($sizes[$id])) {
                // Allocate room for the intervening water before separating neighbouring coasts.
                $radius[$id] = max(160., $radius[$id]);
            }
            if (isset($features['dominant'])) {
                foreach ($larger[$id] ?? [] as $other => $relation) {
                    if ($relation['type'] === 'larger_than') {
                        $larger[$id][$other]['dominant'] = true;
                    }
                }
            }
            $radius[$id] *= match (true) {
                isset($features['dominant']) => 1.3,
                isset($features['extensive']) => 1.1,
                default => 1.,
            };
        }

        return [$constraints, $orders, $larger, $contains, $overlap, $stated];
    }

    private function arrange(
        array &$positions,
        array &$radius,
        array &$constraints,
        array $orders,
        array $contains,
        array $roots,
        array $groups,
        array $overlap,
        array $prior,
        PhysicalScale $measurements,
        array $portions,
    ): float {
        // Endpoints that must leave room for a third place can begin on the
        // wrong axis. Start them along any recorded bearing before relaxing.
        foreach ($constraints as $key => [$id, $other, $second, $fact]) {
            if ($fact['type'] !== 'between') {
                continue;
            }
            foreach ($orders as $axis => $relations) {
                $sign = (int) isset($relations[$second][$other]) - (int) isset($relations[$other][$second]);
                if ($sign !== 0) {
                    $span = $radius[$id] + max($radius[$other], $radius[$second]);
                    $constraints[$key][3]['bearing'] = [$axis, $sign];
                    $positions[$other][$axis] = $sign * $span;
                    $positions[$second][$axis] = -$sign * $span;
                }
            }
        }
        $area = array_sum(array_map(fn ($id) => $radius[$id] ** 2, end($groups)));
        $scale = min(1., sqrt(290000 / max(1., $area)));
        // Leave open water on both sides of an intervening island group.
        // Budget for the generated headlands and the island spread as well
        // as the travel gap. Scale the whole chart to keep size ratios intact.
        foreach ($constraints as [$id, $other, $second, $fact]) {
            if (! ($fact['channel'] ?? false)) {
                continue;
            }
            $end = max($radius[$other], $radius[$second]);
            $axis = $fact['bearing'][0] ?? (abs($positions[$other][1] - $positions[$second][1]) > abs($positions[$other][0] - $positions[$second][0]) ? 1 : 0);
            $extent = $axis ? AtlasCompiler::H : AtlasCompiler::W;
            $scale = min($scale, ($extent * 0.5 - 220) / (2.2 * $end + 0.68 * $radius[$id]));
        }
        if ($portions) {
            // Keep open water along the shorter edge even if many nested regions
            // inflated the size of one continental container.
            $scale = min($scale, AtlasCompiler::H * 0.32 / max(array_intersect_key($radius, array_flip($portions))));
        }
        // Established points are already expressed in chart units. A new fact
        // must not shrink the atlas underneath previously approved geography.
        if ($prior) {
            $scale = 1.;
        }
        $anchors = [];
        foreach (array_keys($positions) as $id) {
            if (isset($prior[$id])) {
                $anchors[$id] = [$prior[$id]['x'] - AtlasCompiler::W / 2, $prior[$id]['y'] - AtlasCompiler::H / 2];
                $radius[$id] = (float) $prior[$id]['r'];

                continue;
            }
            $radius[$id] *= $scale;
        }
        array_push($constraints, ...$measurements->constraints($scale));
        if (count($anchors) === count($positions) - 1) {
            $positions = $anchors + $positions;

            return $scale;
        }

        usort($constraints, fn ($a, $b) => ($a[3]['type'] === 'between') <=> ($b[3]['type'] === 'between'));
        // The order of corrections matters. Keep the same relative order in
        // both smaller passes as in the full relaxation pass.
        $bearings = $absolute = [];
        foreach ($constraints as $constraint) {
            $type = $constraint[3]['type'];
            if (in_array($type, ['direction_from', 'direction_in'], true)) {
                $bearings[] = $constraint;
            }
            if (! $constraint[1] && $type === 'direction_in') {
                $absolute[] = $constraint;
            }
        }

        $clearance = $radius;
        // Generated headlands protrude beyond the nominal anchor. In a busy
        // mainland chart they need clearance even when markers fit easily.
        $largeRoots = array_filter($roots, fn ($id) => $radius[$id] >= 120 * $scale);
        if (count($largeRoots) >= 7) {
            foreach ($largeRoots as $id) {
                $clearance[$id] *= 1.2;
            }
        }

        // Establish the bearings before collision resolution chooses which way
        // to separate neighbours. This keeps a chain from folding over itself.
        for ($step = 0; $step < 10; $step++) {
            foreach ($bearings as [$id, $other, $second, $fact]) {
                $this->align($positions, $radius, $id, $other, $second, $fact);
            }
        }
        if ($portions && ! $prior) {
            $masses = array_intersect_key($radius, array_flip($portions));
            $main = array_search(max($masses), $masses);
            $global = [];
            foreach ($absolute as [$id]) {
                $global[$id] = true;
            }
            if (! isset($global[$main])) {
                $anchors[$main] = [0., 0.];
            }
            foreach ($bearings as [$id, $other, , $fact]) {
                if (! isset($portions[$id]) || $portions[$id] !== $other || $fact['type'] !== 'direction_in') {
                    continue;
                }
                foreach (self::AXIS_SIGNS[$fact['value']] as $axis => $sign) {
                    if ($sign && isset($anchors[$other])) {
                        $anchors[$id] ??= $anchors[$other];
                        $anchors[$id][$axis] = $anchors[$other][$axis] + $sign * ($radius[$other] - $radius[$id]);
                    }
                }
            }
        }
        $positions = $anchors + $positions;
        $root = reset($roots);
        if (count($roots) === 1 && ! $anchors && count($contains[$root] ?? []) >= 8) {
            $positions[$root] = [0., 0.];
        }
        $this->seedInteriors($positions, $radius, $contains, $anchors);
        $bounds = [];
        foreach ($roots as $id) {
            if (! isset($anchors[$id])) {
                $bounds[$id] = [
                    max(160., AtlasCompiler::W / 2 - 100 - 1.2 * $radius[$id]),
                    max(100., AtlasCompiler::H / 2 - 170 - $radius[$id]),
                ];
            }
        }

        // Relax in local units before fitting. Shrinking every length by the same
        // factor preserves bearings, nesting and size comparisons at the edges.
        for ($pass = 0; $pass < 160; $pass++) {
            foreach ($bounds as $id => [$width, $height]) {
                $positions[$id][0] = max(-$width, min($width, $positions[$id][0]));
                $positions[$id][1] = max(-$height, min($height, $positions[$id][1]));
            }
            foreach ($groups as $siblings) {
                $this->separate($positions, $clearance, $siblings, $overlap);
            }
            foreach ($constraints as [$id, $other, $second, $fact]) {
                $this->align($positions, $radius, $id, $other, $second, $fact);
            }
            foreach ($absolute as [$id, $other, $second, $fact]) {
                $this->align($positions, $radius, $id, $other, $second, $fact);
            }
            foreach ($contains as $host => $children) {
                foreach ($children as $id => $fact) {
                    $this->space($positions, $id, $host, 0., max(0., $radius[$host] - $radius[$id]));
                }
            }
            if ($anchors) {
                $positions = $anchors + $positions;
            }
        }

        // The middle place has no independent displacement along a straight
        // passage. Remove residual drift after all endpoints have settled.
        foreach ($constraints as [$id, $other, $second, $fact]) {
            if ($fact['type'] === 'between' && ! isset($anchors[$id])) {
                $positions[$id] = [
                    ($positions[$other][0] + $positions[$second][0]) / 2,
                    ($positions[$other][1] + $positions[$second][1]) / 2,
                ];
            }
        }

        return $scale;
    }

    private function unmet(array $positions, array $radius, array $constraints, array $contains, array $bays): array
    {
        $issues = [];
        foreach ($constraints as [$id, $other, $second, $fact]) {
            // For a sheltered coast the renderer measures the separating
            // water and mainland arms directly on the generated grid.
            if (in_array($fact['type'], ['offshore_of', 'adjacent_to'], true)
                && (($bays[$id] ?? null) === $other || ($bays[$other] ?? null) === $id)) {
                continue;
            }
            if (in_array($fact['type'], ['distance_km', 'travel_hours'], true)) {
                // Check the final coordinates, including any frame adjustments.
                continue;
            }
            $offset = $this->align($positions, $radius, $id, $other, $second, $fact, false);
            if ($offset > 0.15) {
                $issues[] = $this->issue('layout', 'This chart could only approximate the “'.str_replace('_', ' ', $fact['type']).'” relationship.', [$fact]);
            }
        }
        foreach ($contains as $host => $children) {
            foreach ($children as $id => $fact) {
                $offset = $this->space($positions, $id, $host, 0., $radius[$host] - $radius[$id], false);
                if ($radius[$host] < $radius[$id] || $offset > 0.15) {
                    $issues[] = $this->issue('layout', 'This chart could only partially show containment.', [$fact]);
                }
            }
        }

        return $issues;
    }

    /** Children precede hosts. A back edge proves a strict ordering is impossible. */
    private function orderedIds(array $positions, array &$edges, array &$issues): array
    {
        $done = $path = [];
        $visit = function (int $id) use (&$visit, &$path, &$done, &$edges, &$issues): void {
            if (isset($done[$id])) {
                return;
            }
            foreach ($edges[$id] ?? [] as $next => $fact) {
                $path[$id] = $fact;
                if (isset($path[$next])) {
                    $cycle = array_slice($path, array_search($next, array_keys($path), true));
                    $issues[] = $this->issue('contradiction', 'These relationships form a cycle.', $cycle);
                    unset($edges[$id][$next]);
                } else {
                    $visit($next);
                }
                unset($path[$id]);
            }
            $done[$id] = true;
        };
        foreach (array_keys($positions) as $id) {
            $visit($id);
        }

        return array_keys($done);
    }

    private function sizeContainers(array $ordered, array &$radius, array &$contains, array $larger, array &$overlap, array $bays): array
    {
        $roots = array_fill_keys($ordered, true);
        unset($roots[0]);
        $groups = $hosts = [];
        foreach ($ordered as $id) {
            foreach ($larger[$id] ?? [] as $smaller => $fact) {
                $ratio = match (true) {
                    // Allow for the mainland core, the water gap and the
                    // two headlands outside the generated island silhouette.
                    ($bays[$smaller] ?? null) === $id => 3.7,
                    isset($fact['dominant']) => 2.32,
                    $fact['type'] === 'larger_than' => 1.95,
                    default => 1.2,
                };
                $radius[$id] = max($radius[$id], $ratio * $radius[$smaller]);
            }
            $contains[$id] = array_intersect_key($contains[$id] ?? [], $larger[$id] ?? []);
            // A site may be named both in its district and in that district's
            // continent. Neither those two ancestors nor their shared child
            // are independent peers in the collision pass.
            foreach (array_keys($contains[$id]) as $child) {
                foreach ($contains[$child] ?? [] as $descendant => $fact) {
                    $overlap[$child][$descendant] = $overlap[$descendant][$child] = true;
                }
            }
            $children = array_keys($contains[$id]);
            if (! $children) {
                unset($contains[$id]);

                continue;
            }
            $area = 0.;
            foreach ($children as $child) {
                // Shared hosts need a common footprint.
                foreach ($hosts[$child] ?? [] as $host) {
                    $overlap[$id][$host] = $overlap[$host][$id] = true;
                }
                $hosts[$child][] = $id;
                unset($roots[$child]);
                $area += $radius[$child] ** 2;
            }
            $radius[$id] = max($radius[$id], 1.45 * sqrt($area));
            $groups[] = $children;
        }
        $groups[] = array_keys($roots);

        return $groups;
    }

    /** Hosts overlap their contents by design. Reserve clearance amongst peers. */
    private function separate(array &$positions, array $radius, array $ids, array $overlap): void
    {
        $left = $active = [];
        foreach ($ids as $id) {
            $left[$id] = $positions[$id][0] - 1.08 * $radius[$id];
        }
        asort($left);
        foreach ($left as $id => $edge) {
            foreach ($active as $other => $right) {
                if ($right < $edge) {
                    unset($active[$other]);

                    continue;
                }
                if (! isset($overlap[$id][$other])) {
                    $this->space($positions, $id, $other, 1.08 * ($radius[$id] + $radius[$other]), INF);
                }
            }
            $active[$id] = $positions[$id][0] + 1.08 * $radius[$id];
        }
    }

    private function align(array &$positions, array $radius, int $id, int $other, int $second, array $fact, bool $move = true): float
    {

        $span = $radius[$id] + $radius[$other];
        switch ($fact['type']) {
            case 'direction_from':
            case 'direction_in':
                [$dx, $dy] = self::AXIS_SIGNS[$fact['value']];
                $reach = match (true) {
                    ! $other => 270.,
                    $fact['type'] === 'direction_in' => ($radius[$other] - $radius[$id]) * 0.55,
                    default => 0.7 * $span,
                };
                if (! $move) {
                    $reach *= 0.45;
                }
                foreach ([$dx, $dy] as $axis => $sign) {
                    $distance = $positions[$id][$axis] - $positions[$other][$axis];
                    if (isset($fact['axes'])) {
                        // A place in the north and west occupies a sector. Its
                        // two bearings must not each pull it back onto an axis.
                        $sign = $fact['axes'][$axis] ?? 0;
                        $room = $axis === 0 ? AtlasCompiler::W / 2 - $radius[$id] * 1.25 - 85 : AtlasCompiler::H / 2 - $radius[$id] - 90;
                        $reachInSector = $axis === 0 ? 0.6 : 0.77;
                        $error[$axis] = $sign * max(0., $reachInSector * $room - $distance * $sign);
                        if ($move && $sign && $distance * $sign > 0.94 * $room) {
                            $error[$axis] = ($sign * 0.94 * $room - $distance) * 0.25;
                        }

                        continue;
                    }
                    $along = $positions[$id][1 - $axis] - $positions[$other][1 - $axis];
                    $slack = $dx === 0 && $dy === 0 ? 0.26 * $reach : 0.48 * abs($along);
                    if (! $move) {
                        // Report a lost bearing when its named axis points the
                        // other way or the displacement is effectively zero.
                        $slack = $dx === 0 && $dy === 0 ? 0.35 * $radius[$other] : INF;

                    }
                    $error[$axis] = match ($sign) {
                        0 => max(-$slack, min($slack, $distance)) - $distance,
                        -1, 1 => $sign * max(0., $reach - $sign * $distance),
                    };
                }
                break;
            case 'between':
                // Make room for the middle disk before moving it to the midpoint.
                if ($move) {
                    $end = max($radius[$other], $radius[$second]);
                    $gap = ($fact['channel'] ?? false)
                        ? 2 * (1.16 * $end + 0.68 * $radius[$id] + 0.075 * AtlasCompiler::H)
                        : 2.02 * ($radius[$id] + $end);
                    if (isset($fact['bearing'])) {
                        [$axis, $sign] = $fact['bearing'];
                        $lateral = 1 - $axis;
                        $offset = $positions[$other][$lateral] - $positions[$second][$lateral];
                        $slack = ($fact['channel'] ?? false) ? $gap * 0.36 : 0.;
                        $drift = ($offset - max(-$slack, min($slack, $offset))) * 0.2;
                        $positions[$other][$lateral] -= $drift;
                        $positions[$second][$lateral] += $drift;
                        $correction = $sign * max(0., $gap - $sign * ($positions[$other][$axis] - $positions[$second][$axis])) / 2;
                        $positions[$other][$axis] += $correction;
                        $positions[$second][$axis] -= $correction;
                    } else {
                        $this->space($positions, $other, $second, $gap, INF);
                    }
                }
                $error = [];
                foreach ($positions[$id] as $axis => $coordinate) {
                    $error[] = ($positions[$other][$axis] + $positions[$second][$axis]) / 2 - $coordinate;
                }
                if (! $move) {
                    $width = hypot($positions[$other][0] - $positions[$second][0], $positions[$other][1] - $positions[$second][1]);

                    return hypot(...$error) / max(1., 0.5 * $width);
                }
                break;
            case 'on_equator':
                $error = [0., -$positions[$id][1]];
                break;
            case 'distance_km':
                $length = $fact['length'];
                if (isset($fact['bearing'])) {
                    $direction = $fact['bearing'];
                    [$dx, $dy] = self::AXIS_SIGNS[$direction['value']];
                    $unit = hypot($dx, $dy);
                    if ($unit > 0.) {
                        $sign = $direction['subject'] === $id ? 1 : -1;
                        $error = [
                            $positions[$other][0] - $positions[$id][0] + $sign * $length * $dx / $unit,
                            $positions[$other][1] - $positions[$id][1] + $sign * $length * $dy / $unit,
                        ];
                        break;
                    }
                }

                return $this->space($positions, $id, $other, ($fact['value'] ?? null) === 'route' ? 0. : $length, $length, $move);
            case 'travel_hours':
                $shorter = hypot($positions[$other][0] - $positions[$second][0], $positions[$other][1] - $positions[$second][1]);

                return $this->space($positions, $id, $other, $shorter + max(1., $radius[$id]), INF, $move);
            case 'distance_from':
                return $fact['value'] === 'far'
                    ? $this->space($positions, $id, $other, 2 * $span + 200, INF, $move)
                    : $this->space($positions, $id, $other, 0., 1.6 * $span + 50, $move);
            case 'overlaps':
                return $this->space($positions, $id, $other, 0., 0.8 * $span, $move);
            case 'adjacent_to':
            case 'connection':
            case 'offshore_of':
                return $this->space($positions, $id, $other, $span, 1.15 * $span, $move);
            default:
                throw new \LogicException('Unsupported layout constraint '.$fact['type']);
        }
        if ($move) {
            foreach ($error as $axis => $change) {
                if ($fact['type'] === 'direction_from' && self::AXIS_SIGNS[$fact['value']][$axis] === 0) {
                    $change *= 0.25;
                }
                $share = match (true) {
                    ! $other, $fact['type'] === 'direction_in' => 1.,
                    $second !== 0 => 0.85,
                    default => 0.6,
                };
                $positions[$id][$axis] += $change * $share;
                if ($other) {
                    $positions[$other][$axis] -= $change * (1 - $share) / ($second ? 2 : 1);
                }
                if ($second) {
                    $positions[$second][$axis] -= $change * (1 - $share) / 2;
                }
            }
        }

        return hypot(...$error) / max(1., $radius[$id]);
    }

    private function space(array &$positions, int $id, int $other, float $min, float $max, bool $move = true): float
    {
        $dx = $positions[$id][0] - $positions[$other][0];
        $dy = $positions[$id][1] - $positions[$other][1];
        $distance = hypot($dx, $dy);
        $offset = max($min, min($max, $distance)) - $distance;
        if ($move && $offset != 0.) {
            [$ux, $uy] = $distance > 0 ? [$dx / $distance, $dy / $distance] : [1., 0.];
            $share = $min == 0. ? 1. : 0.5;
            $positions[$id][0] += $ux * $offset * $share;
            $positions[$id][1] += $uy * $offset * $share;
            $positions[$other][0] -= $ux * $offset * (1 - $share);
            $positions[$other][1] -= $uy * $offset * (1 - $share);
        }

        return abs($offset) / max(1., $distance);
    }

    private function fit(array $positions, array $radius, array $stated, array $prior): array
    {
        unset($positions[0]);
        $scale = 1.;
        if (! $prior) {
            foreach ($positions as $id => [$x, $y]) {
                $scale = min($scale, (AtlasCompiler::W / 2 - 60) / (abs($x) + 1.2 * $radius[$id]), (AtlasCompiler::H / 2 - 60) / (abs($y) + $radius[$id]));
            }
        }
        $points = [];
        foreach ($positions as $id => [$x, $y]) {
            if (isset($prior[$id])) {
                $points[$id] = array_intersect_key($prior[$id], ['x' => true, 'y' => true, 'r' => true]) + ['stated' => isset($stated[$id])];

                continue;
            }
            if ($prior) {
                $radius[$id] = min($radius[$id], AtlasCompiler::H * 0.39);
                $width = AtlasCompiler::W / 2 - 60 - 1.2 * $radius[$id];
                $height = AtlasCompiler::H / 2 - 60 - $radius[$id];
                $x = max(-$width, min($width, $x));
                $y = max(-$height, min($height, $y));
            }
            $points[$id] = [
                'x' => round(AtlasCompiler::W / 2 + $x * $scale, 2),
                'y' => round(AtlasCompiler::H / 2 + $y * $scale, 2),
                'r' => round($radius[$id] * $scale, 2),
                'stated' => isset($stated[$id]),
            ];
        }

        return [$points, $scale];
    }

    private function issue(string $type, string $reason, array $facts): array
    {
        $entries = $evidence = [];
        foreach ($facts as $fact) {
            foreach (['subject', 'object', 'second_object'] as $field) {
                if (isset($fact[$field])) {
                    $entries[$fact[$field]] = $fact[$field];
                }
            }
            $quote = $fact['quote'] ?? $fact['source']['quote'] ?? $fact['type'];
            $record = $fact['record'] ?? $fact['source']['record'] ?? 'entry:'.$fact['subject'];
            $evidence[] = '“'.$quote.'” ('.$record.')';
        }

        return ['type' => $type, 'entries' => array_values($entries), 'detail' => $reason.' '.implode('; ', $evidence)];
    }
}
