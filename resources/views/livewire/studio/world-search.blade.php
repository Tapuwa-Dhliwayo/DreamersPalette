<div class="world-search" x-data="{ open: false }" @click.outside="open = false"
    @if($shortcut) @keydown.window="if ($event.key === '/' && !$event.ctrlKey && !$event.metaKey && !['INPUT','TEXTAREA','SELECT'].includes(document.activeElement?.tagName) && !document.activeElement?.isContentEditable) { $event.preventDefault(); $refs.search.focus() }" @endif>
    <flux:input x-ref="search" type="search" icon="magnifying-glass" wire:model.live.debounce.200ms="query" wire:keydown.enter.prevent="openFirst" @focus="open = true" @keydown.escape="open = false; $refs.search.blur()" :placeholder="$world || $manuscript ? 'Search this world' : 'Search your worlds'" aria-label="Search world records" autocomplete="off" />
    @if(trim($query) !== '')
        <div class="world-search-results" x-show="open" role="listbox" aria-label="Search results">
            @forelse($results as $result)
                <a href="{{ $result['url'] }}" @if(!$manuscript) wire:navigate @endif role="option" wire:key="result-{{ $loop->index }}"><span>{{ $result['name'] }}</span><small>{{ $result['type'] }}@if($result['world']) · {{ $result['world'] }}@endif</small></a>
            @empty
                <p role="status">Nothing in your world matches “{{ $query }}”.</p>
            @endforelse
        </div>
    @endif
</div>
