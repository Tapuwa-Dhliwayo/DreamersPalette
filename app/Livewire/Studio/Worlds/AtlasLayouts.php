<?php

namespace App\Livewire\Studio\Worlds;

use App\Enums\AtlasJobKind;
use App\Enums\AtlasJobStatus;
use App\Enums\AtlasLayoutStatus;
use App\Models\AtlasJob;
use App\Models\AtlasLayout;
use App\Models\World;
use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasGeometry;
use App\Services\Worldbuilding\AtlasJobs;
use App\Services\Worldbuilding\AtlasReading;
use App\Services\Worldbuilding\GeographyExtraction;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

/** Whether the atlas is the world's established map, establishing it, and other layouts kept beside it. */
class AtlasLayouts extends Component
{
    /** Enough to compare without the page becoming a gallery. */
    private const KEPT = 4;

    public World $world;

    public int $mapId;

    /** The establish job this page is waiting on, so it can say how it ended. */
    public ?int $establishing = null;

    public string $notice = '';

    public function mount(World $world, int $mapId): void
    {
        Gate::authorize('view', $world);
        $this->world = $world;
        $this->mapId = $mapId;
    }

    public function establish(int $expectedRevision, AtlasJobs $jobs): void
    {
        Gate::authorize('update', $this->world);
        $this->notice = '';
        $map = $this->map();
        if ($map->revision !== $expectedRevision) {
            throw ValidationException::withMessages(['conflict' => 'The map changed in another window. Look at it again before establishing it.']);
        }
        $this->establishing = $jobs->establish($map, $map->currentVersion(), auth()->id())->id;
    }

    /** History restored or established a revision; show whether the new one is established. */
    #[On('atlas-map-changed')]
    public function refreshMap(): void {}

    /** Map history asked to establish an earlier revision. */
    #[On('atlas-establishing')]
    public function follow(int $job): void
    {
        $this->notice = '';
        $this->establishing = $job;
    }

    public function drawLayout(AtlasJobs $jobs, AtlasReading $reader, GeographyExtraction $extraction): void
    {
        Gate::authorize('update', $this->world);
        $this->notice = '';
        if ($reader->current($this->world)?->isActive() || $extraction->progress($this->world)['pending'] > 0) {
            $this->notice = 'Read the pending records first.';

            return;
        }
        if (AtlasLayout::where('world_map_id', $this->mapId)->kept()->count() >= self::KEPT) {
            $this->notice = 'Discard a layout before drawing another.';

            return;
        }
        $jobs->drawLayout($this->map(), $extraction->currentReadings($this->world), auth()->id());
    }

    public function choose(int $layoutId, int $expectedRevision, AtlasGeometry $geometry, AtlasJobs $jobs): void
    {
        Gate::authorize('update', $this->world);
        $map = $this->map();
        $layout = AtlasLayout::where('world_map_id', $map->id)->findOrFail($layoutId);
        if (! $layout->isReady()) {
            throw ValidationException::withMessages(['conflict' => 'This layout is no longer available.']);
        }
        $manifest = json_decode($geometry->manifestText($layout->manifest), true, flags: JSON_THROW_ON_ERROR);
        $image = $geometry->preview($layout->manifest, $layout->realms[0], ...AtlasJobs::REVIEW);
        $map->chooseLayout($layout, $manifest, $image, $expectedRevision, auth()->id());
        $jobs->previewVersion($map->refresh()->currentVersion(), auth()->id());
        $this->notice = 'This layout is now your world’s map. The previous map is in Map history.';
        $this->dispatch('atlas-map-changed');
    }

    public function discard(int $layoutId): void
    {
        Gate::authorize('update', $this->world);
        AtlasLayout::where('world_map_id', $this->mapId)->kept()->findOrFail($layoutId)->discard();
    }

    private function map(): WorldMap
    {
        return $this->world->atlasMaps()->findOrFail($this->mapId);
    }

    /** Says how a followed establish job ended, once, and tells the page the map changed. */
    private function settle(?AtlasJob $job): void
    {
        if ($job === null || $job->isActive()) {
            return;
        }
        $this->establishing = null;
        $this->notice = match (true) {
            $job->status === AtlasJobStatus::Failed => 'The map could not be established. Try again.',
            isset($job->result['skipped']) => 'The map changed before it could be established, so nothing was changed.',
            default => 'This is now your world’s established map.',
        };
        $this->dispatch('atlas-map-changed');
    }

    public function render(AtlasJobs $jobs, GeographyExtraction $extraction)
    {
        $map = $this->map();
        $this->settle($this->establishing ? AtlasJob::find($this->establishing) : null);
        $current = $map->currentVersion();
        $layouts = AtlasLayout::with('readingSet')->where('world_map_id', $map->id)->kept()->orderBy('id')->get();
        $readings = $layouts->isEmpty() ? collect() : $extraction->currentReadings($this->world);
        $layoutJobs = AtlasJob::where('world_map_id', $map->id)->where('kind', AtlasJobKind::Layout)
            ->whereIn('status', [AtlasJobStatus::Queued, AtlasJobStatus::Running])->get()->keyBy(fn (AtlasJob $job) => $job->input['layout_id']);
        $establishJob = $jobs->activeJob($map, AtlasJobKind::Establish);

        return view('livewire.studio.worlds.atlas-layouts', [
            'map' => $map,
            'established' => $current?->manifest !== null,
            'picture' => $current?->previews->firstWhere('realm', 'surface') ?? $current?->previews->first(),
            'establishJob' => $establishJob,
            'layouts' => $layouts,
            'layoutJobs' => $layoutJobs,
            'outdated' => $layouts->mapWithKeys(fn (AtlasLayout $layout) => [$layout->id => ! $layout->readingSet->matches($readings)]),
            'working' => $establishJob !== null || $this->establishing !== null || $layouts->contains('status', AtlasLayoutStatus::Preparing),
            'full' => $layouts->count() >= self::KEPT,
        ]);
    }
}
