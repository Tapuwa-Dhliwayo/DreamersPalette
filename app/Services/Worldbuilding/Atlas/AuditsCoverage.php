<?php

namespace App\Services\Worldbuilding\Atlas;

use App\Models\World;

trait AuditsCoverage
{
    private const HOSTS = ['inside', 'member_of', 'part_of', 'embedded_in', 'shared_between', 'direction_in'];

    private const LENGTH = '\d[\d,. ]*\s*[-–—]?\s*(?:km|kilometres?|kilometers?|miles?|metres?|meters?|m|mi)(?![\pL\pN²]|\s*\/)';

    private const AREA = '\d[\d,. ]*\s*(?:(?:square|sq\.?)\s*(?:km|miles?|kilometres?|kilometers?|metres?|meters?)|(?:km|m)\s*(?:²|2|\^2)|hectares?)';

    private const DURATION = '\b(?:\d[\d,. ]*|an?|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|half|several)\s*[-–—]?\s*(?:hours?|hrs?|minutes?|mins?|days?)\b';

    /** Account for each source and surface any evidence still awaiting an author or an updated reading. */
    public function coverageAudit(World $world): array
    {
        $canon = $this->records($world);
        $stored = $world->geographyRecords()->get()->keyBy('record_key');
        $names = $this->namesIndex($canon['index']);
        $pending = $issues = $locations = $reviewed = $unread = [];
        foreach ($canon['records'] as $key => $source) {
            $record = $stored->get($key);
            if (! $record?->isRead() || ! $this->hasPrimary($record, $source, $names)) {
                $unread[] = $key;

                continue;
            }
            $reading = $record->extraction;
            $gaps = $this->coverageGaps($source, $reading, $canon, true);

            // An older supplement can resolve an audit issue while its primary still needs a new review.
            $needsReview = isset($reading['coverage']) ? $this->needsCoverage($source, $reading, $canon) : $gaps !== [];
            if ($needsReview) {
                $pending[] = $key;
            }
            if (isset($reading['coverage'])) {
                $reviewed[] = $key;
            }
            $place = $reading['places'][0] ?? $reading['coverage']['places'][0] ?? null;
            if ($place) {
                $locations[] = $place['entry'];
            }
            foreach ($gaps as $reason => $quote) {
                $issues[] = [
                    'type' => $reason, 'record' => $key, 'entries' => isset($source['type']) ? [(int) substr($key, 6)] : [],
                    'mention' => null, 'detail' => $this->gapDetail($reason),
                    'sources' => [['record' => $key, 'quote' => $this->coverageExcerpt($source, $quote)]],
                ];
            }
        }

        return [
            'total' => count($canon['records']), 'pending_keys' => $pending, 'reviewed_keys' => $reviewed,
            'unread_keys' => $unread,
            'places' => count($locations), 'issues' => $issues,
        ];
    }

    private function coverageExcerpt(array $source, string $match): string
    {
        $text = $this->recordText($source);
        $position = mb_strpos($text, $match);

        return $position === false ? $match : trim(mb_substr($text, max(0, $position - 65), mb_strlen($match) + 130));
    }

    private function isLocationType(?string $type): bool
    {
        return preg_match('/\b(?:locations?|places?|geography|landmarks?|settlements?|geographical features?)\b/iu', $type ?? '') === 1;
    }

    private function needsCoverage(array $record, array $reading, array $canon): bool
    {
        return ($reading['coverage']['contract'] ?? null) !== self::COVERAGE
            && $this->coverageGaps($record, $reading, $canon) !== [];
    }

