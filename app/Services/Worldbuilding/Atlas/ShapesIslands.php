<?php

namespace App\Services\Worldbuilding\Atlas;

/** Island geometry for a single chart, after topology and local placement. */
trait ShapesIslands
{
    /** An explicit abundance permits unnamed, illustrative islands. Leave the exact count procedural. */
    private function scatterOpenWater(array &$realm, array $land, array $claims, int $space): void
    {
        $reserve = [];
        $bands = [[38, 58, 105], [20, 36, 70], [9, 16, 30]];
        // Procedural high islands can throw headlands well beyond their nominal
        // radius. Leave room for the largest such coastline at every phase site.
        $scatterReach = 2.65 * max(array_column($bands, 1));
        $polarInset = 210;
        foreach ($land as $id) {
            $point = $this->at[$id];
            $role = $this->landmasses[$this->slug($id)]['role'];
            if (isset($this->landmasses[$this->slug($id)]['inlets'])) {
                $seam = $this->landmasses[$this->slug($id)];
                $polarInset = round($seam['anchor']['depth'] * 1.29, 6);
            }
            if (in_array($role, ['polar-band', 'seam-continent'], true)) {
                continue;
            }
            $mass = $this->landmasses[$this->slug($id)];
            foreach ($mass['positions'] ?? [] as $site) {
                $reserve[] = [$site['x'], $site['y'], round($point['r'] * 1.5 + $scatterReach, 2)];
            }
            foreach ($mass['members'] ?? [] as $isle) {
                if (($isle['layout']['type'] ?? null) === 'point') {
                    [$x, $y] = $isle['layout']['at'];
                    $reserve[] = [$x, $y, round(max((array) $isle['size']) * 1.8)];
                }
            }
            $reserve[] = [$point['x'], $point['y'], round($point['r'] * 1.32)];
        }
        $claims = collect($claims)->where('subject', $space);
        $moves = $claims->contains(fn ($fact) => ($fact['type'] === 'geography' && $fact['value'] === 'phasing')
            || ($fact['type'] === 'movement' && preg_match('/\b(?:phase|phases|phasing)\b/iu', $fact['value'])));
        $key = 'scatter-'.$realm['id'];
        $this->landmasses[$key] = ['id' => $key, 'realm' => $realm['id'], 'role' => 'archipelago-nation', 'behaviour' => $moves ? 'phase' : 'fixed',
            'reserve' => $reserve, 'labels' => [], 'members' => []];
        foreach ($bands as [$min, $max, $gap]) {
            $inset = max(115, $max * 2);
            $this->landmasses[$key]['members'][] = ['archetype' => ['cone', 'high'], 'count' => (int) round(self::W * self::H / (4 * $gap * 720)), 'size' => [$min, $max],
                'layout' => ['type' => 'open-water', 'clearance' => $gap, 'area' => ['x' => [$inset, self::W - $inset], 'y' => [max($polarInset, $inset), round(self::H - max($polarInset, $inset), 6)]]]];
        }
        $this->entities[$key] = ['entryId' => null, 'name' => 'Scattered islands', 'type' => 'Illustrative geography', 'realm' => $realm['id'], 'status' => 'proposed',
            'facts' => [], 'rules' => [], 'proposedNote' => 'The records describe many islands in these waters. Their individual outlines, number and positions are proposed for this snapshot.'];
    }

