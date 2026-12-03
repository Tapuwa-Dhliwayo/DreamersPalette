<?php

namespace App\Services\Worldbuilding;

use App\Models\ChapterReference;
use App\Models\MagicSystem;
use App\Models\NamingConvention;
use App\Models\User;
use App\Models\World;
use App\Models\WorldMap;
use App\Support\WorldTools;
use Closure;
use Illuminate\Database\Eloquent\Model;

class WorldRecords
{
    public function __construct(private WorldContext $context, private ProposalChildren $children) {}

    public function save(World $world, User $author, string $kind, array $fields, ?Model $target = null, ?Closure $resolveBoardEvent = null): Model
    {
        $definition = ProposalTypes::definition($kind);
        $attributes = collect($fields)->except([...array_keys($definition['children'] ?? []), 'children_mode', 'person_ids', 'child_states'])->all();
        $creating = ! $target;
        $target ??= $kind === 'system'
            ? MagicSystem::start($world, $attributes, $author)
            : $world->{$definition['relation']}()->create($attributes)->refresh();

        $this->children->apply($kind, $target, $fields, $world, $resolveBoardEvent);
        if ($target instanceof MagicSystem) {
            $target->saveNotes($creating ? [] : $attributes, $target->revision, $author);
        } elseif (! $creating) {
            $target->revise($attributes, $target->revision);
        } elseif (! empty($definition['children']) || isset($fields['person_ids'])) {
            $target->increment('revision');
        }
        if ($target instanceof WorldMap) {
            $target->captureVersion($author->id);
        }

        return $target->refresh();
    }

    public function restore(string $kind, Model $record, ?array $before, User $author): void
    {
        if ($before === null || $record->trashed() !== filled($before['deleted_at'])) {
            $record->setArchived($before === null || filled($before['deleted_at']), $author->id, $record->revision);

            return;
        }

        if (! $record instanceof World && ! $record instanceof NamingConvention) {
            $this->children->restore($kind, $record, $before, $author);
        }
        $attributes = array_intersect_key($before, array_flip($record->getFillable()));
        if ($record instanceof MagicSystem) {
            $record->saveNotes($attributes, $record->revision, $author);

            return;
        }

        $record->revise($attributes, $record->revision);
        if ($record instanceof WorldMap) {
            $record->captureVersion($author->id);
        }
    }

    public function requireNoNewLinks(World $world, string $key, array $changes): void
    {
        $changedKeys = array_column($changes, 'key');
        [$kind,$id] = explode(':', $key);
        $id = (int) $id;
        if ($kind === 'world') {
            foreach ([...WorldTools::relations(), 'manuscripts', 'namingConventions'] as $relation) {
                if ($world->{$relation}()->exists()) {
                    ProposalTypes::invalid('This world has records or books added after creation. Archive it directly if you want to keep those records.');
                }
            }

            return;
        }
        $sameBatchBooks = array_map(fn (string $book) => (int) substr($book, 5), array_filter($changedKeys, fn (string $key) => str_starts_with($key, 'book:')));
        if (in_array($kind, ['entry', 'person', 'system'], true)) {
            if (ChapterReference::where('world_id', $world->id)->where('target_kind', $kind)->where('target_id', $id)->whereNotIn('manuscript_id', $sameBatchBooks)->exists()) {
                ProposalTypes::invalid('A book passage links to this record. Remove the reference before undoing creation.');
            }
        }
        $relationships = $world->relationships()->where(fn ($query) => $query->where('source_key', $key)->orWhere('target_key', $key))->get();
        foreach ($relationships as $relationship) {
            if (! in_array('relationship:'.$relationship->id, $changedKeys, true)) {
                ProposalTypes::invalid('New relationships depend on this record. Review them before undoing its creation.');
            }
        }
        if ($kind === 'event') {
            foreach ($world->arcs()->whereHas('beats', fn ($query) => $query->where('event_id', $id))->get() as $arc) {
                if (! in_array('arc:'.$arc->id, $changedKeys, true)) {
                    ProposalTypes::invalid('New arc beats depend on this event. Review them before Undo.');
                }
            }
            foreach ($world->knowledge()->get() as $knowledge) {
                if (collect($knowledge->knowers ?? [])->contains('event_id', $id) && ! in_array('knowledge:'.$knowledge->id, $changedKeys, true)) {
                    ProposalTypes::invalid('New knowledge depends on this event.');
                }
            }
        }
        if ($kind === 'calendar' && $world->events()->where('calendar_id', $id)->whereNotIn('id', array_map(fn ($entry) => (int) substr($entry, 6), array_filter($changedKeys, fn ($entry) => str_starts_with($entry, 'event:'))))->exists()) {
            ProposalTypes::invalid('New events depend on this calendar.');
        }
        if (in_array($kind, ['person', 'entry', 'system'], true)) {
            foreach (['comparisons' => 'subjects', 'investigations' => 'subjects', 'knowledge' => 'knowers'] as $relation => $field) {
                $recordKind = match ($relation) {
                    'comparisons' => 'comparison','investigations' => 'investigation','knowledge' => 'knowledge'
                };
                foreach ($world->{$relation}()->get() as $record) {
                    if (collect($record->{$field} ?? [])->contains('key', $key) && ! in_array($recordKind.':'.$record->id, $changedKeys, true)) {
                        ProposalTypes::invalid('New structured records depend on this subject.');
                    }
                }
            }
        }
        if (in_array($kind, ['person', 'system'], true)) {
            $column = $kind === 'person' ? 'person_id' : 'system_id';
            foreach ($world->alignmentCharts()->whereHas('placements', fn ($query) => $query->where($column, $id))->get() as $chart) {
                if (! in_array('alignment:'.$chart->id, $changedKeys, true)) {
                    ProposalTypes::invalid('New placements depend on this subject.');
                }
            }
        }
        if ($kind === 'person') {
            foreach ($world->arcs()->where('person_id', $id)->get() as $arc) {
                if (! in_array('arc:'.$arc->id, $changedKeys, true)) {
                    ProposalTypes::invalid('New arcs belong to this character.');
                }
            }
        }
        if ($kind === 'entry') {
            foreach ($world->maps()->get() as $map) {
                if (collect($map->pins ?? [])->contains('entry_id', $id) && ! in_array('map:'.$map->id, $changedKeys, true)) {
                    ProposalTypes::invalid('New map pins depend on this entry.');
                }
            }
        }
        if ($kind === 'system' && $this->context->target($world, $key)->variations()->whereNotIn('manuscript_id', $sameBatchBooks)->exists()) {
            ProposalTypes::invalid('New manuscript variations depend on this system.');
        }
        if (str_starts_with($key, 'person:')) {
            $person = $this->context->target($world, $key);
            foreach ($person->events as $event) {
                $captured = collect($changes)->contains(fn ($entry) => ($entry['participant']['event'] ?? null) === 'event:'.$event->id && ($entry['participant']['person'] ?? null) === $key);
                if (! $captured && ! in_array('event:'.$event->id, $changedKeys, true)) {
                    ProposalTypes::invalid('New event appearances depend on this character. Review them before undoing its creation.');
                }
            }
        }
    }
}
