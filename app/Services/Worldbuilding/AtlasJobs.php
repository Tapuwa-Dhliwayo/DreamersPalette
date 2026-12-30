<?php

namespace App\Services\Worldbuilding;

use App\Enums\AtlasJobKind;
use App\Enums\AtlasJobStatus;
use App\Enums\AtlasLayoutStatus;
use App\Enums\AtlasProposalStatus;
use App\Models\AtlasJob;
use App\Models\AtlasLayout;
use App\Models\AtlasProposal;
use App\Models\AtlasReadingSet;
use App\Models\MapVersion;
use App\Models\MapVersionPreview;
use App\Models\WorldMap;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

/**
 * Runs atlas engine work outside the request: a job row is the record, a detached
 * `studio:atlas-job` process does the work under a lease, and the scheduler relaunches
 * work whose process died. A single worker runs at a time and works through the queue
 * oldest first: each engine process takes about 200 MB and the server is small and shared.
 */
class AtlasJobs
{
    private const LEASE_SECONDS = 300;

    private const MAX_ATTEMPTS = 3;

    /** The realm previews every revision gets, in pixels. */
    private const PREVIEW = [512, 320];

    /** A review image, and an accepted proposal's map picture: one pixel per surface cell. */
    public const REVIEW = [1024, 640];

    public function __construct(private AtlasGeometry $geometry, private AtlasCompiler $compiler) {}

    /**
     * Asks the engine to place what the records describe that the map does not show yet. The
     * readings are captured now, so the proposal is made from exactly what was read at the time.
     * `$selected` narrows it to the keys the author kept from an earlier proposal.
     */
    public function proposeAdditions(WorldMap $map, Collection $readings, int $authorId, ?array $selected = null): AtlasProposal
    {
        if ($map->hasProjections()) {
            throw ValidationException::withMessages(['conflict' => 'Adding individual features to frozen spaces is unsupported. Draw a separate layout to compare the new geography.']);
        }
        $readingSet = AtlasReadingSet::capture($map->world, $readings);
        $proposal = DB::transaction(function () use ($map, $readingSet, $authorId, $selected): AtlasProposal {
            AtlasProposal::where('world_map_id', $map->id)->whereIn('status', $this->openStatuses())
                ->update(['status' => AtlasProposalStatus::Superseded]);
            $proposal = AtlasProposal::create([
                'world_id' => $map->world_id, 'world_map_id' => $map->id, 'parent_revision' => $map->revision,
                'reading_set_id' => $readingSet->id, 'status' => AtlasProposalStatus::Preparing, 'selected' => $selected, 'created_by' => $authorId,
            ]);
            AtlasJob::create([
                'world_id' => $map->world_id, 'world_map_id' => $map->id, 'proposal_id' => $proposal->id, 'kind' => AtlasJobKind::Propose,
                'status' => AtlasJobStatus::Queued, 'input' => [], 'created_by' => $authorId,
            ]);

            return $proposal;
        });
        $this->launchUnlessWorking($proposal->id);

        return $proposal;
    }

    /**
     * Freezes a revision drawn before foundations existed as the established atlas, in the
     * background. The map must still be at the revision the author saw when they asked.
     */
    public function establish(WorldMap $map, MapVersion $version, int $authorId): AtlasJob
    {
        if ($version->world_map_id !== $map->id || $version->manifest !== null) {
            throw ValidationException::withMessages(['conflict' => 'This revision is already established; restore it instead.']);
        }
        $pending = $this->activeJob($map, AtlasJobKind::Establish);
        if ($pending !== null) {
            return $pending;
        }
        $job = AtlasJob::create([
            'world_id' => $map->world_id, 'world_map_id' => $map->id, 'kind' => AtlasJobKind::Establish, 'status' => AtlasJobStatus::Queued,
            'input' => ['version_id' => $version->id, 'expected_revision' => $map->revision], 'created_by' => $authorId,
        ]);
        $this->launchUnlessWorking($job->id);

        return $job;
    }

