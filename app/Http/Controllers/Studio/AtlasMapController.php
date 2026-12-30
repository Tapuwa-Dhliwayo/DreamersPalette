<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\SaveAtlasMapRequest;
use App\Models\World;
use App\Models\WorldMap;
use App\Models\WorldRelationship;
use App\Services\Worldbuilding\AtlasCompiler;
use App\Services\Worldbuilding\AtlasJobs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AtlasMapController extends Controller
{
    public function show(Request $request, World $world, int $map)
    {
        Gate::authorize('update', $world);
        $atlas = $this->findAtlas($world, $map);
        // An earlier frozen revision opens read only, from its own foundation.
        $retained = $request->integer('revision') && $request->integer('revision') !== $atlas->revision
            ? $atlas->versions()->where('revision', $request->integer('revision'))->whereNotNull('manifest')->firstOrFail()
            : null;

        $definition = $atlas->editorDefinition();
        $past = $request->has('past') && ! $retained;
        if ($past) {
            $index = filter_var($request->query('past'), FILTER_VALIDATE_INT);
            abort_if($index === false || $index < 0 || ! isset($definition['rules']['past'][$index]), 404);
            $view = app(AtlasCompiler::class)->historicalView($world, $definition, $index);
            if (! $view) {
                $record = $definition['rules']['past'][$index];

                return response()->view('atlas.past-unresolved', ['record' => $record, 'present' => $request->url()])
                    ->header('Cache-Control', 'private, no-store');
            }
            $definition = $view;
        }

        return response()->view('atlas.editor', [
            'title' => $atlas->title,
            'boot' => [
                'title' => $atlas->title, 'definition' => $definition, 'past' => $past, 'state' => $past ? null : $atlas->atlas_state, 'revision' => $atlas->revision, 'needsFirstSave' => ! $atlas->image_path,
                'saveUrl' => $past ? null : route('studio.world.map.atlas.save', [$world, $atlas->id]),
                'backUrl' => route('studio.world.maps', ['world' => $world, 'kind' => 'atlas', 'selected' => $atlas->id]),
                'links' => $this->links($world, $definition),
                'foundation' => $past ? null : $this->foundation($world, $atlas, $retained?->manifest ?? $atlas->currentManifest()),
                'viewing' => $retained?->revision,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function save(SaveAtlasMapRequest $request, World $world, int $map, AtlasJobs $jobs): JsonResponse
    {
        $revision = DB::transaction(function () use ($request, $world, $map): int {
            // Same lock order as the Maps screen: world first, then the map.
            World::whereKey($world->id)->lockForUpdate()->firstOrFail();
            $atlas = $world->maps()->withTrashed()->lockForUpdate()->findOrFail($map);
            if ($atlas->trashed() || ! $atlas->isAtlas()) {
                throw ValidationException::withMessages(['conflict' => 'This map is archived or is not a generated map, so it cannot be saved.']);
            }

            return $atlas->saveAtlas($request->state(), $request->integer('revision'), $request->file('preview'), $request->user()->id, $request->layout());
        });

        $saved = $this->findAtlas($world, $map)->currentVersion();
        if ($saved) {
            $jobs->previewVersion($saved, $request->user()->id);
        }

        return response()->json(['revision' => $revision])->header('Cache-Control', 'private, no-store');
    }

    /**
     * What the map's entry ids mean in this world: which entries exist, where they open and how
     * the world relates them. Read fresh on every open, never stored in the map definition.
     */
    private function links(World $world, array $definition): array
    {
        $referenced = collect($definition['rules']['entities'] ?? [])->pluck('entryId')->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $relationships = $world->relationships()->get()->filter(
            fn (WorldRelationship $relationship): bool => $referenced->contains($this->entryIdOf($relationship->source_key))
                || $referenced->contains($this->entryIdOf($relationship->target_key))
        );
        $wanted = $referenced->merge($relationships->flatMap(fn (WorldRelationship $relationship): array => [
            $this->entryIdOf($relationship->source_key), $this->entryIdOf($relationship->target_key),
        ]))->filter()->unique()->values();
        $entries = $world->entries()->whereIn('id', $wanted)->pluck('name', 'id');
        $side = fn (string $key, string $name): array => [
            'name' => $name,
            'id' => $entries->has($this->entryIdOf($key)) ? $this->entryIdOf($key) : null,
        ];

        return [
            // Opens in its own tab, so the placeholder is filled in by the editor.
            'entryUrl' => route('studio.world.develop', ['world' => $world, 'section' => 'entries', 'selected' => '__ID__']),
            'entries' => $entries,
            'relationships' => $relationships->map(fn (WorldRelationship $relationship): array => [
                'id' => $relationship->id,
                'label' => $relationship->displayLabel(),
                'period' => $relationship->period,
                'mutual' => $relationship->is_mutual,
                'source' => $side($relationship->source_key, $relationship->source_name),
                'target' => $side($relationship->target_key, $relationship->target_name),
            ])->values(),
        ];
    }

    /** A revision with frozen geometry opens from its own verified bytes, read-only for now. */
    private function foundation(World $world, WorldMap $atlas, ?string $manifest): ?array
    {
        return $manifest === null ? null : [
            'manifest' => $manifest,
            'manifestUrl' => route('studio.world.map.foundation', [$world, $atlas->id, $manifest]),
            'blobsUrl' => route('studio.world.map.foundation.blobs', [$world, $atlas->id, $manifest]),
        ];
    }

    private function entryIdOf(string $key): ?int
    {
        return str_starts_with($key, 'entry:') ? (int) substr($key, 6) : null;
    }

    private function findAtlas(World $world, int $map): WorldMap
    {
        $atlas = $world->maps()->findOrFail($map);
        abort_unless($atlas->isAtlas(), 404);

        return $atlas;
    }
}
