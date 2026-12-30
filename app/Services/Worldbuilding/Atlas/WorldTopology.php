<?php

namespace App\Services\Worldbuilding\Atlas;

/** Entry ids are identities. Membership edges select projections, never new entries. */
final class WorldTopology
{
    private const CONTAINMENT = ['inside', 'part_of', 'member_of', 'shared_between', 'direction_in'];

    /** An offshore island inside a physical coastline needs water within
     * the host footprint. Territorial membership alone gives no such shape.
     * Run on each projection after filtering time, space and layer. */
    public static function shelteredIslands(array $places, array $facts): array
    {
        $offshore = $enclosed = [];
        foreach ($facts as $fact) {
            $subject = $fact['subject'];
            $object = $fact['object'];
            switch ($fact['relation'] ?? $fact['type']) {
                case 'offshore_of':
                    $offshore[$subject][$object] = true;
                    break;
                case 'inside':
                    $enclosed[$subject][$object] = true;
                    break;
                case 'surrounds':
                    $enclosed[$object][$subject] = true;
                    break;
            }
        }
        $bays = [];
        foreach ($offshore as $island => $hosts) {
            if (($places[$island]['kind'] ?? null) !== 'island') {
                continue;
            }
            foreach (array_intersect_key($hosts, $enclosed[$island] ?? []) as $host => $_) {
                if (($places[$host]['nature'] ?? null) === 'physical' && in_array($places[$host]['kind'], ['continent', 'supercontinent'], true)) {
                    $bays[$island][] = $host;
                }
            }
        }

        return $bays;
    }