    /** Draws the whole world again with a new seed, beside the established atlas. */
    public function drawLayout(WorldMap $map, Collection $readings, int $authorId): AtlasLayout
    {
        $readingSet = AtlasReadingSet::capture($map->world, $readings);
        $layout = DB::transaction(function () use ($map, $readingSet, $authorId): AtlasLayout {
            $layout = AtlasLayout::create([
                'world_id' => $map->world_id, 'world_map_id' => $map->id, 'seed' => Str::slug($map->world->name).'-'.random_int(1000, 9999),
                'reading_set_id' => $readingSet->id, 'status' => AtlasLayoutStatus::Preparing, 'created_by' => $authorId,
            ]);
            AtlasJob::create([
                'world_id' => $map->world_id, 'world_map_id' => $map->id, 'kind' => AtlasJobKind::Layout, 'status' => AtlasJobStatus::Queued,
                'input' => ['layout_id' => $layout->id], 'created_by' => $authorId,
            ]);

            return $layout;
        });
        $this->launchUnlessWorking(AtlasJob::where('input->layout_id', $layout->id)->value('id'));

        return $layout;
    }

    public function activeJob(WorldMap $map, AtlasJobKind $kind): ?AtlasJob
    {
        return AtlasJob::where('world_map_id', $map->id)->where('kind', $kind)
            ->whereIn('status', [AtlasJobStatus::Queued, AtlasJobStatus::Running])->latest('id')->first();
    }

    /** Queues previews for a revision of a generated world map, unless it has them or is already queued. */
    public function previewVersion(MapVersion $version, int $authorId): ?AtlasJob
    {
        $definition = $version->snapshot['atlas_definition'] ?? [];
        if (($definition['kind'] ?? null) !== 'multi-realm') {
            return null;
        }
        // A worker can fail after drawing just the first layer. Retry the missing projections.
        $expected = array_column($definition['realms'] ?? [], 'id');
        if ($expected && ! array_diff($expected, $version->previews()->pluck('realm')->all())) {
            return null;
        }
        $pending = AtlasJob::where('world_map_id', $version->world_map_id)->where('kind', AtlasJobKind::Preview)
            ->whereIn('status', [AtlasJobStatus::Queued, AtlasJobStatus::Running])->where('input->version_id', $version->id)->exists();
        if ($pending) {
            return null;
        }
        $job = AtlasJob::create([
            'world_id' => $version->map->world_id, 'world_map_id' => $version->world_map_id, 'kind' => AtlasJobKind::Preview,
            'status' => AtlasJobStatus::Queued, 'input' => ['version_id' => $version->id], 'created_by' => $authorId,
        ]);
        $this->launchUnlessWorking($job->id);

        return $job;
    }

    private function launchUnlessWorking(int $jobId): void
    {
        if (! AtlasJob::where('status', AtlasJobStatus::Running)->where('lease_until', '>', now())->exists()) {
            $this->launch($jobId);
        }
    }

    private function openStatuses(): array
    {
        return array_filter(AtlasProposalStatus::cases(), fn (AtlasProposalStatus $status) => $status->isOpen());
    }

    /** Runs the given job if it is still waiting, then every other waiting job, one at a time. */
    public function run(int $id): void
    {
        $next = $id;
        while ($next !== null) {
            $lock = Cache::lock('atlas-jobs-worker', self::LEASE_SECONDS);
            if (! $lock->get()) {
                // Another worker is running; it takes this job when it reaches it.
                return;
            }
            try {
                $this->runOne($next);
            } finally {
                $lock->release();
            }
            $next = $this->waiting()->value('id');
        }
    }

    private function waiting()
    {
        return AtlasJob::where('attempts', '<', self::MAX_ATTEMPTS)->where(fn ($query) => $query
            ->where('status', AtlasJobStatus::Queued)
            ->orWhere(fn ($running) => $running->where('status', AtlasJobStatus::Running)->where('lease_until', '<=', now())))
            ->orderBy('id');
    }

