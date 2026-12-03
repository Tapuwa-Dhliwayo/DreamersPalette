<?php

namespace App\Services\Worldbuilding;

use App\Models\World;
use App\Models\WorldCalendar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

class WorldWriteFields
{
    private const REFERENCES = [
        'source_key' => 'subject', 'target_key' => 'subject', 'subjects.*.key' => 'subject', 'knowers.*.key' => 'subject',
        'person_id' => 'person', 'person_ids.*' => 'person', 'placements.*.person_id' => 'person',
        'placements.*.system_id' => 'system', 'calendar_id' => 'calendar', 'beats.*.event_id' => 'event',
        'knowers.*.event_id' => 'event', 'pins.*.entry_id' => 'entry',
    ];

    public function __construct(private WorldContext $context) {}

    public static function kinds(): array
    {
        return array_keys(array_filter(ProposalTypes::definitions(), fn (array $definition) => isset($definition['relation'])));
    }

    public static function required(string $kind): array
    {
        return match ($kind) {
            'entry' => ['type_id'], 'relationship' => ['source_key', 'target_key'],
            'alignment' => ['left_label', 'right_label', 'top_label', 'bottom_label'],
            'comparison' => ['criteria'], 'calendar' => ['months'], 'investigation' => ['question_md'],
            default => [],
        };
    }

    public static function rules(string $kind): array
    {
        $definition = ProposalTypes::definition($kind);
        $rules = $definition['rules'] + [$definition['title'] => 'string|max:255'];
        if ($kind !== 'investigation') {
            $rules['notes_md'] = 'nullable|string|max:30000';
        }
        // Direct writes accept record IDs and batch references, never references to sandbox proposals.
        unset($rules['beats.*.event_ref']);
        if ($kind === 'arc') {
            $rules['beats.*'] = str_replace(',event_ref', '', $rules['beats.*']);
        }

        return $rules;
    }

    public function prepare(World $world, string $kind, array $input, ?Model $record, array $resolved): array
    {
        $definition = ProposalTypes::definition($kind);
        $allowed = array_filter(array_keys(self::rules($kind)), fn (string $path) => ! str_contains($path, '.'));
        $base = Validator::validate(['fields' => $input], [
            'fields' => ['present', 'array:'.implode(',', $allowed)],
            'fields.'.$definition['title'] => ($record ? 'sometimes|' : '').'required|string|max:255',
            ...($kind === 'investigation' ? [] : ['fields.notes_md' => self::rules($kind)['notes_md']]),
        ])['fields'];

        $structure = Arr::except($base, [$definition['title'], 'notes_md']);
        $structure = $this->resolveReferences($structure, $resolved);
        foreach ($structure['beats'] ?? [] as $beat) {
            if (array_key_exists('event_ref', $beat)) {
                ProposalTypes::invalid('Use event_id for a beat in a world write.');
            }
        }
        $defaults = $record ? [] : $this->defaults($world, $kind);
        $fields = ProposalTypes::validateFields($kind, $structure + Arr::except($defaults, ['notes_md']))
            + Arr::only($base, [$definition['title'], 'notes_md']) + $defaults;
        $combined = array_replace($record?->attributesToArray() ?? [], $fields);
        foreach (self::required($kind) as $required) {
            if (! filled($combined[$required] ?? null)) {
                ProposalTypes::invalid('Set '.$required.' on this '.$kind.'.');
            }
        }

        ProposalTypes::validateScope($world, $kind, $fields, $record);
        $this->validateReferences($world, $fields, $record);

        return $this->prepareForSave($world, $kind, $fields, $record, $combined);
    }

    private function defaults(World $world, string $kind): array
    {
        return match ($kind) {
            'person' => ['aliases' => [], 'roles' => [], 'profile' => []],
            'entry' => ['aliases' => []],
            'system' => ['aliases' => [], 'notes_md' => ''],
            'event' => ['position' => (float) $world->events()->reorder()->max('position') + 1],
            'arc' => ['measure' => 'Pressure'],
            'map' => ['pins' => [], 'journey' => []],
            'calendar' => ['weekdays' => []],
            'knowledge' => ['knowers' => []],
            'investigation' => ['subjects' => [], 'evidence' => []],
            'comparison' => ['subjects' => []],
            'alignment', 'relationship' => [],
        };
    }

