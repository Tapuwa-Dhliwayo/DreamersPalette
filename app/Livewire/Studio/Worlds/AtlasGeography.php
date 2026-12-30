<?php

namespace App\Livewire\Studio\Worlds;

use App\Models\AtlasReadingSet;
use App\Models\World;
use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasCompiler;
use App\Services\Worldbuilding\AtlasJobs;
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

    public function generate(AtlasCompiler $compiler, AtlasReading $reader, GeographyExtraction $extraction, AtlasJobs $jobs)
    {
        Gate::authorize('update', $this->world);
        $this->notice = '';
        if ($this->readingWarning($reader, $extraction) !== null) {
            return null;
        }
        $seed = Str::slug($this->world->name).'-'.random_int(1000, 9999);
        $readings = $extraction->currentReadings($this->world);
        $compiled = $compiler->compile($this->world, $seed, $readings);
        if ($compiled['definition'] === null) {
            $this->notice = 'There is nothing to draw yet: no spatial memberships could be resolved from these records.';

            return null;
        }
        $readingSet = AtlasReadingSet::capture($this->world, $readings);
        $map = DB::transaction(function () use ($compiled, $readingSet): WorldMap {
            World::whereKey($this->world->id)->lockForUpdate()->firstOrFail();

            return WorldMap::buildFromWorld($this->world, $this->world->name.' atlas', $compiled['definition'], $compiled['source'], auth()->id(), $readingSet);
        });
        $jobs->previewVersion($map->currentVersion(), auth()->id());

        return $this->redirectRoute('studio.world.map.atlas', ['world' => $this->world, 'map' => $map->id]);
    }

    public function rebuild(AtlasCompiler $compiler, AtlasReading $reader, GeographyExtraction $extraction, AtlasJobs $jobs, int $revision, ?int $baselineRevision = null, bool $regenerate = false)
    {
        Gate::authorize('update', $this->world);
        $this->notice = '';
        if ($this->readingWarning($reader, $extraction) !== null) {
            return null;
        }
        $map = $this->world->atlasMaps()->findOrFail($this->mapId);
        if ($map->currentManifest() !== null) {
            // Its land may have come from accepted additions that a rebuild would draw again from the definition.
            $this->notice = 'This map is established: it grows through Check for new geography. Draw another layout to redesign it.';

            return null;
        }
        $seed = $map->atlas_definition['seed'] ?? Str::slug($this->world->name);
        $baseline = null;
        if (! $regenerate && ($map->atlas_definition['kind'] ?? null) === 'multi-realm'
            && collect($map->atlas_definition['anchors']['landmasses'])->contains('realm', 'surface')) {
            $baseline = $map->surfaceBaseline($baselineRevision ?? $map->atlas_definition['rules']['baseline']['revision'] ?? $revision);
            $seed = $baseline['seed'];
        }
        $readings = $extraction->currentReadings($this->world);
        $compiled = match ($map->atlas_definition['kind'] ?? null) {
            'city' => $compiler->city($this->world, (int) $map->atlas_definition['city']['settlement'], $seed, $readings),
            default => $compiler->compile($this->world, $seed, $readings, $baseline, $regenerate ? null : $map->atlas_definition),
        };
        if ($compiled === null || $compiled['definition'] === null) {
            $this->notice = 'There is nothing to draw: the records no longer describe this place.';

            return null;
        }
        $readingSet = AtlasReadingSet::capture($this->world, $readings);
        $map->rebuildFromWorld($compiled['definition'], $compiled['source'], $revision, auth()->id(), $baseline, $readingSet);
        $jobs->previewVersion($map->refresh()->currentVersion(), auth()->id());

        return $this->redirectRoute('studio.world.map.atlas', ['world' => $this->world, 'map' => $map->id]);
    }

    private function readingWarning(AtlasReading $reader, GeographyExtraction $extraction): ?string
    {
        if ($reader->current($this->world)?->isActive()) {
            return 'Reading world records. Map generation will be available once all readings are current.';
        }

        $pending = $extraction->progress($this->world)['pending'];
        if ($pending === 0) {
            return null;
        }

        $records = $pending === 1 ? '1 record is' : number_format($pending).' records are';

        return 'Map generation paused. '.$records.' pending. Read the pending records before generating. Saved revisions remain available.';
    }

    /** Records archived since the map drew them. Their places stay on the map until the author decides otherwise. */
    private function archivedOnMap(?WorldMap $map): array
    {
        $ids = collect($map?->atlas_definition['rules']['entities'] ?? [])->pluck('entryId')->filter()->map(fn ($id) => (int) $id)->unique();

        return $ids->isEmpty() ? [] : $this->world->entries()->onlyTrashed()->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id')->all();
    }

    #[On('atlas-reading-updated')]
    #[On('atlas-map-changed')]
    public function refreshGeography(): void {}

    public function render(GeographyExtraction $extraction, AtlasCompiler $compiler, AtlasReading $reader)
    {
        $readings = $extraction->currentReadings($this->world);
        $source = $extraction->sourceFingerprint($readings);
        $map = $this->mapId ? $this->world->atlasMaps()->find($this->mapId) : null;
        $settlement = $map?->atlas_definition['city']['settlement'] ?? null;
        $warning = $this->readingWarning($reader, $extraction);
        $saved = $map?->atlas_definition['rules']['compilationReport'] ?? null;
        // A partial reread must never replace a complete map's report.
        $showSaved = $saved !== null && ($warning !== null || $map->atlas_source === $source);
        $report = $warning === null && ! $showSaved && $readings->isNotEmpty()
            ? Cache::remember("atlas-report:{$this->world->id}:{$source}", now()->addDay(), fn (): array => $compiler->compile($this->world, 'report', $readings)['report'])
            : null;

        return view('livewire.studio.worlds.atlas-geography', [
            'coverage' => $warning === null && $readings->isNotEmpty()
                ? Cache::remember("atlas-coverage:{$this->world->id}:{$source}", now()->addDay(), fn (): array => $extraction->coverageAudit($this->world))
                : null,
            'readingWarning' => $warning,
            'savedReport' => $showSaved,
            'report' => $showSaved ? $saved : $report,
            'map' => $map,
            'mapIsStale' => $map?->isBuiltFromWorld() && $map->atlas_source !== $source,
            'frozen' => $map?->currentManifest() !== null,
            'archivedOnMap' => $this->archivedOnMap($map),
            'foundationMap' => $map?->canBeEstablished() ?? false,
            'cityNotes' => $settlement !== null ? ($compiler->city($this->world, (int) $settlement, 'notes', $readings)['notes'] ?? []) : [],
        ]);
    }
}