    private function runOne(int $id): void
    {
        $token = (string) Str::uuid();
        $claimed = AtlasJob::whereKey($id)->where(fn ($query) => $query
            ->where('status', AtlasJobStatus::Queued)
            ->orWhere(fn ($running) => $running->where('status', AtlasJobStatus::Running)->where('lease_until', '<=', now())))
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->update([
                'status' => AtlasJobStatus::Running, 'worker_token' => $token, 'lease_until' => now()->addSeconds(self::LEASE_SECONDS),
                'started_at' => now(), 'attempts' => DB::raw('attempts + 1'),
            ]);
        if (! $claimed) {
            return;
        }
        $job = AtlasJob::findOrFail($id);
        try {
            $result = match ($job->kind) {
                AtlasJobKind::Preview => $this->preview($job, $token),
                AtlasJobKind::Propose => $this->propose($job, $token),
                AtlasJobKind::Establish => $this->establishVersion($job, $token),
                AtlasJobKind::Layout => $this->layout($job, $token),
            };
            $this->finish($job, $token, AtlasJobStatus::Succeeded, result: $result);
        } catch (AtlasFoundationFailed $failure) {
            // The engine declined this map (an unsupported format, for instance): an outcome, not an outage.
            $this->finish($job, $token, AtlasJobStatus::Failed, error: "{$failure->reason}: {$failure->getMessage()}");
            $this->failProposal($job, 'The map engine could not open this map to place new geography.');
            $this->failLayout($job, 'The map engine could not draw this layout.');
        } catch (Throwable $error) {
            $this->finish($job, $token, AtlasJobStatus::Failed, error: 'The atlas engine stopped unexpectedly.');
            $this->failProposal($job, 'Placing new geography stopped unexpectedly. Try again.');
            $this->failLayout($job, 'Drawing this layout stopped unexpectedly. Try again.');
            Log::error('Atlas job failed.', ['job_id' => $id, 'kind' => $job->kind->value, 'map_id' => $job->world_map_id, 'exception' => $error]);
        }
    }

    /**
     * Places new geography around the parent revision's foundation, reviews and checks it, and
     * draws the before and after pictures. What cannot be placed is an outcome for the author.
     */
    private function propose(AtlasJob $job, string $token): array
    {
        $proposal = AtlasProposal::with('map', 'readingSet')->findOrFail($job->proposal_id);
        if ($proposal->status !== AtlasProposalStatus::Preparing) {
            return ['skipped' => $proposal->status->value];
        }
        $map = $proposal->map;
        if ($map === null || $map->revision !== $proposal->parent_revision) {
            $proposal->update(['status' => AtlasProposalStatus::Superseded]);

            return ['skipped' => 'superseded'];
        }
        $parent = $map->versions()->where('revision', $proposal->parent_revision)->firstOrFail();
        $this->progress($job, $token, 'base', 10);
        $base = $parent->manifest ?? $this->geometry->build($parent->snapshot['atlas_definition'], $parent->snapshot['atlas_state'] ?? null);
        $proposal->forceFill(['base_manifest' => $base])->save();

        $this->progress($job, $token, 'read', 25);
        try {
            $draft = $this->compiler->proposeAdditions($map->world, $proposal->readingSet->records(), $parent->snapshot['atlas_definition']);
        } catch (ValidationException $conflict) {
            return $this->unresolved($proposal, collect($conflict->errors())->flatten()->first() ?? $conflict->getMessage());
        }
        $additions = $proposal->selected === null ? $draft['additions'] : array_values(array_intersect($draft['additions'], $proposal->selected));
        if ($additions === []) {
            $proposal->forceFill(['status' => AtlasProposalStatus::Empty, 'source' => $draft['source']])->save();

            return ['additions' => []];
        }

        $this->progress($job, $token, 'place', 45);
        try {
            $candidate = $this->geometry->propose($base, $draft['definition'], $additions);
        } catch (AtlasFoundationFailed $failure) {
            if ($failure->reason !== 'unresolved_constraint') {
                throw $failure;
            }

            return $this->unresolved($proposal, $failure->getMessage(), $failure->features, $additions);
        }

        $this->progress($job, $token, 'draw', 75);
        foreach ($this->reviewRealms($candidate['review']) as $realm) {
            $this->geometry->preview($base, $realm, ...self::REVIEW);
            $this->geometry->preview($candidate['manifest'], $realm, ...self::REVIEW);
        }
        $proposal->forceFill([
            'status' => AtlasProposalStatus::Ready, 'source' => $draft['source'], 'additions' => $additions,
            'candidate_manifest' => $candidate['manifest'], 'review' => $this->readable($candidate['manifest'], $candidate['review']),
            'checks' => $candidate['checks'],
        ])->save();

        return ['manifest' => $candidate['manifest'], 'additions' => $additions];
    }

