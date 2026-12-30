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
    <livewire:studio.worlds.atlas-layouts :world="$world" :map-id="$map->id" :key="'atlas-layouts-'.$map->id" />
    @if($map->hasProjections())
    @if($frozen)
        <p class="compile-source-note">Draw a separate layout to compare changes to this established map.</p>
    @else
        @can('update', $world)
            <flux:button size="sm" icon="arrow-path" wire:click="rebuild({{ $map->revision }})" :disabled="$readingWarning !== null || $report === null">Update from canon</flux:button>
            <p class="compile-source-note">Keep unchanged positions in each chart. An adjustment stays with its original place and layer. Review new coastlines before accepting them.</p>
        @endcan
    @endif
    @elseif($frozen)
    <livewire:studio.worlds.atlas-proposal-review :world="$world" :map-id="$map->id" :key="'atlas-proposal-'.$map->id" />
    @else
    @can('update', $world)
    <details class="atlas-rebuild" wire:ignore.self>
        <summary>Update this map from the records</summary>
        <div class="atlas-rebuild-controls" x-data="{ baseline: {{ $map->atlas_definition['rules']['baseline']['revision'] ?? $map->revision }} }">
            <label>Keep land and water from
                <select class="rounded border bg-transparent p-1" x-model.number="baseline">
                    @foreach($map->versions()->orderByDesc('revision')->pluck('revision') as $revision)
                    <option value="{{ $revision }}">Revision {{ $revision }}</option>
                    @endforeach
                </select>
            </label>
            <flux:button size="sm" icon="arrow-path" x-on:click="confirm('Redraw this map from the records? Land and water are kept from the revision you chose; everything else is drawn again. The current revision stays in history.') && $wire.rebuild({{ $map->revision }}, baseline)" :disabled="$readingWarning !== null || $report === null">Update from canon</flux:button>
            <p class="compile-source-note w-full">For a map that is not established yet. Once established, new records are added around it instead.</p>
        </div>
    </details>
    @endcan
    @endif
    @endif

    @if($readingWarning)
        <p class="studio-alert" role="alert">{{ $readingWarning }}</p>
    @endif
    <livewire:studio.worlds.atlas-reading-progress :world="$world" :key="'atlas-reading-'.$world->id" />
    @if($notice)<p class="studio-alert" role="status">{{ $notice }}</p>@endif
    @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
    @if($mapIsStale && !$readingWarning)<p class="studio-alert" role="status">{{ match (true) { $map?->hasProjections() && ! $frozen => 'New geography is available. Update this draft or draw a separate layout to compare.', $map?->hasProjections() => 'The geography has changed. Draw another layout to compare it.', $foundationMap && $frozen => 'The records have changed since this map was drawn. Check for new geography to place what is new.', $foundationMap => 'The records have changed since this map was drawn. Establish it to add what is new around it.', default => 'Rebuild this map to use the current geography and layout rules.' } }}</p>@endif
    @if($archivedOnMap)
    <details class="atlas-report-list" wire:ignore.self>
        <summary>Archived in the records but still on the map ({{ count($archivedOnMap) }})</summary>
        <ul>@foreach($archivedOnMap as $name)<li>{{ $name }}</li>@endforeach</ul>
    </details>
    @endif
    @foreach($cityNotes as $line)<p class="compile-source-note">{{ $line }}</p>@endforeach


    @if($report)
    @if($savedReport)<p class="compile-source-note">Geography at the time this layout was compiled. Open the map to check the generated terrain.</p>@endif
    <dl class="atlas-report-summary">
        <div><dt>Places read</dt><dd>{{ $report['places'] }}</dd></div>
        <div><dt>Drawn</dt><dd>{{ $report['drawn'] }}</dd></div>
        <div><dt>Position proposed</dt><dd>{{ count($report['proposed']) }}</dd></div>
        <div><dt>Not drawn</dt><dd>{{ count($report['not_drawn']) }}</dd></div>
        <div><dt>Issues</dt><dd>{{ count($report['issues']) }}</dd></div>
        <div><dt>Canon checks</dt><dd>{{ $report['checks'] }}</dd></div>
    </dl>
    @if(!empty($report['context']))
    <details class="atlas-report-list"><summary>Other geographical context ({{ count($report['context']) }})</summary><p>{{ implode(', ', $report['context']) }}</p></details>
    @endif
    @if(!empty($coverage))
    <details class="atlas-report-list" wire:ignore.self>
        <summary>Source coverage · {{ number_format($coverage['total']) }} records · {{ count($coverage['issues']) }} gaps to review</summary>
        <p>{{ count($coverage['reviewed_keys']) }} records received an additional coverage review. The checks look for missing evidence and cannot guarantee every description was understood.</p>
        <ul>
        @foreach($coverage['issues'] as $gap)
            <li><strong>{{ $gap['record'] }}</strong><span>{{ $gap['detail'] }}</span>
                @foreach($gap['sources'] as $source)<small>{{ $source['quote'] }}</small>@endforeach
            </li>
        @endforeach
        </ul>
    </details>
    @endif
    @if($report['issues'])
    <details class="atlas-report-list" wire:ignore.self>
        <summary>Geographical issues ({{ count($report['issues']) }})</summary>
        @foreach(collect($report['issues'])->groupBy('type') as $type => $issues)
        <details>
            <summary>{{ str($type)->headline() }} ({{ count($issues) }})</summary>
        <ul>@foreach($issues as $issue)<li><strong>{{ match ($issue['type']) { 'contradiction' => 'Contradiction', 'ambiguous_reference' => 'Ambiguous', 'place_without_entry' => 'No entry for', 'missing_identity' => 'Missing classification', 'layout' => 'Layout limitation', default => str($issue['type'])->headline() } }}</strong> {{ $issue['type'] === 'place_without_entry' ? $issue['mention'] : implode(', ', $issue['names']) }}<span>{{ $issue['detail'] }}</span>
            @foreach($issue['sources'] ?? [] as $source)<small>{{ $source['record'] }} · {{ $source['quote'] }}</small>@endforeach
            @foreach($issue['quotes'] ?? [] as $quote)<small>{{ $issue['record'] }} · {{ $quote }}</small>@endforeach</li>@endforeach</ul>
        </details>
        @endforeach
    </details>
    @endif
    @if($report['not_drawn'])
    <details class="atlas-report-list" wire:ignore.self>
        <summary>Not drawn ({{ count($report['not_drawn']) }})</summary>
        @foreach(collect($report['not_drawn'])->groupBy('dependency') as $parent => $places)
            @if($parent)<strong>Depends on {{ $parent }}</strong>@endif
            <ul>
            @foreach($places as $place)
                <li><a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'entries', 'selected' => $place['entry']]) }}">{{ $place['name'] }}</a>
                    <span>{{ $place['reason'] }}</span>
                    @isset($place['evidence'])<small>{{ $place['evidence'] }}</small>@endisset
                </li>
            @endforeach
            </ul>
        @endforeach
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