    private function positionMobileIsland(int $id, array $places, array $land): void
    {
        if (! $this->hasGeography($id, 'phasing', 'mobile') && (int) (collect($this->factsOf('position_count'))->firstWhere('subject', $id)['number'] ?? 0) !== 2 && ! in_array($places[$id]['motion'] ?? null, ['shifting', 'mobile'], true)) {
            return;
        }
        $sites = [];
        $located = collect($this->alternatives)->where('subject', $id)->where('type', 'position')->whereNotNull('object')->isNotEmpty();
        foreach ($this->alternatives as $fact) {
            if ($fact['subject'] !== $id || ($located && $fact['type'] === 'between')) {
                continue;
            }
            $target = $fact['object'] ?? null;
            $bearing = $fact['value'] ?? null;
            $label = $bearing;
            if ($fact['type'] === 'between' && isset($this->at[$target], $this->at[$fact['second_object']])) {
                $a = $this->at[$target];
                $b = $this->at[$fact['second_object']];
                $x = ($a['x'] + $b['x']) / 2;
                $y = ($a['y'] + $b['y']) / 2;
                $label = $label ?: 'between';
            } else {
                if (! isset($this->at[$target], self::DIRECTIONS[$bearing])) {
                    continue;
                }
                $a = $this->at[$target];
                [$dx, $dy] = self::DIRECTIONS[$bearing];
                $reach = 1.12 * $a['r'] + $this->at[$id]['r'] + 38;
                $x = $a['x'] + $dx * $reach;
                $y = $a['y'] + $dy * $reach;
            }
            $margin = $this->at[$id]['r'] + 22;
            $x = round(max($margin, min(self::W - $margin, $x)), 2);
            $y = round(max($margin, min(self::H - $margin, $y)), 2);
            $sites["$x:$y"] = ['x' => $x, 'y' => $y, 'label' => ucfirst($label), 'target' => $target];
        }
        if (count($sites) < 2) {
            return;
        }
        $sites = array_values($sites);
        foreach ($sites as &$site) {
            $site = $this->clearIslandSite($site, $id, $places, $land);
        }
        unset($site);
        usort($sites, fn ($a, $b) => [$a['y'], $a['x']] <=> [$b['y'], $b['x']]);
        $slug = $this->slug($id);
        $this->at[$id]['x'] = $sites[0]['x'];
        $this->at[$id]['y'] = $sites[0]['y'];
        $labels = $this->landmasses[$slug]['labels'];
        foreach ($labels as &$label) {
            $label['at'] = ['type' => 'positions', 'dy' => 8];
            $label['text'] .= ' · {letter}';
        }
        unset($label);
        $this->landmasses[$slug] = [
            'id' => $slug, 'realm' => $this->projection, 'role' => 'alternating-island',
            'behaviour' => 'alternate', 'positions' => $sites, 'archetype' => 'hook',
            'heading' => $this->islandBearing($this->factValue($id, 'opening_direction') ?? 'east'),
            'size' => round($this->at[$id]['r'] * 0.78, 2), 'labels' => $labels,
        ];
    }

    /** Find the nearest open site that still respects a stated bearing. */
    private function clearIslandSite(array $site, int $id, array $places, array $land): array
    {
        $target = $this->at[$site['target']];
        [$dx,$dy] = self::DIRECTIONS[strtolower($site['label'])] ?? [0, 0];
        $margin = $this->at[$id]['r'] + 52;
        $nearest = INF;
        $chosen = array_diff_key($site, ['target' => true]);
        for ($y = $margin; $y < self::H - $margin; $y += 12) {
            for ($x = $margin; $x < self::W - $margin; $x += 12) {
                $distance = hypot($site['x'] - $x, $site['y'] - $y);
                if ($distance >= $nearest || ($dx && ($x - $target['x']) * $dx < $target['r']) || ($dy && ($y - $target['y']) * $dy < 0.28 * $target['r'])) {
                    continue;
                }
                foreach ($places as $other => $place) {
                    if ($other === $id || (! in_array($other, $land, true) && ! in_array($place['kind'], ['continent', 'archipelago', 'island', 'region'], true))) {
                        continue;
                    }
                    $mass = $this->landmasses[$this->slug($other)] ?? null;
                    if (in_array($mass['role'] ?? null, ['seam-continent', 'polar-band'], true)) {
                        $depth = $mass['anchor']['depth'] * 1.08 + $margin;
                        $offset = abs($x - ($mass['anchor']['x'] ?? self::W / 2));
                        if (min($y, self::H - $y) < $depth && ($offset < ($mass['anchor']['halfSpanX'] ?? self::W) + $margin + 84 || min($y, self::H - $y) < $depth * 0.67)) {
                            continue 2;
                        }

                        continue;
                    }
                    $anchor = $this->at[$other];
                    if (hypot($x - $anchor['x'], $y - $anchor['y']) < $margin + 1.07 * $anchor['r']) {
                        continue 2;
                    }
                }
                $nearest = $distance;
                $chosen = ['x' => round($x, 2), 'y' => round($y, 2), 'label' => $site['label']];
            }
        }
        if (! is_finite($nearest)) {
            $this->report['unsupported'][] = $this->nameOf($id).' has insufficient open water at one stated position.';
        }

        return $chosen;
    }

