<?php

namespace App\Livewire\Studio\Worlds;

use App\Enums\AtlasProposalStatus;
use App\Models\AtlasJob;
use App\Models\AtlasProposal;
use App\Models\World;
use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasGeometry;
use App\Services\Worldbuilding\AtlasJobs;
use App\Services\Worldbuilding\AtlasReading;
use App\Services\Worldbuilding\GeographyExtraction;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/** New places from the records, placed around the established atlas for the author to accept. */
class AtlasProposalReview extends Component
{
    public World $world;

    public int $mapId;

    /** The proposed keys the author is keeping. */
    public array $kept = [];

    /** The proposal `$kept` was chosen from; a new proposal starts with every place kept. */
    public ?int $keptFrom = null;

    public string $realm = 'surface';

    public string $notice = '';

    public function mount(World $world, int $mapId): void
    {
        Gate::authorize('view', $world);
        $this->world = $world;
        $this->mapId = $mapId;
    }

    public function check(AtlasJobs $jobs, AtlasReading $reader, GeographyExtraction $extraction): void
    {
        Gate::authorize('update', $this->world);
        $this->notice = '';
        if ($reader->current($this->world)?->isActive() || $extraction->progress($this->world)['pending'] > 0) {
            $this->notice = 'Read the pending records first.';

            return;
        }
        $jobs->proposeAdditions($this->map(), $extraction->currentReadings($this->world), auth()->id());
        $this->kept = [];
    }

    /** Places only the kept keys, from the same readings as the proposal they came from. */
    public function recheck(AtlasJobs $jobs): void
    {
        Gate::authorize('update', $this->world);
        $proposal = $this->proposal();
        $kept = array_values(array_intersect($proposal?->additions ?? [], $this->kept));
        if ($kept === []) {
            $this->notice = 'Keep at least one place, or dismiss the check.';

            return;
        }
        $jobs->proposeAdditions($this->map(), $proposal->readingSet->records(), auth()->id(), $kept);
        $this->kept = [];
    }

    public function accept(AtlasGeometry $geometry, AtlasJobs $jobs, GeographyExtraction $extraction): void
    {
        Gate::authorize('update', $this->world);
        $map = $this->map();
        $proposal = $this->proposal();
        if ($proposal === null || ! $this->keepsEverything($proposal)) {
            throw ValidationException::withMessages(['conflict' => 'Check again with the places you kept before adding them.']);
        }
        // A reading may have moved or removed a place since the check; adding it as read then would map superseded canon.
        if ($this->isOutdated($proposal, $extraction)) {
            throw ValidationException::withMessages(['conflict' => 'The records changed after this check. Check again before adding these places.']);
        }
        $manifest = json_decode($geometry->manifestText($proposal->candidate_manifest), true, flags: JSON_THROW_ON_ERROR);
        $image = $geometry->preview($proposal->candidate_manifest, 'surface', ...AtlasJobs::REVIEW);
        $map->acceptProposal($proposal, $manifest, $image, auth()->id());
        $jobs->previewVersion($map->refresh()->currentVersion(), auth()->id());
        $count = count($proposal->additions);
        $this->notice = $count === 1 ? '1 place added to the atlas.' : "{$count} places added to the atlas.";
        $this->dispatch('atlas-map-changed');
    }

    public function dismiss(): void
    {
        Gate::authorize('update', $this->world);
        $this->proposal()?->decide(AtlasProposalStatus::Dismissed, auth()->id());
        $this->kept = [];
    }

    private function isOutdated(AtlasProposal $proposal, GeographyExtraction $extraction): bool
    {
        return ! $proposal->readingSet->matches($extraction->currentReadings($this->world));
    }

    private function keepsEverything(AtlasProposal $proposal): bool
    {
        $kept = $this->kept;
        $offered = $proposal->additions ?? [];
        sort($kept);
        sort($offered);

        return $kept === $offered;
    }

    /** The records a problem names, by the entry id inside each feature key (e.g. "e674"). */
    private function namesOf(array $features): array
    {
        $ids = collect($features)->map(fn (string $key) => preg_match('/^e(\d+)$/', $key, $match) ? (int) $match[1] : null)->filter();

        return $ids->isEmpty() ? [] : $this->world->entries()->whereIn('id', $ids)->orderBy('name')->pluck('name')->all();
    }

    private function map(): WorldMap
    {
        return $this->world->atlasMaps()->findOrFail($this->mapId);
    }

    private function proposal(): ?AtlasProposal
    {
        $statuses = array_filter(AtlasProposalStatus::cases(), fn (AtlasProposalStatus $status) => $status->isOpen());

        return AtlasProposal::where('world_map_id', $this->mapId)->whereIn('status', $statuses)->latest('id')->first();
    }

    public function render(GeographyExtraction $extraction)
    {
        $map = $this->map();
        $proposal = $this->proposal();
        if ($proposal?->status === AtlasProposalStatus::Ready && $this->keptFrom !== $proposal->id) {
            $this->kept = $proposal->additions;
            $this->keptFrom = $proposal->id;
        }
        $job = $proposal?->status === AtlasProposalStatus::Preparing
            ? AtlasJob::where('proposal_id', $proposal->id)->latest('id')->first()
            : null;
        $realms = $proposal?->review ? app(AtlasJobs::class)->reviewRealms($proposal->review) : [];
        if ($realms && ! in_array($this->realm, $realms, true)) {
            $this->realm = $realms[0];
        }

        return view('livewire.studio.worlds.atlas-proposal-review', [
            'map' => $map,
            'proposal' => $proposal,
            'job' => $job,
            'stale' => $proposal !== null && $proposal->parent_revision !== $map->revision,
            'outdated' => $proposal !== null && $proposal->status !== AtlasProposalStatus::Preparing
                && $this->isOutdated($proposal, $extraction),
            'keepsEverything' => $proposal !== null && $this->keepsEverything($proposal),
            'realms' => $realms,
            'realmNames' => collect($map->atlas_definition['realms'] ?? [])->pluck('name', 'id'),
            'changes' => collect($proposal?->review['changes'] ?? []),
            'unchanged' => collect($map->atlas_definition['realms'] ?? [])->pluck('id')
                ->mapWithKeys(fn (string $id) => [$id => $proposal?->review['unchanged'][$id] ?? 0])->filter()->all(),
            'blockers' => collect($proposal?->checks['blockers'] ?? []),
            'notices' => collect($proposal?->checks['notices'] ?? []),
            'concerns' => $this->namesOf($proposal?->problem_features ?? []),
        ]);
    }
}
