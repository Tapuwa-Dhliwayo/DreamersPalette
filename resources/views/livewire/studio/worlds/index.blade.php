<div>
    <x-studio.header active="worlds" />
    <main id="studio-main" class="manuscript-library">
        <div class="library-heading"><h1>Worlds</h1>@can('create', \App\Models\World::class)<div class="studio-heading-actions"><flux:button variant="primary" icon="plus" wire:click="$set('creating', true)">New world</flux:button></div>@endcan</div>
        <div class="manuscript-shelf">
            @forelse($worlds as $world)
                <div class="studio-library-record"><a class="manuscript-book" @if(!$archived) wire:navigate href="{{ route('studio.world', $world) }}" @endif><div class="book-spine"><flux:icon.globe-alt /></div><div><h2>{{ $world->name }}</h2>@if($world->description)<p>{{ $world->description }}</p>@endif<div class="manuscript-meta">{{ $world->systems_count }} {{ Str::plural('system', $world->systems_count) }} · {{ $world->manuscripts_count }} {{ Str::plural('book', $world->manuscripts_count) }}</div></div>@unless($archived)<span class="record-open">Open</span>@endunless</a>@can($archived ? 'restore' : 'update', $world)<flux:dropdown align="end" class="record-menu"><flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="Actions for {{ $world->name }}" /><flux:menu><flux:menu.item :icon="$archived ? 'arrow-uturn-left' : 'archive-box'" wire:click="archiveRecord({{ $world->id }}, {{ $archived ? 'false' : 'true' }})">{{ $archived ? 'Restore' : 'Archive' }}</flux:menu.item></flux:menu></flux:dropdown>@endcan</div>
            @empty
                <x-studio.empty-state icon="globe-alt" title="No worlds">A world holds the encyclopedia, characters, timeline, maps and magic systems that your books draw on.<x-slot:action>@can('create', \App\Models\World::class)<flux:button variant="primary" icon="plus" wire:click="$set('creating', true)">New world</flux:button>@endcan</x-slot:action></x-studio.empty-state>
            @endforelse
        </div>
        <x-studio.archived-link :count="$archivedCount" :archived="$archived" />
    </main>
    <flux:modal wire:model="creating" class="md:w-[32rem]" :dismissible="false" :closable="false"><form wire:submit="createWorld" class="studio-form"><flux:heading size="lg">New world</flux:heading><flux:input label="Name" wire:model="form.name" maxlength="255" /><flux:textarea label="Description" badge="Optional" wire:model="form.description" rows="3" /><div class="studio-form-actions"><flux:button wire:click="$set('creating', false)">Cancel</flux:button><flux:button type="submit" variant="primary">Create world</flux:button></div></form></flux:modal>
</div>