    public function resolve(array $places, array $facts, string $world): array
    {
        $spaces = $parents = $relative = $layers = $explicit = $crossings = $links = $inactive = $ambiguous = [];
        $current = $review = $detached = [];
        foreach ($places as $id => $place) {
            if (in_array($place['kind'], ['continent', 'supercontinent'], true) && preg_match('/\bdetached\b/iu', $place['quote'])) {
                $detached[$id] = true;
            }
        }
        $reversed = $this->reversedClaims($facts);
        $relativePhrases = $bearings = [];
        foreach ($facts as $fact) {
            if ($fact['type'] === 'direction_from' && ($fact['state'] ?? 'current') === 'current' && ($fact['confidence'] ?? 'certain') === 'certain') {
                $bearings[$fact['subject']][$fact['object']][$fact['space'] ?? 0][$fact['layer'] ?? ''][$fact['value']] = true;
            }
        }
        $scopedLayers = false;
        $attributes = [];
        foreach ($facts as $index => $fact) {
            if (isset($reversed[$index])) {
                continue;
            }
            $id = $fact['subject'];
            $host = $fact['object'];
            if (($fact['state'] ?? 'current') !== 'current' || ($fact['confidence'] ?? 'certain') !== 'certain') {
                if (in_array($fact['type'], self::CONTAINMENT, true)) {
                    $ambiguous[$id] = true;
                }

                continue;
            }
            if ($fact['type'] === 'inside' && $host && isset($places[$id], $places[$host])
                && ! str_contains(mb_strtolower($fact['quote']), mb_strtolower($places[$id]['name']))
                && preg_match('/\bhere\b/iu', $fact['quote'])
                && collect($facts)->contains(fn ($reverse) => $reverse['subject'] === $host && $reverse['object'] === $id
                    && ($reverse['state'] ?? 'current') === 'current' && ($reverse['confidence'] ?? 'certain') === 'certain'
                    && $reverse['record'] !== $fact['record'] && in_array($reverse['type'], self::CONTAINMENT, true))) {
                $review[] = [$id, 'The local reference does not identify this place as the contained feature. Another record describes the reverse relationship.', $fact];

                continue;
            }
            if ($fact['type'] === 'geography' && $fact['value'] === 'submerged' && preg_match('/\bsurface[ _-]+water\b/iu', $fact['quote'])
                && ! preg_match('/\b(?:submerged|underwater|undersea)\b/iu', $fact['quote'])) {
                $review[] = [$id, 'The quoted water is on the surface. The submerged classification needs review.', $fact];

                continue;
            }
            // A verbatim bearing fragment ending in the named reference
            // can expose a reversed model reading. Retain both for review.
            if ($fact['type'] === 'direction_from' && $host && isset($places[$host])
                && $fact['record'] === 'entry:'.$id
                && preg_match('/^(north|south|east|west|northeast|northwest|southeast|southwest) of (?:and separate from )?(?:the )?'.preg_quote($places[$host]['name'], '/').'\.?$/iu', trim($fact['quote']), $bearing)
                && strtolower($bearing[1]) !== $fact['value']) {
                $review[] = [$id, 'The extracted bearing differs from the explicit direction in the source. The chart follows the quoted direction.', $fact];
                $fact['value'] = strtolower($bearing[1]);
                $fact['derived'] = 'quoted bearing';
            }
            // A separate landmass described relative to a larger one is not its interior.
            if (isset($detached[$id]) && $fact['type'] === 'direction_in'
                && in_array($places[$host]['kind'] ?? null, ['sea', 'region', 'continent', 'supercontinent'], true)) {
                $fact['type'] = 'direction_from';
            }
            if ($fact['type'] === 'direction_in' && ! $host && preg_match('/\b(?:bridge|road|port|pass) on (?:its|the) [a-z]+ (?:edge|side|coast)/iu', $fact['quote'])) {
                $review[] = [$id, 'The stated side belongs to a local feature, so it cannot place the entire region.', $fact];

                continue;
            }
            if ($fact['type'] === 'direction_in' && in_array($places[$id]['kind'] ?? null, ['ocean', 'sea', 'bay'], true)
                && preg_match('/\b(?:off|external|borders)\b/iu', $fact['quote'])) {
                $fact['type'] = 'direction_from';
            }
            if ($fact['type'] === 'direction_from' && isset($places[$id], $places[$host])
                && ! str_contains(mb_strtolower($fact['quote']), mb_strtolower($places[$id]['name']))
                && preg_match('/^'.preg_quote($places[$host]['name'], '/').'\s+(?:is|lies|stands)\s+'.preg_quote($fact['value'], '/').' of\s/iu', trim($fact['quote']))) {
                $review[] = [$id, 'The quoted reference is itself the subject of this bearing. Check the other endpoint.', $fact];

                continue;
            }
            if (($places[$id]['kind'] ?? null) === 'supercontinent' && $fact['type'] === 'direction_from'
                && ! str_contains(mb_strtolower($fact['quote']), mb_strtolower($places[$id]['name']))
                && collect($facts)->contains(fn ($other) => $other['type'] === 'direction_from' && $other['object'] === $host && $other['subject'] !== $id && $other['quote'] === $fact['quote'])) {
                $review[] = [$id, 'A bearing between two regions was also assigned to their entire landmass. Only the regional bearing is used.', $fact];

                continue;
            }
            // A bearing from a reference does not establish containment or a world quadrant.
            $sameBearing = isset($bearings[$id][$host][$fact['space'] ?? 0][$fact['layer'] ?? ''][$fact['value']]);
            $distanceBearing = preg_match('/\b[0-9.,]+\s*(?:km|mi|kilomet(?:er|re)s?|miles?)\s+'.preg_quote((string) $fact['value'], '/').' of\b/iu', $fact['quote']);
            $within = $sameBearing && preg_match('/\b(?:in|within|occupies|covers|dominates) (?:the )?'.preg_quote((string) $fact['value'], '/').' of\b/iu', $fact['quote']);
            if ($within && $fact['type'] === 'direction_from') {
                continue;
            }
            if (! $within && $fact['type'] === 'direction_in' && $fact['value'] !== 'centre'
                && preg_match('/\b'.preg_quote($fact['value'], '/').'\s+'.(($sameBearing || $distanceBearing) ? '(?:from|of)' : 'from').'\b/iu', $fact['quote'])) {
                $relativePhrases[] = $fact;

                continue;
            }
            if ($fact['type'] === 'geography') {
                $attributes[$id][$fact['value']] = true;
            }
            // Some readers return a named route and both of its endpoints.
            // Split the route only when the source itself identifies both ends.
            if ($fact['type'] === 'connection' && $fact['second_object']) {
                $via = (int) str_replace('entry:', '', $fact['record']);
                $ends = array_values(array_diff([$id, $host, $fact['second_object']], [$via]));
                if ($via !== $fact['second_object'] && count($ends) === 2 && $ends[0] !== $ends[1] && isset($places[$via])
                    && collect($ends)->every(fn ($end) => isset($places[$end]) && mb_stripos($fact['quote'], $places[$end]['name']) !== false)) {
                    foreach ($ends as $end) {
                        $current[] = [...$fact, 'subject' => $via, 'object' => $end, 'second_object' => null];
                        if ($fact['value'] === 'realm_crossing') {
                            $crossings[$via][$end] = $crossings[$end][$via] = true;
                        }
                    }
                    if ($fact['value'] !== 'realm_crossing') {
                        $current[] = [...$fact, 'type' => 'between', 'subject' => $via, 'object' => $ends[0], 'second_object' => $ends[1], 'value' => null, 'derived' => true];
                    }

                    continue;
                }
            }
            $current[] = $fact;
            if (isset($fact['space']) && $fact['space'] !== $id) {
                $explicit[$id][$fact['space']] = true;
            }
            if (isset($fact['layer']) && in_array($fact['type'], ['adjacent_to', 'connection', 'above', 'below', 'overlaps'], true)) {
                // A connection, neighbour or vertical reference can be on another layer.
                // Only the place or a membership assertion establishes a manifestation.
                $scopedLayers = true;
            } elseif (isset($fact['layer']) && $fact['type'] === 'elevation' && in_array($places[$id]['kind'] ?? null, ['continent', 'supercontinent'], true)
                && ! isset($places[$id]['layer']) && preg_match('/\b(?:settlements?|cities|tunnels?|caves?)\b/iu', $fact['quote'])) {
                $review[] = [$id, 'Depth describes a local feature. The whole landmass has not been moved to that depth.', $fact];
            } elseif (isset($fact['layer'])) {
                $layers[$id][$fact['space'] ?? 0][$fact['layer']] = true;
                $scopedLayers = true;
            }
            if (in_array($fact['type'], self::CONTAINMENT, true) && $host !== null) {
                $parents[$id][$host] = true;
                if ($fact['type'] === 'shared_between') {
                    $parents[$id][$fact['second_object']] = true;
                }
            }
            if (in_array($fact['type'], ['above', 'below', 'between', 'direction_from', 'adjacent_to', 'distance_from', 'distance_km', 'offshore_of', 'overlaps', 'crosses'], true)) {
                foreach (array_filter([$host, $fact['second_object']]) as $other) {
                    $relative[$id][$other] = true;
                }
            }
            if ($fact['type'] === 'connection' && $fact['value'] === 'realm_crossing') {
                $crossings[$id][$host] = $crossings[$host][$id] = true;
            }
        }
        $project = $scopedLayers || $ambiguous !== [] || collect($current)->contains(fn ($fact) => in_array($fact['type'], ['continent_count', 'island_count', 'position', 'movement', 'shared_between', 'overlaps', 'surrounds', 'crosses'], true) || ($fact['type'] === 'geography' && in_array($fact['value'], ['polar_continuity', 'island_region'], true)));
        foreach ($places as $id => $place) {
            if (($place['state'] ?? 'current') !== 'current') {
                $inactive[$id] = $place['state'];
                $project = true;

                continue;
            }
            // Older readings have no space role. A region at a realm crossing that
            // encloses physical land supplies a frame of reference for that land.
            $frame = ! isset($place['space']) && isset($crossings[$id]) && $place['kind'] === 'region'
                && collect($parents)->contains(fn ($hosts, $child) => isset($hosts[$id]) && in_array($places[$child]['kind'] ?? null, ['continent', 'archipelago', 'island', 'supercontinent'], true));
            // An ordinary geographic host can have an interior without its own coordinate frame.
            $traits = $attributes[$id] ?? [];
            $local = isset($traits['local_feature']) || (isset($traits['archipelago'], $traits['airborne']) && ! empty($parents[$id]));
            $hostsPlaces = collect($parents)->contains(fn ($hosts) => isset($hosts[$id]));
            $declared = isset($traits['independent_space']) || (($place['space'] ?? false) && ! $local);
            $body = in_array($place['kind'], ['moon', 'planet', 'star'], true);
            $namedSpace = in_array($place['kind'], ['space', 'dimension', 'realm', 'plane'], true);
            // Spatial independence needs a geographical witness. Independence of
            // government, a detached coast or a distant celestial body is insufficient.
            $independent = $declared && ! $body && ((count($crossings[$id] ?? []) >= 2 && $hostsPlaces)
                || preg_match('/\b(?:realm|plane|dimension|pocket universe|independent (?:geograph\w*|space)|separate (?:world|space))\b/iu', $place['quote'])
                || collect($current)->contains(fn ($f) => $f['subject'] === $id && $f['type'] === 'geography' && $f['value'] === 'independent_space'
                    && preg_match('/\b(?:realm|plane|dimension|world|space|universe)\b/iu', $f['quote'])));
            if ($frame || $namedSpace || ($body && $hostsPlaces) || $independent) {
                $spaces[$id] = $place['name'];
            } elseif ($declared && ! $body) {
                $review[] = [$id, 'The reading suggests an independent space. Its evidence only establishes a local feature. Review the proposed membership.', $place];
            }
            if (! isset($place['layer']) && isset($traits['subterranean']) && ! isset($traits['airborne'])) {
                $layers[$id][0]['underground'] = true;
                $project = true;
            }
            if (! isset($place['layer']) && $place['kind'] !== 'ocean' && isset($traits['submerged']) && ! isset($traits['airborne'])) {
                $layers[$id][0]['undersea'] = true;
                $project = true;
            }
            if (isset($place['layer'])) {
                $layer = $place['layer'];
                if (in_array($place['kind'], ['sea', 'ocean', 'lake', 'river'], true) && preg_match('/^surface[ _-]+waters?$/iu', $layer)) {
                    $layer = 'surface';
                }
                $layers[$id][0][$layer] = true;
                $project = $project || ! in_array($place['layer'], ['surface', 'underground', 'sky', 'undersea'], true);
            }
            $project = $project || (! empty($place['motion']) && $place['motion'] !== 'fixed') || ($place['layer'] === 'undersea' && isset($place['space'])) || isset($layers[$id]) && count($layers[$id][0] ?? []) > 1;
        }
        $project = $project || $spaces !== [] || $explicit !== [] || self::shelteredIslands($places, $current) !== [];
        foreach ($explicit as $scopes) {
            foreach (array_keys($scopes) as $id) {
                if (isset($places[$id]) && ! isset($inactive[$id])) {
                    $spaces[$id] = $places[$id]['name'];
                }
            }
        }
        if (! $spaces && ! $explicit) {
            $spaces = [0 => $world];
        }
        // A section through a body of water belongs on its own chart as well as
        // on any local chart. A shipping connection alone does not put land underwater.
        $marine = [];
        foreach ($current as $fact) {
            $owner = (int) str_replace('entry:', '', $fact['record']);
            if (! isset($spaces[$owner]) || ! in_array($places[$owner]['kind'] ?? null, ['ocean', 'sea', 'lake'], true)) {
                continue;
            }
            if ($fact['type'] === 'connection' && $fact['second_object'] === $owner) {
                foreach ([$fact['subject'], $fact['object']] as $end) {
                    if (($places[$end]['layer'] ?? null) === 'undersea') {
                        $marine[$end][$owner] = true;
                    }
                }
            }
            if (! in_array($fact['type'], ['above', 'below'], true)) {
                continue;
            }
            foreach ([$fact['subject'], $fact['object']] as $end) {
                $level = $places[$end]['layer'] ?? null;
                if (in_array($level, ['undersea', 'underground'], true) || ($places[$end]['kind'] ?? null) === 'sea') {
                    $marine[$end][$owner] = true;
                }
            }
        }
        foreach ($crossings as $via => $ends) {
            $frames = array_intersect_key($ends, $spaces);
            // A crossing alone does not imply shared water. A place explicitly
            // contained by both shores and the medium supplies the second witness.
            if (isset($spaces[$via]) && in_array($places[$via]['kind'], ['ocean', 'sea', 'lake'], true)) {
                foreach ($parents as $child => $containers) {
                    if (isset($containers[$via]) && ! isset($inactive[$child])) {
                        $explicit[$via] = ($explicit[$via] ?? []) + array_intersect_key($containers, $frames);
                    }
                }
            }
            if (count($frames) > 1 && ! isset($spaces[$via]) && ! isset($places[$via]['space'])) {
                $explicit[$via] = $frames;
            }
        }
        [$members, $cycles] = $this->resolveMemberships($places, $spaces, $parents, $explicit, $relative, $inactive, $ambiguous);
        foreach ($marine as $id => $waters) {
            if (! isset($places[$id]) || isset($inactive[$id]) || isset($cycles[$id])) {
                continue;
            }
            $members[$id] = ($members[$id] ?? []) + $waters;
            foreach ($waters as $water => $_) {
                $layers[$id][$water] ??= ['undersea' => true];
            }
        }
        $views = $unplaced = [];
        foreach ($places as $id => $place) {
            if (isset($inactive[$id])) {
                $unplaced[$id] = 'Outside the current snapshot ('.$inactive[$id].').';

                continue;
            }
            if (isset($cycles[$id])) {
                continue;
            }
            if (isset($spaces[$id])) {
                // An independent medium can itself be present in other frames.
                if (! in_array($place['kind'], ['ocean', 'sea', 'lake', 'region', 'archipelago', 'island', 'continent'], true)) {
                    continue;
                }
                $external = array_intersect_key(($parents[$id] ?? []) + ($explicit[$id] ?? []), $spaces);
                unset($external[$id]);
                if (! $external) {
                    continue;
                }
                $members[$id] += $external;
            }
            if (in_array($place['kind'], ['world', 'star', 'moon', 'planet'], true)) {
                continue;
            }
            if (empty($members[$id]) || $place['layer'] === 'other_plane') {
                $unplaced[$id] = isset($cycles[$id]) ? 'Circular containment.' : (! empty($parents[$id]) ? 'Unresolved spatial parent.' : 'No unambiguous space identified.');

                continue;
            }
            foreach (array_keys($members[$id]) as $space) {
                if ($space === $id) {
                    continue;
                }
                $levels = $layers[$id][$space] ?? $layers[$id][0] ?? [];
                $ancestors = $parents[$id] ?? [];
                $seen = [];
                while (! $levels && $ancestors) {
                    $next = [];
                    foreach (array_keys($ancestors) as $host) {
                        $seen[$host] = true;
                        if (! isset($members[$host][$space])) {
                            continue;
                        }
                        $levels += ($layers[$host][$space] ?? []) + ($layers[$host][0] ?? []);
                        $next += $parents[$host] ?? [];
                    }
                    $ancestors = array_diff_key($next, $seen);
                }
                if (! $levels) {
                    $levels = ['surface' => true];
                }
                foreach (array_keys($levels) as $level) {
                    $views[$space][$level][$id] = true;
                }
            }
        }
        foreach ($current as $fact) {
            if ($fact['type'] !== 'connection') {
                continue;
            }
            $a = $fact['subject'];
            $b = $fact['object'];
            if ($a === $b) {
                continue;
            }
            // A route into shared water does not grant passage to every other space.
            if ($fact['value'] !== 'realm_crossing' && array_intersect_key($members[$a] ?? [], $members[$b] ?? [])) {
                continue;
            }
            foreach (array_keys($members[$a] ?? []) as $from) {
                foreach (array_keys($members[$b] ?? []) as $to) {
                    if ($from === $to) {
                        continue;
                    }
                    $links[min($from, $to).'-'.max($from, $to)] ??= ['from' => 's'.$from, 'to' => 's'.$to, 'name' => ($places[$a]['name'] ?? '').' ↔ '.($places[$b]['name'] ?? '')];
                }
            }
        }
        foreach ($cycles as $id => $_) {
            $unplaced[$id] = 'Circular containment.';
        }
        $project = $project || $cycles !== [];
        $origins = [];
        foreach ($members as $id => $frames) {
            foreach ($frames as $space => $_) {
                $origins[$id][$space] = match (true) {
                    $id === $space => 'space',
                    isset($marine[$id][$space]) => 'water column described in this space',
                    isset($parents[$id][$space]) => 'explicit membership',
                    isset($explicit[$id][$space]) => 'scope or shared crossing',
                    isset($parents[$id]) => 'inherited containment',
                    $space === 0 => 'single world',
                    default => 'relative reference',
                };
            }
        }
        $graph = ['nodes' => $places, 'facts' => $facts, 'spaces' => $spaces, 'membershipSources' => $origins, 'memberships' => array_map('array_keys', $members), 'parents' => array_map('array_keys', $parents), 'links' => array_values($links)];
        ksort($views);

        return compact('review', 'graph', 'current', 'project', 'views', 'unplaced', 'reversed', 'relativePhrases');
    }

