@php($status = $proposal?->status)
<section class="atlas-proposal" @if($status === \App\Enums\AtlasProposalStatus::Preparing) wire:poll.2s @endif>
    @if($notice)<p class="studio-alert" role="status">{{ $notice }}</p>@endif
    @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror

    @switch($status)
    @case(null)
        @can('update', $world)
        <div class="atlas-proposal-start">
            <flux:button size="sm" icon="sparkles" variant="primary" wire:click="check">Check for new geography</flux:button>
            <span>Places new records describe. Nothing already on the map moves.</span>
        </div>
        @endcan
        @break

    @case(\App\Enums\AtlasProposalStatus::Preparing)
        <div class="atlas-proposal-working" role="status">
            <strong>{{ match ($job?->stage) { 'read' => 'Reading the records', 'place' => 'Placing new geography', 'draw' => 'Drawing before and after', default => 'Opening the established map' } }}</strong>
            <div class="atlas-progress"><span style="width: {{ max(5, $job?->progress ?? 5) }}%"></span></div>
        </div>
        @break

    @case(\App\Enums\AtlasProposalStatus::Empty)
        <div class="atlas-proposal-outcome">
            <p>{{ $outdated ? 'Nothing new was found, but the records have changed since this check.' : 'Nothing new to add. Every place the records describe is already on the map.' }}</p>
            @can('update', $world)
            <div class="studio-heading-actions">
                @if($outdated)<flux:button size="sm" icon="arrow-path" wire:click="check">Check again</flux:button>@endif
                <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="dismiss">Close</flux:button>
            </div>
            @endcan
        </div>
        @break

    @case(\App\Enums\AtlasProposalStatus::Unresolved)
    @case(\App\Enums\AtlasProposalStatus::Failed)
        <div class="atlas-proposal-outcome atlas-proposal-problem" role="alert">
            <div>
                <strong>{{ $status === \App\Enums\AtlasProposalStatus::Unresolved ? 'The new geography needs a decision' : 'The check did not finish' }}</strong>
                <p>@if($concerns){{ implode(', ', $concerns) }}: @endif{{ $proposal->problem }}</p>
                @if($status === \App\Enums\AtlasProposalStatus::Unresolved)<p>Change the records, or rebuild the whole map.</p>@endif
            </div>
            @can('update', $world)
            <div class="studio-heading-actions">
                @if($status === \App\Enums\AtlasProposalStatus::Failed)<flux:button size="sm" icon="arrow-path" wire:click="check">Try again</flux:button>@endif
                <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="dismiss">Close</flux:button>
            </div>
            @endcan
        </div>
        @break

    @case(\App\Enums\AtlasProposalStatus::Ready)
        <div class="atlas-proposal-review">
            <div class="atlas-proposal-heading">
                <h3>New geography from the records</h3>
                <p>
                    {{ $changes->count() === 1 ? '1 new place' : $changes->count().' new places' }}.
                    {{ number_format(array_sum($unchanged)) }} features already on the map stay exactly where they are
                    <span class="atlas-proposal-realms">({{ collect($unchanged)->map(fn ($count, $id) => ($realmNames[$id] ?? Str::headline($id)).' '.$count)->implode(' · ') }})</span>.
                </p>
            </div>

            @if($stale)
            <p class="studio-alert" role="alert">The map changed after this check. Check again to place these against the current map.</p>
            @elseif($outdated)
            <p class="studio-alert" role="status">The records changed after this check. Adding now places what was read at the time; check again to include the changes.</p>
            @endif

            @if(count($realms) > 1)
            <div class="atlas-history-realms" role="tablist" aria-label="Realm">
                @foreach($realms as $id)
                <button role="tab" aria-selected="{{ $realm === $id ? 'true' : 'false' }}" wire:click="$set('realm', '{{ $id }}')" @class(['active' => $realm === $id])>{{ $realmNames[$id] ?? Str::headline($id) }}</button>
                @endforeach
            </div>
            @endif

            @php($frame = $proposal->review['frames'][$realm] ?? [2048, 1280])
            <div class="atlas-proposal-compare">
                <figure>
                    <img src="{{ route('studio.world.map.foundation-image', ['world' => $world, 'map' => $map->id, 'manifest' => $proposal->base_manifest, 'realm' => $realm]) }}" alt="The map now" width="1024" height="640">
                    <figcaption>Now</figcaption>
                </figure>
                <figure>
                    <div class="atlas-proposal-after">
                        <img src="{{ route('studio.world.map.foundation-image', ['world' => $world, 'map' => $map->id, 'manifest' => $proposal->candidate_manifest, 'realm' => $realm]) }}" alt="The map with the new places" width="1024" height="640">
                        @foreach($changes->where('realm', $realm) as $change)
                        @if(isset($change['after']['x'], $change['after']['y']))
                        @if(isset($change['after']['r']))
                        {{-- New land is circled so the coast stays visible. --}}
                        <span @class(['atlas-proposal-ring', 'is-left-out' => ! in_array($change['feature'], $kept, true)]) style="left: {{ round(100 * $change['after']['x'] / $frame[0], 2) }}%; top: {{ round(100 * $change['after']['y'] / $frame[1], 2) }}%; width: {{ round(100 * 2.6 * $change['after']['r'] / $frame[0], 2) }}%"><span>{{ $change['after']['name'] }}</span></span>
                        @else
                        <span @class(['atlas-proposal-marker', 'is-left-out' => ! in_array($change['feature'], $kept, true)]) style="left: {{ round(100 * $change['after']['x'] / $frame[0], 2) }}%; top: {{ round(100 * $change['after']['y'] / $frame[1], 2) }}%">{{ $change['after']['name'] }}</span>
                        @endif
                        @endif
                        @endforeach
                    </div>
                    <figcaption>With the new places</figcaption>
                </figure>
            </div>

            <ul class="atlas-proposal-list">
                @foreach($changes as $change)
                @php($problems = $blockers->filter(fn ($blocker) => in_array($change['feature'], $blocker['features'], true)))
                <li>
                    <label>
                        @can('update', $world)<input type="checkbox" value="{{ $change['feature'] }}" wire:model.live="kept">@endcan
                        <span>
                            @if($change['entry'])<a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'entries', 'selected' => $change['entry']]) }}">{{ $change['after']['name'] ?? $change['feature'] }}</a>@else{{ $change['after']['name'] ?? $change['feature'] }}@endif
                            <small>{{ $change['after']['type'] ?? '' }}@if($change['host_name']) · in {{ $change['host_name'] }}@endif · {{ $realmNames[$change['realm']] ?? Str::headline($change['realm']) }}</small>
                            @foreach($problems as $problem)<em class="atlas-proposal-blocker">{{ $problem['message'] }}</em>@endforeach
                        </span>
                    </label>
                </li>
                @endforeach
            </ul>

            @foreach($blockers->filter(fn ($blocker) => $blocker['features'] === [] || array_diff($blocker['features'], $changes->pluck('feature')->all()) === $blocker['features']) as $blocker)
            <p class="studio-alert" role="alert">{{ $blocker['message'] }}</p>
            @endforeach

            @if($notices->isNotEmpty())
            <details class="atlas-report-list">
                <summary>Issues already on the map ({{ $notices->count() }}), not caused by these places</summary>
                <ul>@foreach($notices as $notice)<li>{{ $notice['message'] }}</li>@endforeach</ul>
            </details>
            @endif

            @can('update', $world)
            <div class="atlas-proposal-actions">
                @if($stale)
                <flux:button size="sm" icon="arrow-path" variant="primary" wire:click="check">Check again</flux:button>
                @elseif($keepsEverything)
                <flux:button size="sm" icon="plus" variant="primary" wire:click="accept" :disabled="$blockers->isNotEmpty()">{{ $changes->count() === 1 ? 'Add this place to the atlas' : 'Add these places to the atlas' }}</flux:button>
                @if($outdated)<flux:button size="sm" icon="arrow-path" wire:click="check">Check again</flux:button>@endif
                @else
                <flux:button size="sm" icon="arrow-path" variant="primary" wire:click="recheck" :disabled="$kept === []">{{ match (count($kept)) { 0 => 'Keep at least one place', 1 => 'Check again with 1 place', default => 'Check again with '.count($kept).' places' } }}</flux:button>
                @endif
                <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="dismiss">Not now</flux:button>
            </div>
            @endcan
        </div>
        @break
    @endswitch
</section>
