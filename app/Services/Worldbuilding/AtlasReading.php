<?php

namespace App\Services\Worldbuilding;

use App\Models\World;
use App\Models\WorldAtlasReading;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

class AtlasReading
{
    public function __construct(private GeographyExtraction $extraction) {}

    public function current(World $world): ?WorldAtlasReading
    {
        return WorldAtlasReading::where('world_id', $world->id)->first();
    }

    public function start(World $world): void
    {
        $id = DB::transaction(function () use ($world): ?int {
            World::whereKey($world->id)->lockForUpdate()->firstOrFail();
            $reading = $this->current($world);
            if ($reading?->isActive() || ! $this->extraction->isConfigured()) {
                return null;
            }
            $progress = $this->extraction->progress($world);
            if ($progress['pending'] === 0) {
                return null;
            }
            $reading ??= new WorldAtlasReading(['world_id' => $world->id]);
            $waiting = $reading->retry_at?->isFuture() ?? false;
            $reading->fill([
                'status' => $waiting ? 'waiting' : 'queued', 'worker_token' => null,
                'retry_at' => $waiting ? $reading->retry_at : null, 'attempted_keys' => [], 'failed_keys' => [],
                'total' => $progress['total'], 'read' => $progress['read'],
            ])->save();

            return $waiting ? null : $reading->id;
        });
        if ($id !== null) {
            $this->launch($id);
        }
    }

    public function pause(World $world): void
    {
        DB::transaction(function () use ($world): void {
            $reading = WorldAtlasReading::where('world_id', $world->id)->lockForUpdate()->first();
            match ($reading?->status) {
                'queued', 'waiting' => $reading->update(['status' => 'paused']),
                'reading' => $reading->update(['status' => 'pausing']),
                default => null,
            };
        });
    }

    private function launch(int $id): void
    {
        try {
            $php = (new PhpExecutableFinder)->find(false);
            if (! $php) {
                throw new \RuntimeException('PHP CLI executable is unavailable for Atlas reading.');
            }
            $command = 'setsid nohup '.escapeshellarg($php).' '.escapeshellarg(base_path('artisan')).' studio:atlas-read '.$id
                .' >> '.escapeshellarg(storage_path('logs/atlas-worker.log')).' 2>&1 < /dev/null &';
            exec($command);
        } catch (Throwable $error) {
            // The persisted request can still be picked up by the scheduler.
            report($error);
        }
    }

    public function recover(): void
    {
        $now = now();
        $expired = $now->copy()->subSeconds($this->extraction->batchLeaseSeconds());
        WorldAtlasReading::where('status', 'pausing')->where('updated_at', '<=', $expired)
            ->update(['status' => 'paused', 'worker_token' => null]);
        WorldAtlasReading::where(fn ($query) => $query
            ->where(fn ($queued) => $queued->where('status', 'queued')->where('updated_at', '<=', $now->copy()->subMinute()))
            ->orWhere(fn ($waiting) => $waiting->where('status', 'waiting')->where('retry_at', '<=', $now))
            ->orWhere(fn ($running) => $running->where('status', 'reading')->where('updated_at', '<=', $expired)))
            ->eachById(fn (WorldAtlasReading $reading) => $this->launch($reading->id));
    }

    public function run(int $id): void
    {
        $token = (string) Str::uuid();
        $claimed = WorldAtlasReading::whereKey($id)->where(function ($query): void {
            $query->where('status', 'queued')
                ->orWhere(fn ($waiting) => $waiting->where('status', 'waiting')->where('retry_at', '<=', now()))
                ->orWhere(fn ($running) => $running->where('status', 'reading')
                    ->where('updated_at', '<=', now()->subSeconds($this->extraction->batchLeaseSeconds())));
        })->update(['status' => 'reading', 'worker_token' => $token, 'retry_at' => null]);
        if (! $claimed) {
            return;
        }

        $owned = WorldAtlasReading::whereKey($id)->where('worker_token', $token);
        try {
            while ($reading = (clone $owned)->first()) {
                if ($reading->status === 'pausing') {
                    $owned->update(['status' => 'paused', 'worker_token' => null]);

                    return;
                }
                $world = World::find($reading->world_id);
                if ($world === null || ! $this->extraction->isConfigured()) {
                    $owned->update(['status' => 'failed', 'worker_token' => null]);

                    return;
                }
                $attempted = $reading->attempted_keys ?? [];
                $failed = $reading->failed_keys ?? [];
                $result = $this->extraction->readNext($world, (int) config('atlas.batch'), $attempted);
                if ($result['busy']) {
                    // A previous worker is finishing its batch. The scheduler will try again.
                    (clone $owned)->where('status', 'reading')->update(['status' => 'queued', 'worker_token' => null]);
                    (clone $owned)->where('status', 'pausing')->update(['status' => 'paused', 'worker_token' => null]);

                    return;
                }
                $attempted = array_values(array_unique([...$attempted, ...$result['attempted']]));
                $failed = array_values(array_unique([...$failed, ...$result['failed']]));
                $retryAt = $result['retry_at'];
                $progress = $this->extraction->progress($world);
                $finished = array_diff($progress['pending_keys'], $attempted) === [];
                DB::transaction(function () use ($owned, $attempted, $failed, $progress, $finished, $retryAt): void {
                    $reading = (clone $owned)->lockForUpdate()->first();
                    if (! $reading) {
                        return;
                    }
                    $status = match (true) {
                        $finished => 'complete',
                        $reading->status === 'pausing' => 'paused',
                        $retryAt !== null => 'waiting',
                        default => 'reading',
                    };
                    $reading->fill([
                        'status' => $status, 'worker_token' => $status === 'reading' ? $reading->worker_token : null,
                        'attempted_keys' => $attempted, 'failed_keys' => $failed,
                        'read' => $progress['read'], 'total' => $progress['total'], 'retry_at' => $retryAt,
                    ]);
                    $reading->updated_at = now();
                    $reading->save();
                });
            }
        } catch (Throwable $error) {
            $owned->update(['status' => 'failed', 'worker_token' => null]);
            Log::error('Atlas background reading stopped.', ['reading_id' => $id, 'exception' => $error::class]);
        }
    }
}
