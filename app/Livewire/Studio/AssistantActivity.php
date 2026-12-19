<?php

namespace App\Livewire\Studio;

use App\Models\AssistantTurn;
use App\Models\EditorialPass;
use App\Models\Manuscript;
use Livewire\Component;

class AssistantActivity extends Component
{
    private function turns()
    {
        abort_unless(auth()->user()?->canAny(['worlds.update', 'poems.update', 'manuscripts.update']), 403);

        return AssistantTurn::forAuthor(auth()->id());
    }

    public function refreshActivity(): void
    {
        AssistantTurn::expireStalled($this->turns());
    }

    public function acknowledge(int $id): void
    {
        $turn = $this->turns()->findOrFail($id);
        $this->authorize('update', $turn->subject());
        if (! $turn->isActive()) {
            $turn->update(['acknowledged_at' => now()]);
        }
    }

    private function passes()
    {
        return EditorialPass::where('author_id', auth()->id())->whereNull('acknowledged_at')
            ->whereIn('status', ['running', 'queued', 'ready', 'failed', 'paused']);
    }

    public function acknowledgeBatch(int $id): void
    {
        $pass = $this->passes()->findOrFail($id);
        $this->authorize('update', Manuscript::findOrFail($pass->manuscript_id));
        $this->passes()->where('batch', $pass->batch)->whereNotIn('status', ['queued', 'running'])->update(['acknowledged_at' => now()]);
    }

    public function render()
    {
        $this->turns();
        $turns = AssistantTurn::outstandingFor(auth()->user());

        $batches = collect();
        if (auth()->user()->can('manuscripts.update')) {
            $batches = $this->passes()->selectRaw("batch, manuscript_id, max(id) as id, count(*) as chapters,
                sum(case when status in ('queued','running') then 1 else 0 end) as working,
                sum(case when status = 'ready' then 1 else 0 end) as ready")
                ->groupBy('batch', 'manuscript_id')->orderByDesc('id')->get();
            $books = Manuscript::whereKey($batches->pluck('manuscript_id'))->get()->keyBy('id');
            $batches = $batches->filter(function ($batch) use ($books) {
                $book = $books->get($batch->manuscript_id);
                if (! $book || ! auth()->user()->can('update', $book)) {
                    return false;
                }
                $batch->title = $book->title;

                return true;
            });
        }
        $working = $batches->where('working', '>', 0)->count();

        return view('livewire.studio.assistant-activity', [
            'batches' => $batches->take(20),
            'activeCount' => $working + $turns->filter(fn ($turn) => $turn->isActive())->count(),
            'unreadCount' => $batches->count() - $working + $turns->reject(fn ($turn) => $turn->isActive())->count(),
            'activity' => $turns->take(20),
        ]);
    }
}