    private function islandBearing(string $bearing): float
    {
        [$dx, $dy] = self::DIRECTIONS[$bearing];

        return round(atan2($dy, $dx), 6);
    }

    private function islandMember(string $shape, float $x, float $y, float $size, float $heading = 0.): array
    {
        return ['archetype' => $shape, 'count' => 1, 'size' => round(max(2., $size), 2),
            'heading' => round($heading, 6), 'fitted' => true,
            'layout' => ['type' => 'point', 'at' => [round($x, 2), round($y, 2)]]];
    }

    private function shapeIslandChain(int $id, array $relativePhrases): void
    {
        $group = &$this->landmasses[$this->slug($id)];
        $point = $this->at[$id];
        $r = $point['r'];
        $count = array_sum(array_column($group['members'], 'count'));
        if (isset($group['members'][0]['orbit']) || isset($group['members'][0]['harbour'])) {
            return;
        }
        if ($this->hasGeography($id, 'fixed_relative')) {
            $group['behaviour'] = 'fixed';
        } elseif ($this->hasGeography($id, 'bounded_drift')) {
            $group['behaviour'] = 'drift';
            $group['drift'] = [round($r * 0.04, 2), round($r * 0.095, 2)];
        }
        if ($this->hasGeography($id, 'broken_arc') && ($this->hasGeography($id, 'narrow_islands', 'sandy') || $this->factValue($id, 'opening_direction')) && $count > 2) {
            $opening = $this->factValue($id, 'opening_direction') ?? 'east';
            $start = $this->islandBearing($opening);
            $members = [];
            if ($this->hasGeography($id, 'central_island')) {
                $members[] = $this->islandMember('terrace', $point['x'], $point['y'], $r * 0.39, $start + M_PI / 2);
                $count--;
            }
            $step = 2 * M_PI / ($count + 1);
            for ($i = 1; $i <= $count; $i++) {
                $angle = $start + $step * $i;
                $dist = $r * (0.73 + 0.025 * sin(5 * $angle));
                $members[] = $this->islandMember('reef-ring', $point['x'] + $dist * cos($angle), $point['y'] + $dist * sin($angle),
                    min(0.31 * $r, $dist * sin($step / 2) * 0.85), $angle + M_PI / 2);
            }
            $group['members'] = $members;
            $group['morphology'] = 'ring';
            $group['opening'] = $opening;

            return;
        }
        if (! $this->hasGeography($id, 'sheltered_water') && ($this->hasGeography($id, 'parallel_chains', 'chain') || collect($this->factsOf('chain_count'))->contains('subject', $id))) {
            $trend = collect($relativePhrases)->first(fn ($fact) => $fact['subject'] === $id && preg_match('/\b(?:trails?|extends?|curves?|runs?)\s+/iu', $fact['quote']));
            $direction = $this->factValue($id, 'chain_direction') ?? $trend['value'] ?? 'east';
            $chains = (int) (collect($this->factsOf('chain_count'))->firstWhere('subject', $id)['number'] ?? ($this->hasGeography($id, 'parallel_chains') ? 2 : 1));
            $fixedCount = collect($this->factsOf('island_count'))->contains('subject', $id);
            $this->windingIslands($id, $group, $point, $direction, $chains, $fixedCount ? $count : null);

            return;
        }
        if ($this->hasGeography($id, 'dominant', 'central_island') && $count > 1 && $count <= 16) {
            // One large remnant, with separated smaller fragments around it.
            $members = [$this->islandMember('terrace', $point['x'], $point['y'], 0.63 * $r, 0.36)];
            for ($i = 0; $i < $count - 1; $i++) {
                $angle = M_PI * 2 * ($i + 0.25) / ($count - 1);
                $members[] = $this->islandMember('ria', $point['x'] + cos($angle) * $r * 0.8, $point['y'] + sin($angle) * $r * 0.8,
                    min(0.115, 0.6 * sin(M_PI / max(2, $count - 1))) * $r * (0.78 + 0.22 * cos($i * 4)));
            }
            $group['members'] = $members;
            $group['morphology'] = 'fragments';
        }
        if ($this->hasGeography($id, 'sheltered_water') && $count === 3) {
            $group['morphology'] = 'sheltered';
            $group['members'] = [];
            foreach ([[0.43, 0.02, 0.45], [-0.47, -0.42, 0.29], [-0.45, 0.45, 0.315]] as [$x, $y, $size]) {
                $group['members'][] = $this->islandMember('terrace', $point['x'] + $x * $r, $point['y'] + $y * $r, $size * $r, M_PI / 2);
            }
        }
    }