    private function prepareForSave(World $world, string $kind, array $fields, ?Model $record, array $combined): array
    {
        unset($fields['keep_previous_name']);
        switch ($kind) {
            case 'person':
                if (isset($fields['profile'])) {
                    $fields['profile'] = array_replace($record?->profile ?? [], $fields['profile']);
                }
                if ($record && $record->name !== $combined['name'] && ($combined['keep_previous_name'] ?? false)) {
                    $fields['aliases'] = array_values(array_unique([...($fields['aliases'] ?? $record->aliases ?? []), $record->name]));
                }
                break;
            case 'system':
                if (array_key_exists('notes_md', $fields)) {
                    $fields['notes_md'] ??= '';
                }
                break;
            case 'calendar':
                if ($record) {
                    $latestDay = $world->events()->withTrashed()->where('calendar_id', $record->id)->max('calendar_day');
                    $candidate = (new WorldCalendar)->fill($combined);
                    if ($latestDay !== null && $latestDay >= $candidate->daysBeforeYear(1000001)) {
                        ProposalTypes::invalid('Existing events exceed the new calendar range. Keep a longer year or update those event dates first.');
                    }
                }
                break;
            case 'relationship':
                if ($combined['source_key'] === $combined['target_key']) {
                    ProposalTypes::invalid('Choose two distinct relationship subjects.');
                }
                foreach (['source', 'target'] as $side) {
                    $fields[$side.'_name'] = $this->context->target($world, $combined[$side.'_key'], true)->name;
                }
                break;
            case 'comparison':
            case 'investigation':
            case 'knowledge':
                $collection = $kind === 'knowledge' ? 'knowers' : 'subjects';
                foreach ($fields[$collection] ?? [] as $index => $subject) {
                    $fields[$collection][$index]['name'] = $this->context->target($world, $subject['key'], true)->name;
                    if ($kind === 'knowledge') {
                        $fields[$collection][$index]['event_title'] = isset($subject['event_id'])
                            ? $world->events()->withTrashed()->findOrFail($subject['event_id'])->title : null;
                    }
                }
                break;
        }

        return $fields;
    }

    private function resolveReferences(array $fields, array $resolved): array
    {
        foreach (Arr::dot($fields) as $path => $reference) {
            $kind = self::REFERENCES[$this->referencePath($path)] ?? null;
            if (! $kind || ! is_string($reference) || ! str_starts_with($reference, '@')) {
                continue;
            }
            $key = $resolved[substr($reference, 1)] ?? null;
            if (! $key || ($kind !== 'subject' && ! str_starts_with($key, $kind.':'))) {
                ProposalTypes::invalid('Invalid batch reference '.$reference.' for '.$path.'. Use a matching create operation earlier in the batch.');
            }
            data_set($fields, $path, $kind === 'subject' ? $key : (int) explode(':', $key)[1]);
        }

        return $fields;
    }

    private function validateReferences(World $world, array $fields, ?Model $record): void
    {
        $previous = $record ? $this->context->snapshot($record, true) : [];
        $previous['person_ids'] = $previous['participants'] ?? [];
        foreach (Arr::dot($fields) as $path => $id) {
            $referencePath = $this->referencePath($path);
            $kind = self::REFERENCES[$referencePath] ?? null;
            if (! $kind || $id === null) {
                continue;
            }
            $key = $kind === 'subject' ? $id : $kind.':'.$id;
            $target = $this->context->target($world, $key, true);
            if ($target->trashed() && ! in_array($id, Arr::flatten([data_get($previous, $referencePath)]), true)) {
                ProposalTypes::invalid('Restore '.$key.' before creating a new link to it.');
            }
            if ($referencePath === 'pins.*.entry_id' && $target->type->key !== 'location') {
                ProposalTypes::invalid('Link a location entry to a map pin.');
            }
        }
    }

    private function referencePath(string $path): string
    {
        return preg_replace('/\.\d+(?=\.|$)/', '.*', $path);
    }
}
