<section class="atlas-geography">
    <div class="compile-section-heading">
        <h2>World geography</h2>
        @can('update', $world)
        <div class="studio-heading-actions">
            @if($map?->isBuiltFromWorld())
            @unless($foundationMap)
            <flux:button size="sm" icon="arrow-path" wire:click="rebuild({{ $map->revision }})" :disabled="$readingWarning !== null || $report === null">Update from canon</flux:button>
            @endunless
            @else
            <flux:button size="sm" icon="globe-alt" variant="primary" wire:click="generate" :disabled="$readingWarning !== null || $report === null">Generate map from this world</flux:button>
            @endif
        </div>
        @endcan
    </div>

    @if($foundationMap)
    <livewire:studio.worlds.atlas-proposal-review :world="$world" :map-id="$map->id" :key="'atlas-proposal-'.$map->id" />
    @can('update', $world)
    <details class="atlas-rebuild" wire:ignore.self>
        <summary>Rebuild the whole map</summary>
        @if($frozen)
        <div class="atlas-rebuild-controls">
            <flux:button size="sm" wire:click="rebuild({{ $map->revision }}, null, true)" wire:confirm="Replace the established land and water with new coastlines from current canon? The current revision stays in history." :disabled="$readingWarning !== null || $report === null">Regenerate coastlines</flux:button>
            <p class="compile-source-note w-full">Draws the whole map again from the records. Places added since the map was established are placed afresh.</p>
        </div>
        @else
        <div class="atlas-rebuild-controls" x-data="{ baseline: {{ $map->atlas_definition['rules']['baseline']['revision'] ?? $map->revision }} }">
            <label>Keep surface from
                    <select class="rounded border bg-transparent p-1" x-model.number="baseline">
                        @foreach($map->versions()->orderByDesc('revision')->pluck('revision') as $revision)
                        <option value="{{ $revision }}">Revision {{ $revision }}</option>
                        @endforeach
                    </select>
                </label>
                <flux:button size="sm" icon="arrow-path" x-on:click="confirm('Rebuild the whole map from the records? Land and water are kept from the revision you chose; everything else is drawn again. The current revision stays in history.') && $wire.rebuild({{ $map->revision }}, baseline)" :disabled="$readingWarning !== null || $report === null">Update from canon</flux:button>
                <flux:button size="sm" wire:click="rebuild({{ $map->revision }}, null, true)" wire:confirm="Replace the approved land and water layout with new coastlines from current canon? The previous revision stays in history." :disabled="$readingWarning !== null || $report === null">Regenerate coastlines</flux:button>
                <p class="compile-source-note w-full">Update from canon keeps the land and water from revision <span x-text="baseline"></span>. Choose the revision with the coastline you want to keep.</p>
            </div>
        @endif
    </details>
    @endcan
    @endif

    @if($readingWarning)
        <p class="studio-alert" role="alert">{{ $readingWarning }}</p>
    @endif
    <livewire:studio.worlds.atlas-reading-progress :world="$world" :key="'atlas-reading-'.$world->id" />
    @if($notice)<p class="studio-alert" role="status">{{ $notice }}</p>@endif
    @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
    @if($mapIsStale && !$readingWarning)<p class="studio-alert" role="status">{{ $foundationMap ? 'The records have changed since this map was drawn. Check for new geography to place what is new.' : 'Rebuild this map to use the current geography and layout rules.' }}</p>@endif
    @if($archivedOnMap)
    <details class="atlas-report-list" wire:ignore.self>
        <summary>Archived in the records but still on the map ({{ count($archivedOnMap) }})</summary>
        <ul>@foreach($archivedOnMap as $name)<li>{{ $name }}</li>@endforeach</ul>
    </details>
    @endif
    @foreach($cityNotes as $line)<p class="compile-source-note">{{ $line }}</p>@endforeach


    @if($report)
    <dl class="atlas-report-summary">
        <div><dt>Places read</dt><dd>{{ $report['places'] }}</dd></div>
        <div><dt>Drawn</dt><dd>{{ $report['drawn'] }}</dd></div>
        <div><dt>Position proposed</dt><dd>{{ count($report['proposed']) }}</dd></div>
        <div><dt>Not drawn</dt><dd>{{ count($report['not_drawn']) }}</dd></div>
        <div><dt>Issues</dt><dd>{{ count($report['issues']) }}</dd></div>
        <div><dt>Canon checks</dt><dd>{{ $report['checks'] }}</dd></div>
    </dl>
    @if($report['issues'])
    <details class="atlas-report-list" wire:ignore.self>
        <summary>Issues in the records ({{ count($report['issues']) }})</summary>
        <ul>@foreach($report['issues'] as $issue)<li><strong>{{ match ($issue['type']) { 'contradiction' => 'Contradiction', 'ambiguous_reference' => 'Ambiguous', 'place_without_entry' => 'No entry for' } }}</strong> {{ $issue['type'] === 'place_without_entry' ? $issue['mention'] : implode(', ', $issue['names']) }}<span>{{ $issue['detail'] }}</span></li>@endforeach</ul>
    </details>
    @endif
    @if($report['not_drawn'])
    <details class="atlas-report-list" wire:ignore.self>
        <summary>Not drawn ({{ count($report['not_drawn']) }})</summary>
        <ul>@foreach($report['not_drawn'] as $place)<li><a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'entries', 'selected' => $place['entry']]) }}">{{ $place['name'] }}</a><span>{{ $place['reason'] }}</span></li>@endforeach</ul>
    </details>
    @endif
    @if($report['proposed'])
    <details class="atlas-report-list" wire:ignore.self>
        <summary>Positions the records do not state ({{ count($report['proposed']) }})</summary>
        <ul>@foreach($report['proposed'] as $place)<li><a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'entries', 'selected' => $place['entry']]) }}">{{ $place['name'] }}</a></li>@endforeach</ul>
    </details>
    @endif
    @foreach($report['unsupported'] as $line)<p class="compile-source-note">{{ $line }}</p>@endforeach
    @endif
</section>
