<?php

namespace App\Livewire\Studio\Worlds;

use App\Models\World;
use App\Services\Worldbuilding\AtlasReading;
use App\Services\Worldbuilding\GeographyExtraction;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

class AtlasReadingProgress extends Component
{
    #[Locked]
    public World $world;

    public function mount(World $world): void
    {
        $this->world = $world;
    }

    public function startReading(AtlasReading $readings): void
    {
        Gate::authorize('update', $this->world);
        $readings->start($this->world);
        $this->dispatch('atlas-reading-updated')->to(AtlasGeography::class);
    }

    public function pauseReading(AtlasReading $readings): void
    {
        Gate::authorize('update', $this->world);
        $readings->pause($this->world);
        $this->dispatch('atlas-reading-updated')->to(AtlasGeography::class);
    }

    public function refreshReading(AtlasReading $readings): void
    {
        Gate::authorize('view', $this->world);
        if (! $readings->current($this->world)?->isActive()) {
            $this->dispatch('atlas-reading-updated')->to(AtlasGeography::class);
        }
    }

    public function render(AtlasReading $readings, GeographyExtraction $extraction)
    {
        Gate::authorize('view', $this->world);
        $reading = $readings->current($this->world);
        $active = $reading?->isActive() ?? false;
        $progress = $active
            ? ['read' => $reading->read, 'total' => $reading->total, 'pending' => $reading->total - $reading->read]
            : $extraction->progress($this->world);

        return view('livewire.studio.worlds.atlas-reading-progress', [
            'reading' => $reading, 'active' => $active, 'progress' => $progress,
            'configured' => $extraction->isConfigured(),
        ]);
    }
}
