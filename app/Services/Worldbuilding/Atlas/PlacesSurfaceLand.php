<?php

namespace App\Services\Worldbuilding\Atlas;

trait PlacesSurfaceLand
{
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
        foreach ($this->ancestorsOf($id) as $parent) {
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

    /** The selected local host chain may be arbitrarily deep. Stop on a repeated identity. */
    private function ancestorsOf(int $id): iterable
    {
        $seen = [$id => true];
        while (isset($this->parent[$id])) {
            $id = $this->parent[$id];
            if (isset($seen[$id])) {
                return;
            }
            $seen[$id] = true;
            yield $id;
        }
    }

    private function layerOf(int $id): string
    {
        if (isset($this->places[$id]['layer'])) {
            return $this->places[$id]['layer'];
        }
        foreach ($this->ancestorsOf($id) as $parent) {
            if (isset($this->places[$parent]['layer'])) {
                return $this->places[$parent]['layer'];
            }
        }

        // Legacy placement convention. WorldTopology resolves projection membership separately.
        return 'surface';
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

    /** Later latitude and relative alignment steps can undo the initial fit.
     * Keep connected parts together when fitting each final envelope.
     */
    private function fitFinalAnchors(array $tops): void
    {
        $groups = collect($tops)->groupBy(fn ($id) => $this->groupOf[$id] ?? $id);
        foreach ($groups as $parts) {
            $dx = $dy = 0;
            foreach ($parts as $id) {
                $at = $this->at[$id];
                $mx = 1.45 * $at['r'] + self::MARGIN;
                $my = 1.15 * $at['r'] + self::MARGIN;
                $dx += max($mx, min(self::W - $mx, $at['x'] + $dx)) - ($at['x'] + $dx);
                $dy += max($my, min(self::H - $my, $at['y'] + $dy)) - ($at['y'] + $dy);
            }
            foreach ($parts as $id) {
                $this->at[$id]['x'] = round($this->at[$id]['x'] + $dx, 1);
                $this->at[$id]['y'] = round($this->at[$id]['y'] + $dy, 1);
            }
        }
    }

    /** A projecting coast can occupy water that was free in the first layout.
     * Slide independent neighbours only. The grouped mainland stays intact.
     */
    private function clearContinentalExtensions(array $tops): void
    {
        $coasts = [];
        foreach ($tops as $id) {
            $def = $this->landmasses[$this->slug($id)];
            if ($def['role'] !== 'continent') {
                continue;
            }
            $anchor = $def['anchor'];
            $coasts[$id][] = [$anchor['x'], $anchor['y'], $anchor['rx'], $anchor['ry']];
            foreach ($def['terrainRegions'] ?? [] as $part) {
                $coasts[$id][] = [$anchor['x'] + $part['offset'][0], $anchor['y'] + $part['offset'][1], $part['rx'], $part['ry']];
            }
        }

        foreach ($coasts as $id => $shapes) {
            if (count($shapes) > 1 || $this->isPortion($id) || collect($this->bridges)->contains('self', $id)) {
                continue;
            }
            [$cx, $cy, $rx, $ry] = $shapes[0];
            $others = $coasts;
            unset($others[$id]);
            $obstacles = array_merge(...array_values($others));
            $r = $this->at[$id]['r'];
            $mx = $r * 1.45 + self::MARGIN;
            $my = $r * 1.15 + self::MARGIN;
            $equator = in_array($id, $this->equatorial, true);
            for ($step = 0; $step < 500; $step++) {
                $angle = $step * 2.399963;
                $distance = 24 * sqrt($step);
                $x = round($cx + $distance * cos($angle), 1);
                $y = $equator ? $cy : round($cy + $distance * sin($angle), 1);
                if ($x < $mx - 0.1 || $x > self::W - $mx + 0.1 || $y < $my - 0.1 || $y > self::H - $my + 0.1) {
                    continue;
                }
                foreach ($obstacles as [$ox, $oy, $width, $height]) {
                    if (hypot(($x - $ox) / ($rx + $width + 60), ($y - $oy) / ($ry + $height + 60)) < 1) {
                        continue 2;
                    }
                }
                if ($step > 0) {
                    $this->at[$id]['x'] = $x;
                    $this->at[$id]['y'] = $y;
                    $coasts[$id][0] = [$x, $y, $rx, $ry];
                    $this->addLandmass($id, reposition: true);
                }

                break;
            }
        }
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
        foreach ($this->ancestorsOf($id) as $node) {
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
}