    /** A text cue only requests independent reading. It never becomes a geographical assertion. */
    private function coverageGaps(array $record, array $reading, array $canon, bool $includeReview = false): array
    {
        $supplement = $includeReview ? ($reading['coverage'] ?? []) : [];
        $place = $reading['places'][0] ?? $supplement['places'][0] ?? null;
        if ($place && isset($supplement['places'][0])) {
            $place['layer'] ??= $supplement['places'][0]['layer'];
            $place['motion'] ??= $supplement['places'][0]['motion'];
        }
        $location = $this->isLocationType($record['type'] ?? null);
        $text = isset($record['from']) ? $this->recordText($record) : $record['text'];
        $gaps = [];
        if (isset($record['from']) && $this->isLocationType($canon['records'][$record['from']]['type'] ?? null)
            && $this->isLocationType($canon['records'][$record['to']]['type'] ?? null)
            && preg_match('/\b(?:inside|situated|within|located|beneath|underneath|above|below|underwater|part of|embedded in|contained in)\b/iu', $record['label'])
            && ! array_intersect(array_column([...$reading['facts'], ...($supplement['facts'] ?? [])], 'type'), [...self::HOSTS, 'above', 'below', 'position'])) {
            $gaps['missing_relationship'] = $record['label'];
        }
        if ($location && ! $place) {
            $gaps['missing_place'] = mb_substr($text ?: $record['name'], 0, 180);
        }
        $hasTravel = preg_match('/\b(?:journey|travel\w*|cross(?:ing|es)?|sail\w*|flight|voyage|passage|arrives?|takes?|reaches?|walk|ride|route|trip)\b/iu', $text);
        if (preg_match('/'.self::AREA.'/iu', $text, $hit)) {
            $gaps['missing_area'] = $hit[0];
        }
        $spatial = $location || $place || isset($record['from'])
            || preg_match('/\b(?:route|voyage|journey|crossing|from [^.,\n]{2,50} to|territory|diameter|distance)\b/iu', $text);
        if ($spatial && preg_match('/'.self::LENGTH.'/iu', $text, $hit)) {
            $gaps['missing_distance'] = $hit[0];
        }
        if ($spatial && $hasTravel && preg_match('/'.self::DURATION.'/iu', $text, $hit)) {
            $gaps['missing_duration'] = $hit[0];
        }

        if ($place && ! $place['space'] && $place['nature'] !== 'cosmological') {
            $facts = [...$reading['facts'], ...($reading['relief']['facts'] ?? []), ...($reading['reconciliation']['facts'] ?? []), ...($supplement['facts'] ?? [])];
            $claims = collect($facts)->where('subject', $place['entry']);
            $types = $claims->pluck('type')->all();
            $local = ! in_array($place['kind'], ['continent', 'supercontinent', 'world', 'ocean', 'realm', 'plane'], true);
            if ($local && ! array_intersect($types, self::HOSTS)) {
                $host = $this->namedHostCue($text, $place['entry'], $canon['index']);
                if ($host !== null) {
                    $gaps['missing_host'] = $host;
                }
            }
            if (! $place['layer'] && ! array_intersect($types, ['above', 'below']) && ! $claims->contains(fn ($fact) => isset($fact['layer']))
                && ! collect($facts)->contains(fn ($fact) => $fact['object'] === $place['entry'] && in_array($fact['type'], ['above', 'below'], true))
                && preg_match('/\b(?:beneath|underneath|underground|undersea|underwater|subterranean|skyborne|floating above|airborne|submerged|suspended above|high above)\b/iu', $text, $hit)) {
                $gaps['missing_vertical'] = $hit[0];
            }
            if (! isset($place['motion']) && ! in_array('movement', $types, true)
                && ! $claims->contains(fn ($fact) => $fact['type'] === 'geography' && in_array($fact['value'], ['phasing', 'mobile', 'seasonal', 'bounded_drift', 'ascending'], true))
                && preg_match('/\b(?:phases|phasing|drifts?|drifting|seasonal(?:ly)? (?:settlement|location|access|landing|site|islands?)|(?:moving|mobile|shifting) (?:islands?|settlement|drift|habitat|coast|land|landmass|city|district|territory|ground|shoal|desert|feeding ground)|shifts between|moves between|changes position)\b/iu', $text, $hit)) {
                $gaps['missing_motion'] = $hit[0];
            }
            if ($place['state'] === 'current' && ! $claims->contains('state', 'historical')
                && preg_match('/\b(?:formerly|once stood|no longer (?:exists|stands)|formerly located|destroyed|vanished|disappeared)\b/iu', $text, $hit)) {
                $gaps['missing_history'] = $hit[0];
            }
        }

        foreach ($supplement['facts'] ?? [] as $fact) {
            $covered = match ($fact['type']) {
                'distance_km', 'diameter_km' => 'missing_distance',
                'area_km2' => 'missing_area',
                'travel_hours' => 'missing_duration',
                default => null,
            };
            unset($gaps[$covered]);
        }

        return $gaps;
    }