    /** Adds what review needs to show a change without opening the foundation: host names and chart frames. */
    private function readable(string $manifest, array $review): array
    {
        $candidate = $this->manifest($manifest);
        $entities = $candidate['definition']['rules']['entities'];
        $review['changes'] = array_map(fn (array $change): array => [
            ...$change, 'host_name' => $entities[$change['after']['host'] ?? '']['name'] ?? null,
        ], $review['changes']);
        $review['frames'] = array_map(fn (array $realm): array => [$realm['grid']['w'] * $realm['grid']['px'], $realm['grid']['h'] * $realm['grid']['px']], $candidate['realms']);

        return $review;
    }

    /** The surface, then every other realm the change touches. */
    public function reviewRealms(array $review): array
    {
        return collect(['surface'])->merge(collect($review['changes'])->pluck('realm'))->unique()->values()->all();
    }

    private function unresolved(AtlasProposal $proposal, string $problem, array $features = [], ?array $additions = null): array
    {
        $proposal->forceFill(['status' => AtlasProposalStatus::Unresolved, 'problem' => $problem, 'problem_features' => $features, 'additions' => $additions])->save();

        return ['unresolved' => $problem];
    }

    private function failProposal(AtlasJob $job, string $problem): void
    {
        if ($job->proposal_id !== null) {
            AtlasProposal::whereKey($job->proposal_id)->where('status', AtlasProposalStatus::Preparing)
                ->update(['status' => AtlasProposalStatus::Failed, 'problem' => $problem]);
        }
    }

    /**
     * Freezes the requested revision as today's engine draws it. If the author changed the map
     * while this waited, their later change wins and nothing is established.
     */
    private function establishVersion(AtlasJob $job, string $token): array
    {
        $version = MapVersion::with('map')->findOrFail($job->input['version_id']);
        $map = $version->map;
        if ($map === null || $map->revision !== $job->input['expected_revision']) {
            return ['skipped' => 'superseded'];
        }
        $this->progress($job, $token, 'build', 20);
        $manifest = $this->geometry->build($version->snapshot['atlas_definition'], $version->snapshot['atlas_state'] ?? null);
        $this->progress($job, $token, 'draw', 60);
        $image = $this->geometry->preview($manifest, array_key_first($this->manifest($manifest)['realms']), ...self::REVIEW);
        try {
            $map->establishVersion($version, $manifest, $this->manifest($manifest), $image, $job->input['expected_revision'], $job->created_by);
        } catch (ValidationException) {
            // The map changed while the foundation was built: the author's later change wins.
            return ['skipped' => 'superseded'];
        }
        $this->previewVersion($map->refresh()->currentVersion(), $job->created_by);

        return ['manifest' => $manifest, 'revision' => $map->revision];
    }

    /** Compiles the records with the layout's own seed, freezes the result and draws every realm. */
    private function layout(AtlasJob $job, string $token): array
    {
        $layout = AtlasLayout::with('map.world', 'readingSet')->findOrFail($job->input['layout_id']);
        if ($layout->status !== AtlasLayoutStatus::Preparing) {
            return ['skipped' => $layout->status->value];
        }
        $this->progress($job, $token, 'read', 10);
        $compiled = $this->compiler->compile($layout->map->world, $layout->seed, $layout->readingSet->records());
        if ($compiled['definition'] === null) {
            $layout->forceFill(['status' => AtlasLayoutStatus::Failed, 'problem' => 'No spatial memberships could be resolved from these records.'])->save();

            return ['definition' => null];
        }
        $this->progress($job, $token, 'build', 30);
        $manifest = $this->geometry->build($compiled['definition'], null);
        $realms = array_keys($this->manifest($manifest)['realms']);
        foreach ($realms as $index => $realm) {
            $this->progress($job, $token, "render:{$realm}", 50 + intdiv(50 * $index, count($realms)));
            $this->geometry->preview($manifest, $realm, ...self::REVIEW);
        }
        $layout->forceFill(['status' => AtlasLayoutStatus::Ready, 'source' => $compiled['source'], 'manifest' => $manifest, 'realms' => $realms])->save();

        return ['manifest' => $manifest];
    }

