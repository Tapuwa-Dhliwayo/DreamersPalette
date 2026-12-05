<?php

namespace App\Console\Commands;

use App\Services\Worldbuilding\AtlasReading;
use Illuminate\Console\Command;

class ReadAtlasGeography extends Command
{
    protected $signature = 'studio:atlas-read {reading?} {--recover}';

    protected $description = 'Read world geography in the background or recover interrupted Atlas readings';

    public function handle(AtlasReading $readings): int
    {
        if ($this->option('recover')) {
            $readings->recover();
        } else {
            $readings->run((int) $this->argument('reading'));
        }

        return self::SUCCESS;
    }
}