    /** Distinguish an actual named host from incidental prepositions in a source. */
    private function namedHostCue(string $text, int $subject, array $index): ?string
    {
        preg_match_all('/\b(?:lies? in|located|situated|inside|within|in|on|part of|built on|belong(?:s)? to)\s+[^.,;!?\n]{2,90}/iu', $text, $hits);
        if (! $hits[0]) {
            return null;
        }
        foreach ($index as $entry) {
            if ($entry['id'] === $subject || ! $this->isLocationType($entry['type'])) {
                continue;
            }
            $name = $this->referencePattern($entry);
            foreach ($hits[0] as $phrase) {
                if (preg_match($name, $phrase)) {
                    return $phrase;
                }
            }
        }

        return null;
    }

    /** Keep the primary acceptance and its evidence intact. A second reading only contributes omissions. */
    private function coverageAdditions(array $primary, array $review): array
    {
        $prior = [...$primary['facts'], ...($primary['relief']['facts'] ?? []), ...($primary['reconciliation']['facts'] ?? [])];
        $review['facts'] = array_values(array_filter($review['facts'], fn (array $fact) => ! array_any($prior,
            fn (array $seen) => $this->normalFact($seen) === $this->normalFact($fact))));

        return $review;
    }

    private function checkedCoverage(array $reply, array $canon, string $key): array
    {
        $pass = $this->checked($reply, $canon, $key);
        $index = array_column($canon['index'], null, 'id');
        $record = $canon['records'][$key];
        $text = $this->recordText($record);
        foreach ($reply['measurements'] as $claim) {
            $source = $claim['source'];
            if ($source['record'] !== $key || ! str_contains($text, $source['quote'])) {
                continue;
            }
            $normal = $this->measuredFact($claim, $record, $index);
            $id = json_encode($normal ?? [$claim['type'], $claim['subject'], $claim['object'], $claim['amount']], JSON_THROW_ON_ERROR);
            if ($normal === null) {
                $pass['issues'][$id] = [
                    'type' => 'unverified_measurement', 'entries' => [$claim['subject']], 'mention' => null,
                    'detail' => 'Check the named place, unit and explicit numerical evidence before using this measurement.',
                    'sources' => [$source],
                ];

                continue;
            }
            $sources = [$source];
            if ($claim['day_quote'] !== null) {
                $sources[] = ['record' => $key, 'quote' => $claim['day_quote']];
            }
            $pass['facts'][$id] = [...$normal, ...$source, 'sources' => $sources, 'amount' => $claim['amount'], 'unit' => $claim['unit']];
        }

        return $pass;
    }

