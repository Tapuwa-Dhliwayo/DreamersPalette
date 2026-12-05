<?php

namespace App\Livewire\Studio\Worlds;

use App\Livewire\Concerns\OffersUndoArchive;
use App\Livewire\Forms\Worlds\WorldForm;
use App\Models\World;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.studio')]
class Index extends Component
{
    use OffersUndoArchive;

    public WorldForm $form;

    public bool $creating = false;

    public bool $archived = false;

    public function mount(): void
    {
        $this->authorize('viewAny', World::class);
        $this->archived = request()->query('show') === 'archived';
        $this->creating = request()->boolean('create');
        if ($this->archived || $this->creating || request()->boolean('all')) {
            return;
        }
        // One world needs no shelf; "All worlds" (?all=1) brings the list back.
        $worlds = World::where('author_id', Auth::id())->limit(2)->get();
        if ($worlds->count() === 1) {
            $this->redirectRoute('studio.world', $worlds->first());
        }
    }

    public function beginCreate(): void
    {
        $this->authorize('create', World::class);
        $this->form->reset();
        $this->resetValidation();
        $this->creating = true;
    }

    public function createWorld(): void
    {
        $this->authorize('create', World::class);
        $this->form->name = trim($this->form->name);
        $world = World::createFor(Auth::user(), $this->form->validate());
        $this->redirectRoute('studio.world', $world);
    }

    public function archiveRecord(int $id, bool $archive): void
    {
        $record = World::withTrashed()->where('author_id', Auth::id())->findOrFail($id);
        $this->authorize($archive ? 'archive' : 'restore', $record);
        $record->setArchived($archive, Auth::id());
        if ($archive) {
            $this->offerUndo($record->refresh(), 'archiveRecord', [$id, false]);
        }
    }

    public function render()
    {
        $this->authorize('viewAny', World::class);

        return view('livewire.studio.worlds.index', [
            'archivedCount' => World::where('author_id', Auth::id())->onlyTrashed()->count(),
            'worlds' => World::where('author_id', Auth::id())->when($this->archived, fn ($query) => $query->onlyTrashed())->withCount(['systems', 'manuscripts'])->latest('updated_at')->get(),
        ]);
    }
}
