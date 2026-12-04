<?php

namespace App\Livewire\Studio\Worlds;

use App\Models\World;
use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasCompiler;
use App\Services\Worldbuilding\GeographyExtraction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * The Atlas page's view of the world's geography: reading the records, what the reading found,
 * and building or rebuilding a map from it. Reading runs in steps the page chains one after
 * another, so progress is real and leaving the page simply pauses it.
 */
class AtlasGeography extends Component
{
    public World $world;

    public ?int $mapId = null;

    public bool $reading = false;

    /** Records that failed during this reading; they are not retried until the next one. */
    public array $failedKeys = [];

    public string $notice = '';

    public function mount(World $world, ?int $mapId = null): void
    {
        Gate::authorize('view', $world);
        $this->world = $world;
        $this->mapId = $mapId;
    }

    public function startReading(GeographyExtraction $extraction): void
    {
        Gate::authorize('update', $this->world);
        if (! $extraction->isConfigured()) {
            $this->notice = 'Reading needs the extraction service key, which is not set on this server.';

            return;
        }
        $this->reading = true;
        $this->failedKeys = [];
        $this->notice = '';
        $this->step($extraction);
    }

    public function step(GeographyExtraction $extraction): void
    {
        Gate::authorize('update', $this->world);
        if (! $this->reading) {
            return;
        }
        $result = $extraction->readNext($this->world, (int) config('atlas.batch'), $this->failedKeys);
        $this->failedKeys = array_values(array_unique([...$this->failedKeys, ...$result['failed']]));
        $remaining = count(array_diff($this->pendingKeys($extraction), $this->failedKeys));
        if ($remaining === 0 && ! $result['busy']) {
            $this->reading = false;
            $this->notice = $this->failedKeys === []
                ? 'Every record is read.'
                : count($this->failedKeys).' records could not be read this time; their last reading, if any, is kept. Read again later to retry them.';

            return;
        }
        // The page asks for the next step once this one has answered.
        $this->dispatch('atlas-read-step');
    }

    public function stopReading(): void
    {
        $this->reading = false;
        $this->notice = 'Reading paused. Records already read are kept.';
    }

    public function generate(AtlasCompiler $compiler, GeographyExtraction $extraction)
    {
        Gate::authorize('update', $this->world);
        $seed = Str::slug($this->world->name).'-'.random_int(1000, 9999);
        $compiled = $compiler->compile($this->world, $seed);
        if ($compiled['definition'] === null) {
            $this->notice = 'There is nothing to draw yet: no continent or island has been read from the records.';

            return null;
        }
        $map = DB::transaction(function () use ($compiled, $extraction): WorldMap {
            World::whereKey($this->world->id)->lockForUpdate()->firstOrFail();

            return WorldMap::buildFromWorld($this->world, $this->world->name.' atlas', $compiled['definition'], $extraction->sourceFingerprint($this->world), auth()->id());
        });

        return $this->redirectRoute('studio.world.map.atlas', ['world' => $this->world, 'map' => $map->id]);
    }

    public function rebuild(AtlasCompiler $compiler, GeographyExtraction $extraction, int $revision)
    {
        Gate::authorize('update', $this->world);
        $map = $this->world->atlasMaps()->findOrFail($this->mapId);
        $compiled = $compiler->compile($this->world, $map->atlas_definition['seed'] ?? Str::slug($this->world->name));
        if ($compiled['definition'] === null) {
            $this->notice = 'There is nothing to draw: no continent or island has been read from the records.';

            return null;
        }
        $map->rebuildFromWorld($compiled['definition'], $extraction->sourceFingerprint($this->world), $revision, auth()->id());

        return $this->redirectRoute('studio.world.map.atlas', ['world' => $this->world, 'map' => $map->id]);
    }

    private function pendingKeys(GeographyExtraction $extraction): array
    {
        $progress = $extraction->progress($this->world);

        return $progress['pending_keys'];
    }

    public function render(GeographyExtraction $extraction, AtlasCompiler $compiler)
    {
        $progress = $extraction->progress($this->world);
        $source = $extraction->sourceFingerprint($this->world);
        $map = $this->mapId ? $this->world->atlasMaps()->find($this->mapId) : null;
        // The report only changes when a reading does, so it is compiled once per geography.
        $report = $progress['read'] > 0
            ? Cache::remember("atlas-report:{$this->world->id}:{$source}", now()->addDay(), fn (): array => $compiler->compile($this->world, 'report')['report'])
            : null;

        return view('livewire.studio.worlds.atlas-geography', [
            'progress' => $progress,
            'report' => $report,
            'map' => $map,
            'mapIsStale' => $map?->isBuiltFromWorld() && $map->atlas_source !== $source,
            'configured' => $extraction->isConfigured(),
        ]);
    }
}
