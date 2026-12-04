<?php

namespace App\Services\Worldbuilding;

use App\Livewire\Forms\Worlds\NamingConventionForm;
use App\Livewire\Forms\Worlds\WorldForm;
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
        return ['world', 'naming', 'book', ...array_keys(array_filter(ProposalTypes::definitions(), fn (array $definition) => isset($definition['relation'])))];
    }

    public static function required(string $kind): array
    {
        return match ($kind) {
            'world' => ['name'], 'naming' => ['name', 'guidance'], 'book' => ['action'], 'entry' => ['type_id'], 'relationship' => ['source_key', 'target_key'],
            'alignment' => ['left_label', 'right_label', 'top_label', 'bottom_label'],
            'comparison' => ['criteria'], 'calendar' => ['months'], 'investigation' => ['question_md'],
            default => [],
        };
    }

    public static function rules(string $kind): array
    {
        if (in_array($kind, ['world', 'naming', 'book'], true)) {
            return match ($kind) {
                'world' => WorldForm::writingRules(),
                'naming' => NamingConventionForm::writingRules() + ['personal' => 'boolean'],
                'book' => WorldBookWrites::rules(),
            };
        }

        $definition = ProposalTypes::definition($kind);
        $rules = $definition['rules'] + [$definition['title'] => 'string|max:255'];
        $notesLimit = match ($kind) {
            'entry', 'person', 'event', 'arc', 'alignment' => 200000,
            'relationship', 'comparison', 'knowledge', 'map' => 100000,
            'calendar' => 60000,
            'system' => 200000,
            'investigation' => null,
        };
        if ($notesLimit) {
            $rules['notes_md'] = 'nullable|string|max:'.$notesLimit;
        }
        if (isset($definition['children'])) {
            $rules['child_states'] = 'array|list|max:100';
        }
        if ($kind === 'event') {
            $rules['calendar_date'] = 'nullable|array:year,month,day';
        }
        foreach (self::editorRuleOverrides($kind) as $field => $rule) {
            $rules[$field] = $rule;
        }
        // Direct writes accept record IDs and batch references, never references to sandbox proposals.
        unset($rules['beats.*.event_ref']);
        if ($kind === 'arc') {
            $rules['beats.*'] = str_replace(',event_ref', '', $rules['beats.*']);
        }

        return $rules;
    }

    private static function editorRuleOverrides(string $kind): array
    {
        return match ($kind) {
            'person' => ['roles' => 'array|list|max:2000', 'roles.*' => 'string|max:2000', 'aliases' => 'array|list|max:5000', 'aliases.*' => 'string|max:5000'],
            'entry' => ['aliases' => 'array|list|max:5000', 'aliases.*' => 'string|max:5000'],
            'arc' => ['beats.*.notes_md' => 'nullable|string|max:200000'],
            'alignment' => array_fill_keys(['left_label', 'right_label', 'top_label', 'bottom_label'], 'string|max:80')
                + ['placements.*.reason_md' => 'nullable|string|max:200000'],
            'system' => ['aliases' => 'array|list|max:50', 'aliases.*' => 'string|max:120'],
            'knowledge' => ['truth_md' => 'nullable|string|max:100000'],
            'investigation' => array_fill_keys(['question_md', 'open_questions_md', 'conclusion_md'], 'nullable|string|max:100000'),
            'map' => ['width_units' => 'nullable|numeric|gt:0|max:1000000000000'],
            default => [],
        };
    }

    public static function simple(string $kind, array $fields, bool $creating): array
    {
        $rules = self::rules($kind);
        if (! $creating) {
            $rules = array_map(fn (array|string $rule) => ['sometimes', ...(is_string($rule) ? explode('|', $rule) : $rule)], $rules);
        }
        $validated = Validator::validate(['writing' => $fields], [
            'writing' => ['present', 'array:'.implode(',', array_keys($rules))],
            ...collect($rules)->mapWithKeys(fn ($rule, $field) => ['writing.'.$field => $rule])->all(),
        ]);

        return $validated['writing'];
    }

    public function prepare(World $world, string $kind, array $input, ?Model $record, array $resolved): array
    {
        $definition = ProposalTypes::definition($kind);
        $allowed = array_filter(array_keys(self::rules($kind)), fn (string $path) => ! str_contains($path, '.'));
        $base = Validator::validate(['fields' => $input], [
            'fields' => ['present', 'array:'.implode(',', $allowed)],
            'fields.'.$definition['title'] => ($record ? 'sometimes|' : '').'required|string|max:255',
            ...($kind === 'investigation' ? [] : ['fields.notes_md' => self::rules($kind)['notes_md']]),
            ...array_intersect_key(['fields.child_states' => 'array|list|max:100', 'fields.calendar_date' => 'nullable|array:year,month,day'], array_fill_keys(array_map(fn ($field) => 'fields.'.$field, $allowed), true)),
        ])['fields'];

        $structure = Arr::except($base, [$definition['title'], 'notes_md', 'child_states', 'calendar_date']);
        $structure = $this->resolveReferences($structure, $resolved);
        if (array_key_exists('calendar_date', $base)) {
            $structure = $this->withCalendarDate($world, $structure, $base['calendar_date'], $record);
        }
        foreach ($structure['beats'] ?? [] as $beat) {
            if (array_key_exists('event_ref', $beat)) {
                ProposalTypes::invalid('Use event_id for a beat in a world write.');
            }
        }
        $defaults = $record ? [] : $this->defaults($world, $kind);
        $fields = ProposalTypes::validateFields($kind, $structure + Arr::except($defaults, ['notes_md']), self::editorRuleOverrides($kind))
            + Arr::only($base, [$definition['title'], 'notes_md']) + $defaults;
        if (array_key_exists('child_states', $base)) {
            $fields['child_states'] = $this->childStates($kind, $base['child_states'], $record, $fields);
        }
        $combined = array_replace($record?->attributesToArray() ?? [], $fields);
        foreach (self::required($kind) as $required) {
            if (! filled($combined[$required] ?? null)) {
                ProposalTypes::invalid('Set '.$required.' on this '.$kind.'.');
            }
        }

        if ($kind === 'relationship' && ($combined['is_mutual'] ?? false) && ($combined['is_dependency'] ?? false)) {
            ProposalTypes::invalid('A dependency is directional and cannot be mutual.');
        }
        if ($kind === 'knowledge' && ! empty($combined['reveal_chapter_id']) && empty($combined['manuscript_id'])) {
            ProposalTypes::invalid('Choose the book for this reveal.');
        }
        if (in_array($kind, ['person', 'entry', 'system'], true) && mb_strlen(implode("\n", $fields['aliases'] ?? [])) > ($kind === 'system' ? 6000 : 5000)) {
            ProposalTypes::invalid('The aliases exceed the editor’s total length limit.');
        }
        if ($kind === 'person' && mb_strlen(implode(',', $fields['roles'] ?? [])) > 2000) {
            ProposalTypes::invalid('The character roles exceed the editor’s total length limit.');
        }
        ProposalTypes::validateScope($world, $kind, $fields, $record);
        $this->validateReferences($world, $fields, $record);

        return $this->prepareForSave($world, $kind, $fields, $record, $combined);
    }

    private function withCalendarDate(World $world, array $fields, mixed $date, ?Model $event): array
    {
        if (array_key_exists('calendar_day', $fields)) {
            ProposalTypes::invalid('Supply either calendar_date or calendar_day.');
        }
        if ($date === null) {
            return ['calendar_id' => null, 'calendar_day' => null] + $fields;
        }
        $date = Validator::validate(['date' => $date], [
            'date' => 'required|array:year,month,day',
            'date.year' => 'required|integer|between:1,1000000',
            'date.month' => 'required|integer|between:1,60',
            'date.day' => 'required|integer|min:1',
        ])['date'];
        $calendarId = array_key_exists('calendar_id', $fields) ? $fields['calendar_id'] : $event?->calendar_id;
        if (! $calendarId) {
            ProposalTypes::invalid('Choose a calendar for this date.');
        }
        $calendar = $world->calendars()->lockForUpdate()->findOrFail($calendarId);
        $fields['calendar_id'] = $calendar->id;
        $fields['calendar_day'] = $calendar->ordinal($date['year'], $date['month'], $date['day']);

        return $fields;
    }

    private function childStates(string $kind, mixed $states, ?Model $parent, array $fields): array
    {
        if (! $parent || ($fields['children_mode'] ?? null) === 'replace') {
            ProposalTypes::invalid('Child state changes require an existing parent. Use merge when editing siblings in the same operation.');
        }
        $collections = array_keys(ProposalTypes::definition($kind)['children']);
        $validated = Validator::validate(['children' => $states], [
            'children' => 'present|array|list|max:100',
            'children.*' => 'required|array:collection,id,revision,action',
            'children.*.collection' => 'required|in:'.implode(',', $collections),
            'children.*.id' => 'required|integer|min:1',
            'children.*.revision' => 'required|integer|min:1',
            'children.*.action' => 'required|in:archive,restore',
        ])['children'];
        $seen = [];
        foreach ($validated as $child) {
            $identity = $child['collection'].':'.$child['id'];
            if (isset($seen[$identity]) || in_array((int) $child['id'], array_column($fields[$child['collection']] ?? [], 'id'), true)) {
                ProposalTypes::invalid('Each child can be changed only once per operation.');
            }
            $seen[$identity] = true;
        }

        return $validated;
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
