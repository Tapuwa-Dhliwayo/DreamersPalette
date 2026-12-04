<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\SaveAtlasMapRequest;
use App\Models\World;
use App\Models\WorldMap;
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

        return response()->view('atlas.editor', [
            'title' => $atlas->title,
            'boot' => [
                'title' => $atlas->title, 'definition' => $atlas->atlas_definition, 'state' => $atlas->atlas_state, 'revision' => $atlas->revision, 'needsFirstSave' => ! $atlas->image_path,
                'saveUrl' => route('studio.world.map.atlas.save', [$world, $atlas->id]),
                'backUrl' => route('studio.world.maps', ['world' => $world, 'kind' => 'atlas', 'selected' => $atlas->id]),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function save(SaveAtlasMapRequest $request, World $world, int $map): JsonResponse
    {
        $revision = DB::transaction(function () use ($request, $world, $map): int {
            // Same lock order as the Maps screen: world first, then the map.
            World::whereKey($world->id)->lockForUpdate()->firstOrFail();
            $atlas = $world->maps()->withTrashed()->lockForUpdate()->findOrFail($map);
            if ($atlas->trashed() || ! $atlas->isAtlas()) {
                throw ValidationException::withMessages(['conflict' => 'This map is archived or is not a generated map, so it cannot be saved.']);
            }

            return $atlas->saveAtlas($request->state(), $request->integer('revision'), $request->file('preview'), $request->user()->id);
        });

        return response()->json(['revision' => $revision])->header('Cache-Control', 'private, no-store');
    }

    private function findAtlas(World $world, int $map): WorldMap
    {
        $atlas = $world->maps()->findOrFail($map);
        abort_unless($atlas->isAtlas(), 404);

        return $atlas;
    }
}
