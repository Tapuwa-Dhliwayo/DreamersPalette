<div>
    <x-studio.header active="worlds" :world="$world" />
    <x-studio.world-tools :world="$world" active="home" />
    <main id="studio-main" class="world-home">
        <div class="world-home-heading @if($atlas) world-home-hero @endif">
            <div>
                <div class="flex flex-wrap items-center gap-3">
                    <h1>{{ $world->name }}</h1>
                    @can('update', $world)
                        <flux:button size="sm" icon="pencil-square" wire:click="editWorld">Edit world</flux:button>
                    @endcan
                </div>
                @if($world->description)
                    <div x-data="{ more: false }">
                        <p x-show="!more">{{ \Illuminate\Support\Str::limit($world->description, 280) }}</p>
                        @if(mb_strlen($world->description) > 280)
                            <p x-show="more" x-cloak>{{ $world->description }}</p>
                            <button type="button" class="sandbox-text-action" @click="more = !more" x-text="more ? 'Show less' : 'Show more'">Show more</button>
                        @endif
                    </div>
                @endif
            </div>
            @if($atlas)
                <a class="world-atlas-preview" href="{{ route('studio.world.maps', ['world' => $world, 'kind' => 'atlas', 'selected' => $atlas->id]) }}" wire:navigate>
                    <img src="{{ route('studio.world.map.image', ['world' => $world, 'map' => $atlas->id]) }}" alt="{{ $atlas->title }} map">
                    <span><flux:icon.globe-alt variant="micro" /> Explore the Atlas <flux:icon.arrow-up-right variant="micro" /></span>
                </a>
            @endif
            <div class="world-home-search">
                <livewire:studio.world-search :world="$world" :shortcut="false" />
            </div>
        </div>

        <nav class="world-overview-links world-home-overview" aria-label="Explore this world">
            @foreach(['Encyclopedia' => ['entries', $counts->entries_count], 'Relationships' => ['relationships', $counts->relationships_count], 'Timeline' => ['timeline', $counts->events_count]] as $label => [$tool, $total])
                <a wire:navigate href="{{ \App\Support\WorldTools::url($world, $tool) }}"><span>{{ $label }}</span><strong>{{ number_format($total) }}</strong></a>
            @endforeach
        </nav>

        <div class="world-home-columns">
            <section class="world-home-section" aria-labelledby="world-home-recent">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="world-home-recent">Recently changed</h2>
                    <flux:button size="sm" icon="clock" :href="route('studio.world.activity', $world)" wire:navigate>World activity</flux:button>
                </div>
                <div class="world-home-list">
                    @forelse($recent as $record)
                        <a class="world-home-row" wire:navigate href="{{ $record['url'] }}"><span class="world-home-label" title="{{ $record['name'] }}">{{ $record['name'] }}</span><small>{{ $record['type'] }} · {{ $record['changed_at']->asDate() }}</small></a>
                    @empty
                        <p class="world-home-row">Nothing recorded in this world yet.</p>
                    @endforelse
                </div>
            </section>
            <section class="world-home-section" aria-labelledby="world-home-books">
                <h2 id="world-home-books">Books in this world</h2>
                <div class="world-home-list">
                    @forelse($books as $book)
                        <a class="world-home-row" href="{{ route('studio.manuscript', $book) }}"><span>{{ $book->title }}</span><flux:icon.arrow-up-right variant="micro" /></a>
                    @empty
                        <p class="world-home-row">No book is linked to this world.</p>
                    @endforelse
                </div>
            </section>
        </div>

        <section class="world-home-section" aria-labelledby="world-home-tools">
            <h2 id="world-home-tools">Tools</h2>
            <div class="world-home-groups">
                @foreach($groups as $group)
                    <div class="world-home-group">
                        <h3><flux:icon :name="$group['icon']" variant="micro" />{{ $group['label'] }}</h3>
                        @foreach($group['tools'] as $toolKey => $tool)
                            @php($count = $counts->{Str::snake($tool['relation']).'_count'})
                            <a class="world-home-tool" wire:navigate href="{{ \App\Support\WorldTools::url($world, $toolKey) }}"><span>{{ $tool['label'] }}</span>@if($count)<span class="count">{{ $count }}</span>@else<span class="count is-empty">Start</span>@endif</a>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>
        <flux:modal wire:model="editing" class="md:w-[34rem]">
            <form wire:submit="saveWorld" class="studio-form">
                <flux:heading size="lg">Edit world</flux:heading>
                @error('conflict')<flux:callout variant="danger" role="alert">{{ $message }}</flux:callout>@enderror
                <flux:input label="Name" wire:model="form.name" maxlength="255" />
                <flux:textarea label="Description" wire:model="form.description" rows="5" maxlength="10000" />
                <div class="studio-form-actions">
                    <flux:button type="button" wire:click="$set('editing', false)">Cancel</flux:button>
                    <flux:button type="submit" variant="primary">Save world</flux:button>
                </div>
            </form>
        </flux:modal>
    </main>
</div>
