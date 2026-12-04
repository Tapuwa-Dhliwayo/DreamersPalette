<?php

namespace App\Livewire\Studio\Worlds;

use App\Models\World;
use App\Services\Worldbuilding\DirectWorldWrites;
use App\Services\Worldbuilding\WorldContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.studio')]
#[Title('World activity')]
class Activity extends Component
{
    use WithPagination;

    public World $world;

    public string $notice = '';

    public function mount(World $world): void
    {
        $this->authorize($world->trashed() ? 'restore' : 'view', $world);
        $this->world = $world;
    }

    public function undo(int $batchId, DirectWorldWrites $writes): void
    {
        $this->authorize($this->world->trashed() ? 'restore' : 'update', $this->world);
        $this->notice = '';
        $writes->undo($this->world, auth()->user(), $batchId);
        $this->world->refresh();
        $this->notice = 'Batch undone.';
    }

    public function render(WorldContext $context)
    {
        $this->authorize($this->world->trashed() ? 'restore' : 'view', $this->world);

        return view('livewire.studio.worlds.activity', [
            'batches' => $this->world->writeBatches()->latest('id')->paginate(15, ['id', 'title', 'client_name', 'summary', 'created_at', 'reversed_at']),
            'context' => $context,
        ]);
    }
}