    private function windingIslands(int $id, array &$group, array $point, string $direction, int $chains, ?int $count): void
    {
        if ($chains < 1 || $chains > 8 || ($count !== null && $count < $chains)) {
            $this->report['unsupported'][] = $this->nameOf($id).' has more chains than can be drawn separately.';

            return;
        }
        $angle = $this->islandBearing($direction);
        $length = min($point['r'], $point['x'] - 32, self::W - $point['x'] - 32, $point['y'] - 32, self::H - $point['y'] - 32);
        $r = max(8., $length);
        foreach ($this->landmasses as $mass) {
            if ($mass['realm'] !== $this->projection || $mass['role'] !== 'seam-continent') {
                continue;
            }
            $inset = 1.10 * $mass['anchor']['depth'] + 36;
            $point['y'] = max($inset + $r, min(self::H - $inset - $r, $point['y']));
            $this->at[$id]['y'] = round($point['y'], 2);
        }
        // Offset every strand along a common curved centreline. The passage
        // shares that exact curve so it never crosses sides as the chain bends.
        $curve = function (float $t, float $offset) use ($point, $r, $angle): array {
            $u = (2 * $t - 1) * $r;
            $w = $r * (0.16 * sin(2 * M_PI * $t + 0.5) - 0.13 * cos(M_PI * $t)) + $offset;
            $heading = $angle + atan(0.16 * M_PI * cos(2 * M_PI * $t + 0.5) + 0.065 * M_PI * sin(M_PI * $t));

            return [round($point['x'] + $u * cos($angle) - $w * sin($angle), 2),
                round($point['y'] + $u * sin($angle) + $w * cos($angle), 2), $heading];
        };
        $group['morphology'] = $chains > 1 ? 'parallel' : 'chain';
        $group['members'] = [];

        if ($chains === 2 && $this->hasGeography($id, 'navigable_passage')) {
            for ($i = 0; $i <= 32; $i++) {
                $group['passage'][] = array_slice($curve($i / 32, 0.), 0, 2);
            }
        }
        $strandGap = 0.94 * $r / $chains;
        for ($strand = 0; $strand < $chains; $strand++) {
            $offset = ($strand - ($chains - 1) / 2) * $strandGap;
            $n = $count === null ? 6 : intdiv($count, $chains) + (int) ($strand < $count % $chains);
            $step = 2 * $r / $n;
            for ($i = 0; $i < $n; $i++) {
                $phase = $this->hasGeography($id, 'staggered') && $strand % 2 ? 0.24 : 0.;
                $t = ($i + 0.44 + $phase) / $n;
                [$x, $y, $heading] = $curve($t, $offset);
                $kind = match (true) {
                    $strand === $chains - 1 && $this->hasGeography($id, 'rocky') => 'rock',
                    $strand === 0 && $this->hasGeography($id, 'lagoon') => 'lagoon',
                    default => 'barrier',
                };
                $size = min(0.365 * $step, 0.31 * $strandGap) * (0.83 + 0.16 * sin(5 * $i + $strand));
                $group['members'][] = $this->islandMember($kind, $x, $y, $size, $heading) + ['tag' => 'chain-'.($strand + 1)];
            }
            if (! $count && $this->hasGeography($id, 'shrinking_islets')) {
                for ($i = 0; $i < 12; $i++) {
                    [$x, $y] = $curve(0.83 + ($i % 6) * 0.047, $offset + (1 + intdiv($i, 6)) * $strandGap * ($offset < 0 ? -0.23 : 0.23));
                    $group['members'][] = $this->islandMember('rock', $x, $y, $r * (0.033 - $i % 6 * 0.002), $heading);
                }
            }
        }
    }

