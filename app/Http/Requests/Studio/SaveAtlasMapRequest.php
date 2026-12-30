<?php

namespace App\Http\Requests\Studio;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class SaveAtlasMapRequest extends FormRequest
{
    private const STATE_KEYS = ['version', 'seed', 'gen', 'params', 'locks', 'edits', 'anchorsOverride', 'placements', 'celestial', 'sim', 'layers', 'view'];

    private const MAX_STROKES = 2000;

    private const MAX_POINTS = 5000;

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('world'));
    }

    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'preview' => ['required', 'file', 'mimes:png', 'mimetypes:image/png', 'max:8192'],
            'state' => ['required', 'string', 'max:2097152', fn (string $attribute, mixed $value, Closure $fail) => $this->checkState($value, $fail)],
            // what a city map drew, for apps that draw it themselves; other kinds send none
            'layout' => ['nullable', 'string', 'max:4194304', 'json'],
        ];
    }

    /** The drawn layout as sent, once validation has passed, or null when the map kind has none. */
    public function layout(): ?string
    {
        return $this->validated('layout');
    }

    /** The decoded state, once validation has passed. */
    public function state(): array
    {
        return json_decode($this->validated('state'), true);
    }

    public static function problemWith(string $json): ?string
    {
        $state = json_decode($json, true);
        if (! is_array($state) || (array_is_list($state) && $state !== [])) {
            return 'The map state must be a JSON object.';
        }
        if (($state['version'] ?? null) !== 2) {
            return 'The map state must be version 2.';
        }
        if ($unknown = array_diff(array_keys($state), self::STATE_KEYS)) {
            return 'The map state has unknown sections: '.implode(', ', $unknown).'.';
        }

        if (array_key_exists('placements', $state)) {
            if (! is_array($state['placements'])) {
                return 'Map placements must be keyed by place.';
            }
            foreach ($state['placements'] as $key => $point) {
                if (! is_string($key) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $key)
                    || in_array($key, ['constructor', 'prototype'], true)
                    || ! is_array($point) || count($point) !== 2
                    || ! self::isFiniteNumber($point['x'] ?? null) || ! self::isFiniteNumber($point['y'] ?? null)
                    || $point['x'] < 0 || $point['x'] > 2048 || $point['y'] < 0 || $point['y'] > 1280) {
                    return 'Each map placement must have a place identifier and a point inside the map.';
                }
            }
        }

        return self::problemWithEdits($state['edits'] ?? []);
    }

    private static function problemWithEdits(mixed $edits): ?string
    {
        if (! is_array($edits)) {
            return 'The map edits must be an object of views.';
        }
        foreach ($edits as $view => $strokes) {
            if (! is_array($strokes) || ! array_is_list($strokes) || count($strokes) > self::MAX_STROKES) {
                return "The edits for {$view} must be a list of at most ".self::MAX_STROKES.' strokes.';
            }
            foreach ($strokes as $stroke) {
                $problem = self::problemWithStroke($stroke);
                if ($problem) {
                    return $problem;
                }
            }
        }

        return null;
    }

    private static function problemWithStroke(mixed $stroke): ?string
    {
        $points = is_array($stroke) ? ($stroke['pts'] ?? null) : null;
        if (! is_array($points) || ! array_is_list($points) || count($points) > self::MAX_POINTS) {
            return 'Each stroke needs a list of at most '.self::MAX_POINTS.' points.';
        }
        foreach ($points as $point) {
            if (! is_array($point) || count($point) !== 2 || ! self::isFiniteNumber($point[0] ?? null) || ! self::isFiniteNumber($point[1] ?? null)) {
                return 'Every stroke point must be a pair of finite numbers.';
            }
        }
        $radius = $stroke['r'] ?? null;

        return $radius === null || self::isFiniteNumber($radius) ? null : 'A stroke radius must be a finite number.';
    }

    private static function isFiniteNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value) && is_finite($value);
    }

    private function checkState(string $json, Closure $fail): void
    {
        $problem = self::problemWith($json);
        if ($problem) {
            $fail($problem);
        }
    }
}
