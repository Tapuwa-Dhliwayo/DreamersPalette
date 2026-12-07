<section class="atlas-geography">
    <div class="compile-section-heading">
        <h2>World geography</h2>
        @can('update', $world)
        <div class="studio-heading-actions">
            @if($map?->isBuiltFromWorld())
            <flux:button size="sm" icon="arrow-path" variant="{{ $mapIsStale ? 'primary' : 'filled' }}" wire:click="rebuild({{ $map->revision }})" wire:confirm="Rebuild this map from the world's current geography? Places keep their ids, so your moved places, locks and paint still apply." :disabled="$reading || $report === null">Rebuild from the world</flux:button>
            @else
            <flux:button size="sm" icon="globe-alt" variant="primary" wire:click="generate" :disabled="$reading || $report === null">Generate map from this world</flux:button>
            @endif
        </div>
        @endcan
    </div>

    <livewire:studio.worlds.atlas-reading-progress :world="$world" :key="'atlas-reading-'.$world->id" />
    @if($notice)<p class="studio-alert" role="status">{{ $notice }}</p>@endif
    @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
    @if($mapIsStale)<p class="studio-alert" role="status">Rebuild this map to use the current geography and layout rules.</p>@endif
    @foreach($cityNotes as $line)<p class="compile-source-note">{{ $line }}</p>@endforeach

    @can('update', $world)
    @if($settlements)
    <form class="atlas-city-form" wire:submit="buildCity">
        <flux:select size="sm" wire:model="cityForm.settlement" label="Draw a settlement as a city" placeholder="Choose a settlement">
            @foreach($settlements as $id => $name)<flux:select.option value="{{ $id }}">{{ $name }}</flux:select.option>@endforeach
        </flux:select>
        <flux:button size="sm" type="submit" icon="building-office-2" :disabled="$reading">Build city map</flux:button>
    </form>
    @error('cityForm.settlement')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
    @endif
    @endcan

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
