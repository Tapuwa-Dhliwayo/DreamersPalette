<?php

namespace App\Support;

use App\Models\World;

/**
 * The world's tools in their four groups. The group bar and the world home page both read this,
 * so a tool is added or renamed in one place.
 */
class WorldTools
{
    public static function groups(): array
    {
        return [
            'people-places' => ['label' => 'People & places', 'icon' => 'users', 'tools' => [
                'entries' => ['label' => 'Encyclopedia', 'icon' => 'book-open', 'relation' => 'entries'],
                'people' => ['label' => 'Characters', 'icon' => 'users', 'relation' => 'people'],
                'relationships' => ['label' => 'Relationships', 'icon' => 'share', 'relation' => 'relationships'],
            ]],
            'story' => ['label' => 'Story', 'icon' => 'clock', 'tools' => [
                'timeline' => ['label' => 'Timeline', 'icon' => 'clock', 'relation' => 'events'],
                'arcs' => ['label' => 'Arcs', 'icon' => 'chart-bar', 'relation' => 'arcs'],
                'knowledge' => ['label' => 'Who knows what', 'icon' => 'eye', 'relation' => 'knowledge'],
            ]],
            'rules-setting' => ['label' => 'Rules & setting', 'icon' => 'sparkles', 'tools' => [
                'magic' => ['label' => 'Rules & systems', 'icon' => 'sparkles', 'relation' => 'systems'],
                'maps' => ['label' => 'Maps', 'icon' => 'map', 'relation' => 'maps'],
                'atlas' => ['label' => 'Atlas', 'icon' => 'globe-alt', 'relation' => 'atlasMaps'],
                'calendars' => ['label' => 'Calendars', 'icon' => 'calendar-days', 'relation' => 'calendars'],
            ]],
            'thinking' => ['label' => 'Thinking', 'icon' => 'light-bulb', 'tools' => [
                'sandbox' => ['label' => 'Sandbox', 'icon' => 'squares-plus', 'relation' => 'exercises'],
                'investigations' => ['label' => 'Open questions', 'icon' => 'magnifying-glass', 'relation' => 'investigations'],
                'comparisons' => ['label' => 'Compare', 'icon' => 'table-cells', 'relation' => 'comparisons'],
                'alignments' => ['label' => 'Alignment chart', 'icon' => 'squares-2x2', 'relation' => 'alignmentCharts'],
            ]],
        ];
    }

    public static function groupOf(string $tool): ?string
    {
        foreach (self::groups() as $key => $group) {
            if (isset($group['tools'][$tool])) {
                return $key;
            }
        }

        return null;
    }

    public static function relations(): array
    {
        return collect(self::groups())->flatMap(fn ($group) => collect($group['tools'])->pluck('relation'))->values()->all();
    }

    public static function url(World $world, string $tool): string
    {
        return match ($tool) {
            'sandbox' => route('studio.world.sandbox', $world),
            'magic' => route('studio.world.magic', $world),
            'atlas' => route('studio.world.maps', ['world' => $world, 'kind' => 'atlas']),
            'maps', 'calendars' => route('studio.world.'.$tool, $world),
            'investigations', 'knowledge' => route('studio.world.reasoning', ['world' => $world, 'section' => $tool]),
            'relationships', 'comparisons' => route('studio.world.thinking', ['world' => $world, 'section' => $tool]),
            'entries', 'people', 'timeline', 'arcs', 'alignments' => route('studio.world.develop', ['world' => $world, 'section' => $tool]),
        };
    }
}
