<section class="atlas-layouts" @if($working) wire:poll.2s @endif>
    @if($notice)<p class="studio-alert" role="status">{{ $notice }}</p>@endif
    @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror

    @if($establishJob || $establishing)
    <div class="atlas-proposal-working" role="status">
        <strong>{{ ($establishJob?->stage ?? null) === 'draw' ? 'Drawing the established map' : 'Establishing your map' }}</strong>
        <div class="atlas-progress"><span style="width: {{ max(5, $establishJob?->progress ?? 5) }}%"></span></div>
    </div>
    @elseif($established)
    <p class="atlas-established">
        <flux:icon.lock-closed variant="micro" />
        <span><strong>Established map.</strong> Land, seas and places stay where they are. New records are added around them.</span>
    </p>
    @else
    <div class="atlas-establish">
        @if($picture)<img src="{{ route('studio.world.map.preview', ['world' => $world, 'map' => $map->id, 'preview' => $picture->id]) }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="This map's surface">@endif
        <div>
            <h3>Make this your world’s map</h3>
            <p>Establishing keeps this map’s land, seas and places where they are. New records are then added around them, and nothing already on the map moves.</p>
            @if($picture?->approximate)<p class="compile-source-note">The picture is how today’s map engine draws it, and is what will be kept. Map history can establish an earlier revision instead.</p>@endif
            @can('update', $world)
            <div class="atlas-proposal-actions">
                <flux:button size="sm" icon="lock-closed" variant="primary" wire:click="establish({{ $map->revision }})">Establish this map</flux:button>
                <flux:button size="sm" icon="sparkles" wire:click="drawLayout" :disabled="$full">Draw another layout</flux:button>
            </div>
            @endcan
        </div>
    </div>
    @endif

    @if($layouts->isNotEmpty() || $established)
    <details class="atlas-rebuild" @if($layouts->isNotEmpty()) open @endif wire:ignore.self>
        <summary>Other layouts{{ $layouts->isNotEmpty() ? ' ('.$layouts->count().')' : '' }}</summary>
        <p class="compile-source-note">Draws the whole world again from the records, with new coastlines and every place placed afresh. {{ $established ? 'Your established map stays as it is unless you choose a layout.' : 'Nothing changes unless you choose one.' }}</p>
        @if($layouts->isNotEmpty())
        <ul class="atlas-layout-list">
            @foreach($layouts as $layout)
            @php($job = $layoutJobs->get($layout->id))
            <li wire:key="atlas-layout-{{ $layout->id }}">
                @switch($layout->status)
                @case(\App\Enums\AtlasLayoutStatus::Preparing)
                    <div class="atlas-layout-picture atlas-history-drawing">{{ str_starts_with($job?->stage ?? '', 'render') ? 'Drawing' : 'Shaping the world' }}</div>
                    @break
                @case(\App\Enums\AtlasLayoutStatus::Ready)
                    <img class="atlas-layout-picture" src="{{ route('studio.world.map.foundation-image', ['world' => $world, 'map' => $map->id, 'manifest' => $layout->manifest, 'realm' => 'surface']) }}" width="1024" height="640" alt="Layout {{ $loop->iteration }}" loading="lazy">
                    @break
                @case(\App\Enums\AtlasLayoutStatus::Failed)
                    <div class="atlas-layout-picture atlas-layout-problem">{{ $layout->problem }}</div>
                    @break
                @endswitch
                <div class="atlas-layout-caption">
                    <span><strong>Layout {{ $loop->iteration }}</strong> · {{ $layout->created_at->asDateTime() }}@if($outdated[$layout->id]) · drawn from earlier records @endif</span>
                    @can('update', $world)
                    <span class="atlas-proposal-actions">
                        @if($layout->isReady())
                        <flux:button size="xs" variant="primary" wire:click="choose({{ $layout->id }}, {{ $map->revision }})" wire:confirm="{{ $established ? 'Make this layout your world’s map? It replaces the established map, including places added since it was established. The current map stays in Map history.' : 'Make this layout your world’s map? The current map stays in Map history.' }}">Use this layout</flux:button>
                        @endif
                        @if($layout->status !== \App\Enums\AtlasLayoutStatus::Preparing)
                        <flux:button size="xs" variant="ghost" wire:click="discard({{ $layout->id }})">Discard</flux:button>
                        @endif
                    </span>
                    @endcan
                </div>
            </li>
            @endforeach
        </ul>
        @endif
        @can('update', $world)
        @if($established || $layouts->isNotEmpty())
        <flux:button size="sm" icon="sparkles" wire:click="drawLayout" :disabled="$full">{{ $full ? 'Discard a layout to draw another' : 'Draw another layout' }}</flux:button>
        @endif
        @endcan
    </details>
    @endif
</section>