    private function applyGroupCounts(int $id): void
    {
        $members = [];
        $point = $this->at[$id];
        $countsByType = collect($this->factsAbout($id))->whereIn('type', ['continent_count', 'island_count'])->groupBy('type');
        $continental = $countsByType->get('continent_count', collect())->pluck('number')->unique();
        $islands = $countsByType->get('island_count', collect())->pluck('number')->unique();
        if ($continental->count() === 1 && $islands->count() === 2 && $islands->max() === $islands->min() + $continental->first()) {
            $islands = collect([$islands->min()]);
        }
        if ($continental->count() === 1 && $islands->count() === 1 && $islands->first() > $continental->first()) {
            $total = $countsByType->get('island_count')->where('number', $islands->first())->contains(fn ($fact) => preg_match('/\b(?:total|together|overall|in all)\b/iu', $fact['quote']));
            if ($total) {
                $islands = collect([$islands->first() - $continental->first()]);
            }
        }
        foreach (['continent_count' => $continental, 'island_count' => $islands] as $type => $counts) {
            if ($counts->isEmpty()) {
                continue;
            }
            $count = (int) $counts->first();
            if ($counts->count() > 1 || $count <= 0 || $count > 600) {
                $this->report['unsupported'][] = $this->nameOf($id).' has conflicting counts or exceeds the available scatter positions.';

                continue;
            }
            if ($this->hasGeography($id, 'closed_route', 'oval_route', 'shared_route')) {
                $major = $type === 'continent_count' || $continental->isEmpty();
                array_push($members, ...$this->orbitMembers($point, $count, $major, $id));

                continue;
            }
            // Equal-area spiral guarantees all stated islands get a site, even
            // when random scatter might run out of room before the last one.
            $n = $count + count($members);
            $r = max(3., $point['r'] * min(0.35, 0.45 / sqrt($n)));
            for ($i = $n - $count; $i < $n; $i++) {
                $angle = $i * M_PI * (3 - sqrt(5));
                $offset = $point['r'] * 0.82 * sqrt(($i + 0.3) / $n);
                $members[] = $this->islandMember('high', $point['x'] + $offset * cos($angle), $point['y'] + $offset * sin($angle), $r, $angle);
            }
        }
        if ($members) {
            if (isset($members[0]['orbit'])) {
                $this->landmasses[$this->slug($id)]['morphology'] = 'orbit';
                $this->landmasses[$this->slug($id)]['behaviour'] = 'orbit';
            }
            $this->landmasses[$this->slug($id)]['members'] = $members;
            $this->checks[] = ['id' => 'count-'.$this->slug($id), 'type' => 'projection', 'realm' => $this->projection, 'subject' => $this->slug($id), 'label' => $this->nameOf($id).' · group size', 'rule' => $this->ruleOf([$id]), 'count' => array_sum(array_column($members, 'count'))];
        }
    }

    private function orbitMembers(array $point, int $count, bool $major, int $id): array
    {
        $members = [];
        $width = min($point['x'], self::W - $point['x']) * ($major ? 0.65 : 0.90);
        $height = min($point['y'], self::H - $point['y']) * ($major ? 0.58 : 0.86);
        $gap = (int) $this->hasGeography($id, 'route_gap');
        $slots = $count + $gap;
        $radius = min($height * 0.23, M_PI * $height / $slots * 0.60);
        $route = ['cx' => $point['x'], 'cy' => $point['y'], 'rx' => round($width, 2), 'ry' => round($height, 2),
            'reverses' => $this->hasGeography($id, 'reversing_route'), 'gap' => (bool) $gap];
        foreach (range(0, $count - 1) as $index) {
            $angle = 2 * M_PI * ($index + ($major ? 0.25 : 0.65)) / $slots;
            $x = round($point['x'] + $width * cos($angle));
            $y = round($point['y'] + $height * sin($angle));
            $size = max(6, round($radius * ($major ? 1 : 0.31)));
            $members[] = $this->islandMember($major ? 'high-main' : 'ria', $x, $y, $size)
                + ['orbit' => $route + ['angle' => round($angle, 8)], 'tag' => $major ? 'major' : 'minor'];
        }

        return $members;
    }
}