    /** Resolve the full containment graph before using weaker relative evidence. */
    private function resolveMemberships(array $places, array $spaces, array $parents, array $explicit, array $relative, array $inactive, array $ambiguous): array
    {
        $members = [];
        if (isset($spaces[0])) {
            $members[0] = [0 => true];
        }
        $cycles = [];
        $path = [];
        $visit = function (int $id) use (&$visit, &$members, &$cycles, &$path, $spaces, $explicit, $parents, $inactive, $places, $ambiguous) {
            if (isset($path[$id])) {
                $cycles += array_slice($path, array_search($id, array_keys($path), true), null, true);

                return [];
            }
            if (isset($members[$id])) {
                return $members[$id];
            }
            if (isset($inactive[$id]) || ! isset($places[$id])) {
                return [];
            }
            $path[$id] = true;
            $direct = ($explicit[$id] ?? []) + array_intersect_key($parents[$id] ?? [], $spaces);
            $inherited = [];
            foreach (array_keys($parents[$id] ?? []) as $host) {
                $inherited += $visit($host);
            }
            unset($path[$id]);
            if (isset($cycles[$id])) {
                return [];
            }
            // Visit space parents for cycle detection without inheriting their coordinates.
            if (isset($spaces[$id])) {
                return $members[$id] = [$id => true];
            }
            if ($direct) {
                return $members[$id] = array_diff_key(array_intersect_key($direct, $spaces), $cycles);
            }
            if (! $inherited && isset($spaces[0]) && empty($parents[$id]) && ! isset($ambiguous[$id])) {
                $inherited = [0 => true];
            }

            return $members[$id] = $inherited;
        };
        foreach (array_keys($places) as $id) {
            $visit($id);
        }
        foreach ($members as $id => $resolved) {
            $members[$id] = array_diff_key($resolved, $cycles);
        }
        // Infer through local references only when they converge on one space.
        do {
            $changes = [];
            foreach ($places as $id => $place) {
                if (! empty($members[$id]) || isset($ambiguous[$id]) || isset($cycles[$id]) || isset($inactive[$id]) || isset($explicit[$id])) {
                    continue;
                }
                $possible = [];
                foreach (array_keys($parents[$id] ?? $relative[$id] ?? []) as $other) {
                    $possible += $members[$other] ?? [];
                }
                if (count($possible) === 1) {
                    $changes[$id] = $possible;
                }
            }
            $members = $changes + $members;
        } while ($changes);

        return [$members, $cycles];
    }

    /** When one passage was read in both directions, a second source can disambiguate it. */
    private function reversedClaims(array $facts): array
    {
        $sources = $quotes = $claims = $reversed = [];
        foreach ($facts as $index => $fact) {
            if (! in_array($fact['type'], self::CONTAINMENT, true) || ! $fact['object']
                || ($fact['state'] ?? 'current') !== 'current' || ($fact['confidence'] ?? 'certain') !== 'certain') {
                continue;
            }
            $scope = json_encode([$fact['space'] ?? null, $fact['layer'] ?? null]);
            $forward = $scope.'|'.$fact['subject'].'|'.$fact['object'];
            $reverse = $scope.'|'.$fact['object'].'|'.$fact['subject'];
            $passage = $fact['record'].'|'.$fact['quote'];
            $sources[$forward][$fact['record']] = true;
            $quotes[$forward][$passage] = true;
            $claims[$index] = [$forward, $reverse, $passage];
        }
        foreach ($claims as $index => [$forward, $reverse, $passage]) {
            if (count($sources[$forward]) === 1 && count($sources[$reverse] ?? []) > 1 && isset($quotes[$reverse][$passage])) {
                $reversed[$index] = $facts[$index];
            }
        }

        return $reversed;
    }
}
