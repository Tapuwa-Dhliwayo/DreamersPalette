<?php

namespace App\Livewire\Studio\Worlds;

use App\Models\World;
use App\Services\Worldbuilding\ProposalTypes;
use App\Services\Worldbuilding\WorldContext;
use App\Support\WorldTools;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.studio')]
class Home extends Component
{
    private const KIND_LABELS = [
        'entry' => 'Encyclopedia entry', 'person' => 'Character', 'relationship' => 'Relationship', 'event' => 'Event', 'arc' => 'Arc',
        'knowledge' => 'Who knows what', 'system' => 'Magic system', 'map' => 'Map', 'calendar' => 'Calendar',
        'investigation' => 'Open question', 'comparison' => 'Comparison', 'alignment' => 'Alignment chart',
    ];

    public World $world;

    public function mount(World $world): void
    {
        $this->authorize('view', $world);
        $this->world = $world;
        auth()->user()->profile?->rememberOpened(['world_id' => $world->id, 'world_section' => 'home']);
    }

    // The six most recently edited records across every tool, each linking to its own page.
    private function recentlyChanged(): Collection
    {
        $context = app(WorldContext::class);

        return collect(ProposalTypes::definitions())
            ->filter(fn (array $definition) => isset($definition['relation']))
            ->flatMap(fn (array $definition, string $kind) => $this->world->{$definition['relation']}()->reorder()->latest('updated_at')->limit(6)->get()
                ->map(fn ($record) => [
                    'name' => $this->displayLabel($record->{$definition['title']}), 'type' => self::KIND_LABELS[$kind], 'changed_at' => $record->updated_at,
                    'url' => $context->url($this->world, $kind.':'.$record->id),
                ]))
            ->sortByDesc('changed_at')->take(6)->values();
    }

    // Relationship labels can carry "[source:122:26-45]" markers meant for the model, not the reader.
    private function displayLabel(?string $label): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/\[source:[^\]]*\]/', '', (string) $label)));
    }

    public function render()
    {
        $this->authorize('view', $this->world);
        $counts = World::whereKey($this->world->id)->withCount(WorldTools::relations())->firstOrFail();

        return view('livewire.studio.worlds.home', [
            'groups' => WorldTools::groups(),
            'counts' => $counts,
            'books' => $this->world->manuscripts()->get()->filter(fn ($book) => auth()->user()->can('view', $book)),
            'recent' => $this->recentlyChanged(),
        ]);
    }
}
