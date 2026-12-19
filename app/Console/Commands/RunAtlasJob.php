<?php

namespace App\Console\Commands;

use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasJobs;
use Illuminate\Console\Command;

class RunAtlasJob extends Command
{
    protected $signature = 'studio:atlas-job {job?} {--recover} {--previews= : Queue previews for every revision of this map that has none}';

    protected $description = 'Run atlas engine work in the background, recover interrupted work, or queue missing revision previews';

    public function handle(AtlasJobs $jobs): int
    {
        if ($this->option('recover')) {
            $jobs->recover();

            return self::SUCCESS;
        }
        if ($this->option('previews') !== null) {
            $map = WorldMap::withTrashed()->findOrFail((int) $this->option('previews'));
            $queued = $map->versions()->orderBy('revision')->get()->map(fn ($version) => $jobs->previewVersion($version, $version->created_by))->filter();
            $this->info("Queued previews for {$queued->count()} revisions of map {$map->id}.");

            return self::SUCCESS;
        }
        $jobs->run((int) $this->argument('job'));

        return self::SUCCESS;
    }
}