    private function manifest(string $hash): array
    {
        return json_decode($this->geometry->manifestText($hash), true, flags: JSON_THROW_ON_ERROR);
    }

    private function failLayout(AtlasJob $job, string $problem): void
    {
        if ($job->kind === AtlasJobKind::Layout) {
            AtlasLayout::whereKey($job->input['layout_id'])->where('status', AtlasLayoutStatus::Preparing)
                ->update(['status' => AtlasLayoutStatus::Failed, 'problem' => $problem]);
        }
    }

    /** Starts a worker when work is waiting and no worker holds a lease; the worker drains the queue. */
    public function recover(): void
    {
        AtlasJob::where('status', AtlasJobStatus::Running)->where('lease_until', '<=', now())->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->eachById(function (AtlasJob $job): void {
                $job->forceFill(['status' => AtlasJobStatus::Failed, 'worker_token' => null, 'error' => 'The atlas engine stopped before finishing, three times.', 'finished_at' => now()])->save();
                $this->failProposal($job, 'Placing new geography stopped before it finished. Try again.');
                $this->failLayout($job, 'Drawing this layout stopped before it finished. Try again.');
            });
        $working = AtlasJob::where('status', AtlasJobStatus::Running)->where('lease_until', '>', now())->exists();
        $next = $this->waiting()->value('id');
        if (! $working && $next !== null) {
            $this->launch($next);
        }
    }

    private function preview(AtlasJob $job, string $token): array
    {
        $version = MapVersion::findOrFail($job->input['version_id']);
        $this->progress($job, $token, 'build', 10);
        // A frozen revision is drawn from its own foundation; a legacy one is rebuilt by today's engine.
        $manifest = $version->manifest ?? $this->geometry->build($version->snapshot['atlas_definition'], $version->snapshot['atlas_state'] ?? null);
        $realms = array_keys($this->manifest($manifest)['realms']);
        [$width, $height] = self::PREVIEW;
        foreach ($realms as $index => $realm) {
            $this->progress($job, $token, "render:{$realm}", 40 + intdiv(60 * $index, count($realms)));
            $path = $this->geometry->preview($manifest, $realm, $width, $height);
            MapVersionPreview::firstOrCreate(
                ['map_version_id' => $version->id, 'realm' => $realm, 'width' => $width],
                // A revision without its own frozen foundation is redrawn by today's engine.
                ['height' => $height, 'path' => $path, 'manifest' => $manifest, 'approximate' => $version->manifest !== $manifest, 'created_at' => now()],
            );
        }

        return ['manifest' => $manifest, 'realms' => $realms];
    }

    private function progress(AtlasJob $job, string $token, string $stage, int $progress): void
    {
        AtlasJob::whereKey($job->id)->where('worker_token', $token)
            ->update(['stage' => $stage, 'progress' => $progress, 'lease_until' => now()->addSeconds(self::LEASE_SECONDS)]);
    }

    private function finish(AtlasJob $job, string $token, AtlasJobStatus $status, ?array $result = null, ?string $error = null): void
    {
        AtlasJob::whereKey($job->id)->where('worker_token', $token)->update([
            'status' => $status, 'result' => $result === null ? null : json_encode($result), 'error' => $error,
            'progress' => $status === AtlasJobStatus::Succeeded ? 100 : $job->progress, 'worker_token' => null,
            'lease_until' => null, 'finished_at' => now(),
        ]);
    }

    private function launch(int $id): void
    {
        try {
            $php = (new PhpExecutableFinder)->find(false);
            if (! $php) {
                throw new \RuntimeException('PHP CLI executable is unavailable for atlas jobs.');
            }
            exec('setsid nohup '.escapeshellarg($php).' '.escapeshellarg(base_path('artisan')).' studio:atlas-job '.$id
                .' >> '.escapeshellarg(storage_path('logs/atlas-jobs.log')).' 2>&1 < /dev/null &');
        } catch (Throwable $error) {
            // The queued row is still picked up by the scheduler.
            report($error);
        }
    }
}
