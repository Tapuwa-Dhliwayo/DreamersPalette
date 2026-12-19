<?php

namespace App\Services\Worldbuilding;

use App\Enums\AtlasJobKind;
use App\Enums\AtlasJobStatus;
use App\Models\AtlasJob;
use App\Models\MapVersion;
use App\Models\MapVersionPreview;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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

    public function __construct(private AtlasGeometry $geometry) {}

    /** Queues previews for a revision of a generated world map, unless it has them or is already queued. */
    public function previewVersion(MapVersion $version, int $authorId): ?AtlasJob
    {
        if (($version->snapshot['atlas_definition']['kind'] ?? null) !== 'multi-realm' || $version->previews()->exists()) {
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
        if (! AtlasJob::where('status', AtlasJobStatus::Running)->where('lease_until', '>', now())->exists()) {
            $this->launch($job->id);
        }

        return $job;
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
            };
            $this->finish($job, $token, AtlasJobStatus::Succeeded, result: $result);
        } catch (AtlasFoundationFailed $failure) {
            // The engine declined this map (an unsupported format, for instance): an outcome, not an outage.
            $this->finish($job, $token, AtlasJobStatus::Failed, error: "{$failure->reason}: {$failure->getMessage()}");
        } catch (Throwable $error) {
            $this->finish($job, $token, AtlasJobStatus::Failed, error: 'The atlas engine stopped unexpectedly.');
            Log::error('Atlas job failed.', ['job_id' => $id, 'kind' => $job->kind->value, 'map_id' => $job->world_map_id, 'exception' => $error]);
        }
    }

    /** Starts a worker when work is waiting and no worker holds a lease; the worker drains the queue. */
    public function recover(): void
    {
        AtlasJob::where('status', AtlasJobStatus::Running)->where('lease_until', '<=', now())->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->update(['status' => AtlasJobStatus::Failed, 'worker_token' => null, 'error' => 'The atlas engine stopped before finishing, three times.', 'finished_at' => now()]);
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
        $manifest = $this->geometry->build($version->snapshot['atlas_definition'], $version->snapshot['atlas_state'] ?? null);
        $realms = array_keys(json_decode($this->geometry->manifestText($manifest), true, flags: JSON_THROW_ON_ERROR)['realms']);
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
