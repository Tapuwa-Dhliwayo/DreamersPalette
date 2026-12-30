<?php

namespace App\Services\Worldbuilding\Atlas;

/** Lengths on one chart. Route lengths and durations cannot calibrate a straight-line ruler. */
final class PhysicalScale
{
    private array $diameters = [];

    private array $links = [];

    private array $journeys = [];

    private array $bearings = [];

    private ?float $kmPerUnit = null;

    public function __construct(array $facts, array $radius, array $anchors)
    {
        $samples = $established = [];
        foreach ($facts as $fact) {
            $id = $fact['subject'];
            $target = $fact['object'] ?? null;
            if ($fact['type'] === 'direction_from') {
                $this->bearings[$id][$target][$fact['value']] = $fact;
            }
            if (! is_numeric($fact['number'] ?? null)) {
                continue;
            }
            $number = (float) $fact['number'];
            if (! isset($radius[$id]) || ! $id || ! is_finite($number) || $number <= 0) {
                continue;
            }
            if (in_array($fact['type'], ['diameter_km', 'area_km2'], true)) {
                // Equal-area circles give an approximate extent, not a stated shape.
                $length = $fact['type'] === 'area_km2' ? 2 * sqrt($number / M_PI) : $number;
                $this->diameters[$id][$fact['type'].':'.$number] = [$length, $fact];
                $samples["place:$id"] = $length / (2 * $radius[$id]);
                if (isset($anchors[$id])) {
                    $established["place:$id"] = $length / (2 * $anchors[$id]['r']);
                }

                continue;
            }
            if (! $target || ! isset($radius[$target]) || $target === $id) {
                continue;
            }
            if ($fact['type'] === 'travel_hours' && ! empty($fact['value'])) {
                $this->journeys[$id][$fact['value']][$target] = $fact;

                continue;
            }
            if ($fact['type'] !== 'distance_km') {
                continue;
            }
            $pair = min($id, $target).':'.max($id, $target);
            $route = ($fact['value'] ?? null) === 'route';
            $this->links[$pair.':'.$number.':'.$route] = $fact;
            if ($route) {
                continue;
            }
            $samples[$pair] = $number / max(430., 1.3 * ($radius[$id] + $radius[$target]));
            if (isset($anchors[$id], $anchors[$target])) {
                $length = hypot($anchors[$id]['x'] - $anchors[$target]['x'], $anchors[$id]['y'] - $anchors[$target]['y']);
                if ($length > 0.) {
                    $established[$pair] = $number / $length;
                }
            }
        }

        $ratios = $established ?: $samples;
        if ($ratios) {
            sort($ratios, SORT_NUMERIC);
            $ratio = $ratios[intdiv(count($ratios), 2)];
            if ($ratio > 0 && is_finite($ratio)) {
                $this->kmPerUnit = $ratio;
            }
        }
    }

    public function applySizes(array &$radius, array $places): void
    {
        if (! $this->kmPerUnit) {
            return;
        }
        foreach ($this->diameters as $id => $claims) {
            // A direct diameter takes precedence over the equivalent disk.
            ksort($claims);
            [$diameter] = end($claims);
            $radius[$id] = $diameter / (2 * $this->kmPerUnit);
        }
        // Sites have a symbol, not necessarily a surveyed footprint. A ruler
        // can put them closer than a default map symbol would allow.
        foreach ($this->links as $fact) {
            foreach ([$fact['subject'], $fact['object']] as $id) {
                if (! isset($this->diameters[$id]) && in_array($places[$id]['kind'], ['settlement', 'landmark', 'structure', 'gateway'], true)) {
                    $radius[$id] = min($radius[$id], 0.44 * $fact['number'] / $this->kmPerUnit);
                }
            }
        }
    }

    public function constraints(float $fit): array
    {
        $constraints = [];
        foreach ($this->links as $fact) {
            if ($this->kmPerUnit === null) {
                continue;
            }
            $fact['length'] = $fit * $fact['number'] / $this->kmPerUnit;
            $subject = $fact['subject'];
            $target = $fact['object'];
            $headings = $this->bearings[$subject][$target] ?? $this->bearings[$target][$subject] ?? [];
            if (($fact['value'] ?? null) !== 'route' && count($headings) === 1) {
                $fact['bearing'] = reset($headings);
            }
            $constraints[] = [$fact['subject'], $fact['object'], 0, $fact];
        }
        // Compare journeys from the same starting point by the same mode.
        // Only their order is usable, since no travel speed has been assumed.
        foreach ($this->journeys as $origin => $modes) {
            foreach ($modes as $routes) {
                uasort($routes, fn ($a, $b) => $a['number'] <=> $b['number']);
                $previous = null;
                foreach ($routes as $fact) {
                    if ($previous && $previous['number'] < $fact['number']) {
                        $constraints[] = [$fact['object'], $origin, $previous['object'], $fact + ['shorter' => $previous]];
                    }
                    $previous = $fact;
                }
            }
        }

        return $constraints;
    }

    public function report(float $fit, array $points, array &$issues): ?array
    {
        if (! $this->kmPerUnit) {
            return null;
        }
        $kmPerUnit = $this->kmPerUnit / $fit;
        $evidence = [];
        foreach ($this->diameters as $id => $claims) {
            foreach ($claims as [$diameter, $fact]) {
                $evidence[] = $this->source($fact);
                if (abs(2 * $points[$id]['r'] * $kmPerUnit - $diameter) > $diameter * 0.15) {
                    $issues[] = ['type' => 'layout', 'entries' => [$id], 'detail' => 'The allocated footprint differs from the measured extent. '.$this->source($fact)];
                }
            }
        }
        foreach ($this->links as $fact) {
            $a = $points[$fact['subject']];
            $b = $points[$fact['object']];
            $distance = hypot($a['x'] - $b['x'], $a['y'] - $b['y']) * $kmPerUnit;
            $difference = $distance - $fact['number'];
            if (($fact['value'] ?? null) !== 'route') {
                $evidence[] = $this->source($fact);
                $difference = abs($difference);
            }
            if ($difference > $fact['number'] * 0.05) {
                $issues[] = ['type' => 'layout', 'entries' => [$fact['subject'], $fact['object']],
                    'detail' => 'The projected distance is incompatible with the stated distance. '.$this->source($fact)];
            }
        }

        return ['kmPerUnit' => $kmPerUnit, 'evidence' => $evidence, 'approximate' => true];
    }

    private function source(array $fact): string
    {
        $record = $fact['record'] ?? $fact['source']['record'] ?? 'entry:'.$fact['subject'];
        $quote = $fact['quote'] ?? $fact['source']['quote'] ?? str_replace('_', ' ', $fact['type']).' '.$fact['number'];

        return '“'.$quote.'” ('.$record.')';
    }
}
