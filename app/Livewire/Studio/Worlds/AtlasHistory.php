<?php

namespace App\Livewire\Studio\Worlds;

use App\Enums\AtlasJobStatus;
use App\Livewire\Forms\Worlds\MilestoneForm;
use App\Models\AtlasJob;
use App\Models\MapMilestone;
use App\Models\MapVersion;
use App\Models\World;
use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasJobs;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

/** An atlas's revisions with their previews: look back, name milestones and restore. */
class AtlasHistory extends Component
{
    private const LISTED = 8;

    public World $world;

    public int $mapId;

    public ?int $revision = null;

    public ?int $compareRevision = null;

    public string $realm = 'surface';

    public bool $showAll = false;

    public bool $naming = false;

    public MilestoneForm $milestone;

    public function mount(World $world, int $mapId): void
    {
        Gate::authorize('view', $world);
        $this->world = $world;
        $this->mapId = $mapId;
    }

    /** Another part of the page changed the atlas; show its new revision. */
    #[On('atlas-map-changed')]
    public function showCurrent(): void
    {
        $this->revision = null;
    }

    public function select(int $revision): void
    {
        $this->revision = $revision;
    }

    public function nameMilestone(): void
    {
        Gate::authorize('update', $this->world);
        $this->milestone->name = $this->milestones()->get($this->selectedRevision())?->name ?? '';
        $this->milestone->resetValidation();
        $this->naming = true;
    }

    public function saveMilestone(): void
    {
        Gate::authorize('update', $this->world);
        MapMilestone::updateOrCreate(
            ['world_map_id' => $this->mapId, 'revision' => $this->selectedRevision()],
            ['name' => $this->milestone->name(), 'created_by' => auth()->id()],
        );
        $this->naming = false;
    }

    public function removeMilestone(): void
    {
        Gate::authorize('update', $this->world);
        MapMilestone::where('world_map_id', $this->mapId)->where('revision', $this->selectedRevision())->delete();
        $this->naming = false;
    }

    public function restore(int $expectedRevision, AtlasJobs $jobs): void
    {
        Gate::authorize('update', $this->world);
        $map = $this->world->maps()->findOrFail($this->mapId);
        $map->restoreVersion($this->version($map, $this->selectedRevision()), $expectedRevision, auth()->id());
        $jobs->previewVersion($map->refresh()->currentVersion(), auth()->id());
        $this->revision = $map->revision;
        $this->dispatch('atlas-map-changed');
    }

    /** Freezes the selected revision as the established map, in the background; the Atlas page follows the job. */
    public function establish(int $expectedRevision, AtlasJobs $jobs): void
    {
        Gate::authorize('update', $this->world);
        $map = $this->world->maps()->findOrFail($this->mapId);
        if ($map->revision !== $expectedRevision) {
            throw ValidationException::withMessages(['conflict' => 'The map changed in another window. Look at it again before establishing a revision.']);
        }
        $job = $jobs->establish($map, $this->version($map, $this->selectedRevision()), auth()->id());
        $this->dispatch('atlas-establishing', job: $job->id);
    }

    private function selectedRevision(): int
    {
        return $this->revision ?? $this->map()->revision;
    }

    private function map(): WorldMap
    {
        return $this->world->maps()->withTrashed()->findOrFail($this->mapId);
    }

    private function version(WorldMap $map, int $revision): MapVersion
    {
        return $map->versions()->where('revision', $revision)->firstOrFail();
    }

    private function milestones()
    {
        return MapMilestone::where('world_map_id', $this->mapId)->get()->keyBy('revision');
    }

    public function render()
    {
        $map = $this->map();
        $versions = $map->versions()->with('previews')->orderByDesc('revision')->get();
        $selected = $versions->firstWhere('revision', $this->selectedRevision()) ?? $versions->first();
        $realms = collect($selected?->snapshot['atlas_definition']['realms'] ?? [])->pluck('name', 'id');
        // Realms in the order the map defines them, which puts the surface first.
        $previews = collect($realms)->keys()->mapWithKeys(fn (string $id) => [$id => $selected->previews->firstWhere('realm', $id)])->filter();
        if (! $previews->has($this->realm) && $previews->isNotEmpty()) {
            $this->realm = $previews->keys()->first();
        }

        $comparisons = $versions->reject(fn ($version) => $version === $selected)
            ->mapWithKeys(fn ($version) => [$version->revision => $version->previews->firstWhere('realm', $this->realm)])->filter();

        return view('livewire.studio.worlds.atlas-history', [
            'comparisons' => $comparisons,
            'comparison' => $comparisons->get($this->compareRevision),
            'map' => $map,
            'versions' => $this->showAll ? $versions : $versions->take(self::LISTED),
            'total' => $versions->count(),
            'selected' => $selected,
            'previews' => $previews,
            'realms' => $realms,
            'milestones' => $this->milestones(),
            'established' => $map->currentManifest() !== null,
            'foundationMap' => $map->canBeEstablished(),
            'drawing' => AtlasJob::where('world_map_id', $this->mapId)->whereIn('status', [AtlasJobStatus::Queued, AtlasJobStatus::Running])->exists(),
        ]);
    }
}
