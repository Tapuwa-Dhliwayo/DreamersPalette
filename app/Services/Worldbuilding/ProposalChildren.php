<?php

namespace App\Services\Worldbuilding;

use App\Models\User;
use App\Models\World;
use Closure;
use Illuminate\Database\Eloquent\Model;

class ProposalChildren
{
    public function apply(string $kind, Model $parent, array $fields, World $world, ?Closure $resolveBoardEvent = null): void
    {
        $createdRules = [];
        foreach (ProposalTypes::definition($kind)['children'] ?? [] as $collection => $relation) {
            if (! array_key_exists($collection, $fields)) {
                continue;
            }
            $retained = [];
            foreach ($fields[$collection] as $index => $child) {
                $record = ! empty($child['id']) ? $parent->{$relation}()->lockForUpdate()->findOrFail($child['id']) : $parent->{$relation}()->make();
                if ($record->exists && (int) $record->revision !== (int) ($child['revision'] ?? 0)) {
                    ProposalTypes::invalid('A child record changed before acceptance.');
                }
                $attributes = collect($child)->only($record->getFillable())->all();
                if ($collection === 'beats') {
                    if (array_key_exists('event_id', $child) || array_key_exists('event_ref', $child) || ! $record->exists) {
                        $attributes['event_id'] = $this->event($child, $world, $resolveBoardEvent);
                    }
                    if (array_key_exists('intensity', $child) || ! $record->exists) {
                        $attributes['intensity'] = $child['intensity'] ?? null;
                    }
                }
                $defaults = match ($collection) {
                    'rules' => ['conditions_md' => '', 'consequences_md' => '', 'exceptions_md' => '', 'reasoning_md' => '', 'decision_id' => 1],
                    'cases' => ['outcome_md' => '', 'reasoning_md' => ''],
                    default => [],
                };
                foreach ($defaults as $field => $default) {
                    if (! $record->exists || array_key_exists($field, $attributes)) {
                        $attributes[$field] ??= $default;
                    }
                }
                $record->fill($attributes);
                $record->revision = $record->exists ? $record->revision + 1 : 1;
                $record->save();
                $retained[] = $record->id;
                if ($collection === 'rules') {
                    $createdRules[$index] = $record->id;
                }
                if ($collection === 'cases' && (isset($child['rule_ids']) || isset($child['rule_refs']) || ! $record->wasRecentlyCreated)) {
                    $ids = $child['rule_ids'] ?? $record->rules()->pluck('studio_magic_rules.id')->all();
                    foreach ($child['rule_refs'] ?? [] as $ruleIndex) {
                        if (! isset($createdRules[$ruleIndex])) {
                            ProposalTypes::invalid('A case references a missing proposed rule.');
                        }
                        $ids[] = $createdRules[$ruleIndex];
                    }
                    $record->rules()->sync(array_unique($ids));
                }
            }
            if (($fields['children_mode'] ?? 'merge') === 'replace') {
                foreach ($parent->{$relation}()->whereNotIn('id', $retained)->lockForUpdate()->get() as $removed) {
                    $removed->setArchived(true, $world->author_id, $removed->revision);
                }
            }
        }
        foreach ($fields['child_states'] ?? [] as $child) {
            $relation = ProposalTypes::definition($kind)['children'][$child['collection']];
            $record = $parent->{$relation}()->withTrashed()->lockForUpdate()->findOrFail($child['id']);
            $record->setArchived($child['action'] === 'archive', $world->author_id, (int) $child['revision']);
        }
        if ($kind === 'event' && array_key_exists('person_ids', $fields)) {
            $parent->people()->sync($fields['person_ids']);
        }
    }

    private function event(array $beat, World $world, ?Closure $resolveBoardEvent = null): ?int
    {
        if (! array_key_exists('event_ref', $beat)) {
            return $beat['event_id'] ?? null;
        }
        $reference = $beat['event_ref'];
        if (! $reference) {
            return null;
        }
        if (str_starts_with($reference, 'event:')) {
            return $world->events()->withTrashed()->findOrFail((int) substr($reference, 6))->id;
        }
        if (! $resolveBoardEvent || ! str_starts_with($reference, 'board:')) {
            ProposalTypes::invalid('Use an established event for this beat.');
        }

        return $resolveBoardEvent((int) substr($reference, 6));
    }

    public function restore(string $kind, Model $parent, ?array $before, User $author): void
    {
        foreach (ProposalTypes::definition($kind)['children'] ?? [] as $collection => $relation) {
            $original = collect($before[$collection] ?? [])->keyBy('id');
            foreach ($parent->{$relation}()->withTrashed()->lockForUpdate()->get() as $record) {
                $saved = $original->get($record->id);
                if (! $saved) {
                    if (! $record->trashed()) {
                        $record->setArchived(true, $author->id, $record->revision);
                    }

                    continue;
                }
                $record->fill(collect($saved)->only($record->getFillable())->all());
                $record->forceFill(['deleted_at' => $saved['deleted_at'] ?? null, 'archived_by' => $saved['archived_by'] ?? null, 'revision' => $record->revision + 1])->save();
                if ($collection === 'cases') {
                    $record->rules()->sync($saved['rule_ids'] ?? []);
                }
            }
        }
        if ($kind === 'event') {
            $parent->people()->sync($before['participants'] ?? []);
        }
    }
}
