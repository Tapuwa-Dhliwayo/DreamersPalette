<section class="atlas-geography" x-data x-on:atlas-read-step.window="$wire.step()">
    <div class="compile-section-heading">
        <h2>World geography</h2>
        @can('update', $world)
        <div class="studio-heading-actions">
            @if($reading)
            <flux:button size="sm" icon="pause" wire:click="stopReading">Pause reading</flux:button>
            @else
            <flux:button size="sm" icon="book-open" wire:click="startReading" :disabled="! $configured || $progress['pending'] === 0">{{ match (true) { $progress['read'] === 0 => 'Read world records', $progress['pending'] > 0 => 'Read '.$progress['pending'].' changed records', default => 'Records up to date' } }}</flux:button>
            @endif
            @if($map?->isBuiltFromWorld())
            <flux:button size="sm" icon="arrow-path" variant="{{ $mapIsStale ? 'primary' : 'filled' }}" wire:click="rebuild({{ $map->revision }})" wire:confirm="Rebuild this map from the world's current geography? Places keep their ids, so your moved places, locks and paint still apply." :disabled="$reading || $progress['read'] === 0">Rebuild from the world</flux:button>
            @else
            <flux:button size="sm" icon="globe-alt" variant="primary" wire:click="generate" :disabled="$reading || $progress['read'] === 0">Generate map from this world</flux:button>
            @endif
        </div>
        @endcan
    </div>

    <p class="compile-source-note">
        {{ $progress['read'] }} of {{ $progress['total'] }} records read
        @if($progress['last_read_at']) · last read {{ $progress['last_read_at']->asDateTime() }}@endif
        @if($progress['pending'] > 0 && ! $reading) · {{ $progress['pending'] }} new or changed since @endif
    </p>
    @if($reading || $progress['pending'] > 0)
    <div class="atlas-progress" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $progress['total'] }}" aria-valuenow="{{ $progress['read'] }}" aria-label="Records read"><span style="width: {{ $progress['total'] ? round($progress['read'] / $progress['total'] * 100, 1) : 0 }}%"></span></div>
    @endif
    @if($reading)<p class="compile-source-note" role="status" wire:loading wire:target="step,startReading">Reading the next records…</p>@endif
    @if($notice)<p class="studio-alert" role="status">{{ $notice }}</p>@endif
    @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
    @if($mapIsStale)<p class="studio-alert" role="status">The world's geography has changed since this map was built.</p>@endif
    @unless($configured)<p class="studio-alert">The extraction service key is not set on this server, so records cannot be read.</p>@endunless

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
