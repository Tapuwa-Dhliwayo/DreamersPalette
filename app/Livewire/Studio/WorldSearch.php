<?php

namespace App\Livewire\Studio;

use App\Models\Manuscript;
use App\Models\World;
use App\Services\Worldbuilding\WorldContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Finds world records by name or alias. Searches the given world, else the world linked to the
 * given book, else every world the author can view.
 */
class WorldSearch extends Component
{
    #[Locked]
    public ?World $world = null;

    #[Locked]
    public ?Manuscript $manuscript = null;

    // Only one search on a page should claim the "/" shortcut.
    #[Locked]
    public bool $shortcut = true;

    public string $query = '';

    public function openFirst(): void
    {
        $first = $this->results()->first();
        if ($first) {
            // The writing page keeps full loads so its unsaved-writing guard stays in charge.
            $this->redirect($first['url'], navigate: ! $this->manuscript);
        }
    }

    private function searchableWorlds(): Collection
    {
        $user = Auth::user();
        if (! $user?->can('worlds.view')) {
            return collect();
        }
        if ($this->manuscript) {
            $this->authorize('view', $this->manuscript);
        }
        $scoped = $this->world ?? $this->manuscript?->world;
        $worlds = $scoped
            ? collect([$scoped])
            : World::where('author_id', $user->id)->orderBy('name')->get();

        return $worlds->filter(fn (World $world) => $user->can('view', $world))->values();
    }

    private function results(): Collection
    {
        $needle = mb_strtolower(trim($this->query));
        if ($needle === '') {
            return collect();
        }
        $worlds = $this->searchableWorlds();
        $context = app(WorldContext::class);

        return $worlds->flatMap(fn (World $world) => $world->referenceCatalogue()
            ->map(fn (array $record) => [...$record, 'rank' => $this->rank($record, $needle)])
            ->filter(fn (array $record) => $record['rank'] !== null)
            ->map(fn (array $record) => [
                'name' => $record['name'], 'type' => $record['type'], 'rank' => $record['rank'],
                'world' => $worlds->count() > 1 ? $world->name : null,
                'url' => $context->url($world, $record['key']),
            ]))
            ->sortBy([['rank', 'asc'], ['name', 'asc']])->take(8)->values();
    }

    // 0 for a name that starts with the text, 1 for any other name or alias match, null for no match.
    private function rank(array $record, string $needle): ?int
    {
        $name = mb_strtolower($record['name']);
        $labels = collect($record['aliases'] ?? [])->map(fn ($alias) => mb_strtolower($alias));

        return match (true) {
            str_starts_with($name, $needle) => 0,
            str_contains($name, $needle), $labels->contains(fn ($alias) => str_contains($alias, $needle)) => 1,
            default => null,
        };
    }

    public function render()
    {
        return view('livewire.studio.world-search', ['results' => $this->results()]);
    }
}
