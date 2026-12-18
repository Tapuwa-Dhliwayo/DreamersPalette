<?php

namespace App\Livewire\Studio\Worlds;

use App\Models\World;
use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasCompiler;
use App\Services\Worldbuilding\AtlasReading;
use App\Services\Worldbuilding\GeographyExtraction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Shows the accepted geography and builds maps from it. Reading is handled separately.
 */
class AtlasGeography extends Component
{
    public World $world;

    public ?int $mapId = null;

    public string $notice = '';

    public function mount(World $world, ?int $mapId = null): void
    {
        Gate::authorize('view', $world);
        $this->world = $world;
        $this->mapId = $mapId;
    }

    public function generate(AtlasCompiler $compiler, AtlasReading $reader)
    {
        Gate::authorize('update', $this->world);
        if ($reader->current($this->world)?->isActive()) {
            $this->notice = 'Wait for the current reading to finish or pause it before building a map.';

            return null;
        }
        $seed = Str::slug($this->world->name).'-'.random_int(1000, 9999);
        $compiled = $compiler->compile($this->world, $seed);
        if ($compiled['definition'] === null) {
            $this->notice = 'There is nothing to draw yet: no continent or island has been read from the records.';

            return null;
        }
        $map = DB::transaction(function () use ($compiled): WorldMap {
            World::whereKey($this->world->id)->lockForUpdate()->firstOrFail();

            return WorldMap::buildFromWorld($this->world, $this->world->name.' atlas', $compiled['definition'], $compiled['source'], auth()->id());
        });

        return $this->redirectRoute('studio.world.map.atlas', ['world' => $this->world, 'map' => $map->id]);
    }

    public function rebuild(AtlasCompiler $compiler, AtlasReading $reader, int $revision, ?int $baselineRevision = null, bool $regenerate = false)
    {
        Gate::authorize('update', $this->world);
        if ($reader->current($this->world)?->isActive()) {
            $this->notice = 'Wait for the current reading to finish or pause it before building a map.';

            return null;
        }
        $map = $this->world->atlasMaps()->findOrFail($this->mapId);
        $seed = $map->atlas_definition['seed'] ?? Str::slug($this->world->name);
        $baseline = null;
        if (! $regenerate && ($map->atlas_definition['kind'] ?? null) === 'multi-realm'
            && collect($map->atlas_definition['anchors']['landmasses'])->contains('realm', 'surface')) {
            $baseline = $map->surfaceBaseline($baselineRevision ?? $map->atlas_definition['rules']['baseline']['revision'] ?? $revision);
            $seed = $baseline['seed'];
        }
        $compiled = match ($map->atlas_definition['kind'] ?? null) {
            'city' => $compiler->city($this->world, (int) $map->atlas_definition['city']['settlement'], $seed),
            default => $compiler->compile($this->world, $seed, baseline: $baseline),
        };
        if ($compiled === null || $compiled['definition'] === null) {
            $this->notice = 'There is nothing to draw: the records no longer describe this place.';

            return null;
        }
        $map->rebuildFromWorld($compiled['definition'], $compiled['source'], $revision, auth()->id(), $baseline);

        return $this->redirectRoute('studio.world.map.atlas', ['world' => $this->world, 'map' => $map->id]);
    }

    #[On('atlas-reading-updated')]
    public function refreshGeography(): void {}

    public function render(GeographyExtraction $extraction, AtlasCompiler $compiler, AtlasReading $reader)
    {
        $readings = $extraction->currentReadings($this->world);
        $source = $extraction->sourceFingerprint($readings);
        $map = $this->mapId ? $this->world->atlasMaps()->find($this->mapId) : null;
        $settlement = $map?->atlas_definition['city']['settlement'] ?? null;
        // The source includes the map format and accepted readings.
        $report = $readings->isNotEmpty()
            ? Cache::remember("atlas-report:{$this->world->id}:{$source}", now()->addDay(), fn (): array => $compiler->compile($this->world, 'report', $readings)['report'])
            : null;

        return view('livewire.studio.worlds.atlas-geography', [
            'reading' => $reader->current($this->world)?->isActive() ?? false,
            'report' => $report,
            'map' => $map,
            'mapIsStale' => $map?->isBuiltFromWorld() && $map->atlas_source !== $source,
            'cityNotes' => $settlement !== null ? ($compiler->city($this->world, (int) $settlement, 'notes', $readings)['notes'] ?? []) : [],
        ]);
    }
}