    /** Return canonical units only when both the stated magnitude and the dimension can be checked locally. */
    private function measuredFact(array $claim, array $record, array $index): ?array
    {
        $quote = $claim['source']['quote'];
        $type = $claim['type'];
        $pair = in_array($type, ['distance_km', 'travel_hours'], true);
        if ($pair !== ($claim['object'] !== null) || $claim['subject'] === $claim['object']
            || ($claim['object'] === null && $claim['object_name'] !== null)) {
            return null;
        }
        foreach (array_filter(['subject', $pair ? 'object' : null]) as $role) {
            $id = $claim[$role];
            $entry = $index[$id] ?? null;
            if (! $entry || $entry['name'] !== $claim[$role.'_name']
                || ("entry:{$id}" !== $record['key'] && ! preg_match($this->referencePattern($entry), $quote))) {
                return null;
            }
        }
        $factor = match ($type) {
            'distance_km', 'diameter_km' => ['km' => 1, 'm' => 0.001, 'miles' => 1.609344],
            'area_km2' => ['km2' => 1, 'm2' => 0.000001, 'square_miles' => 2.589988110336, 'hectares' => 0.01],
            'travel_hours' => ['hours' => 1, 'minutes' => 1 / 60, 'days' => $this->hoursPerDay($record['text'], $claim['day_quote'])],
        };
        $unit = $claim['unit'];
        if (! isset($factor[$unit]) || $claim['amount'] <= 0 || ($unit !== 'days' && $claim['day_quote'] !== null)
            || ! $this->citesAmount($quote, $unit, $claim['amount'])) {
            return null;
        }
        $allowedModes = match ($type) {
            'distance_km' => ['direct', 'route'],
            'travel_hours' => ['foot', 'road', 'sea', 'river', 'air', 'rail', 'underground', 'crossing'],
            'area_km2', 'diameter_km' => [],
        };
        if ($claim['mode'] !== null && ! in_array($claim['mode'], $allowedModes, true)) {
            return null;
        }
        $number = $claim['amount'] * $factor[$unit];
        if (! is_finite($number) || $number <= 0 || $number > PHP_INT_MAX) {
            return null;
        }

        return $this->normalFact([
            'type' => $type, 'subject' => $claim['subject'], 'object' => $claim['object'], 'second_object' => null,
            'value' => $claim['mode'], 'number' => $number, 'space' => null, 'layer' => null,
            'state' => $claim['state'], 'confidence' => $claim['confidence'],
        ]);
    }

    private function hoursPerDay(string $text, ?string $quote): ?float
    {
        if (! $quote || ! str_contains($text, $quote) || ! preg_match('/\bdays?\b/iu', $quote)
            || ! preg_match('/\b(\d+(?:\.\d+)?)\s*[-–]?\s*hours?\b/iu', $quote, $hit)) {
            return null;
        }

        return (float) $hit[1];
    }

    private function citesAmount(string $quote, string $unit, float $amount): bool
    {
        $units = match ($unit) {
            'km' => 'km|kilometres?|kilometers?',
            'm' => 'm|metres?|meters?',
            'miles' => 'mi|miles?',
            'km2' => 'km(?:²|2|\\^2)|(?:square|sq\\.?)\\s*(?:km|kilometres?|kilometers?)',
            'm2' => 'm(?:²|2|\\^2)|(?:square|sq\\.?)\\s*(?:m|metres?|meters?)',
            'square_miles' => '(?:square|sq\\.?)\\s*(?:mi|miles?)',
            'hectares' => 'hectares?|ha',
            'hours' => 'h|hours?|hrs?',
            'minutes' => 'minutes?|mins?',
            'days' => '(?:\\d+(?:\\.\\d+)?[- ]hours?\\s+)?days?',
        };
        $quoted = preg_match_all('/(?<![\pL\d.,–—-])((?:\d{1,3}(?:[, ]\d{3})+|\d+)(?:\.\d+)?)\s*[- ]?\s*(?:'.$units.')(?![\pL\pN²]|\s*\/)/iu', $quote, $hits);

        return $quoted && array_any($hits[1], fn ($digits) => (float) str_replace([',', ' '], '', $digits) === $amount);
    }

    private function gapDetail(string $reason): string
    {
        return match ($reason) {
            'missing_place' => 'Check whether this entry describes a place and how it should be classified.',
            'missing_relationship' => 'Check the linked places and whether their relationship describes physical containment or a vertical level.',
            'missing_host' => 'Check which named host contains this place or whether it stands independently.',
            'missing_motion' => 'Confirm whether the movement concerns the place or something travelling through it.',
            'missing_vertical' => 'Check the vertical level and the named reference above or below this place.',
            'missing_history' => 'Separate any former location from the current geography.',
            'missing_area' => 'Check the area, units and place measured.',
            'missing_distance' => 'Check the stated distance or diameter, its units and the places it measures.',
            'missing_duration' => 'Check the travel endpoints, duration and local day length if days are used.',
        };
    }
}
