<section class="atlas-history" @if($drawing) wire:poll.4s @endif>
    <div class="compile-section-heading">
        <h2>Map history</h2>
        <span class="atlas-history-count">{{ $total }} {{ Str::plural('revision', $total) }}</span>
    </div>

    @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
    @if($selected)
    @php($milestone = $milestones->get($selected->revision))
    <div class="atlas-history-detail">
        <div class="atlas-history-detail-heading">
            <div>
                <h3>{{ $milestone?->name ?? 'Revision '.$selected->revision }}</h3>
                <p>@if($milestone)Revision {{ $selected->revision }} · @endif{{ $selected->origin() }} · {{ $selected->created_at->asDateTime() }}@if($selected->revision === $map->revision) · <strong>Current</strong>@endif</p>
            </div>
            @can('update', $world)
            @if(! $map->trashed())
            <div class="studio-heading-actions">
                @if($selected->manifest && $selected->revision !== $map->revision)
                <flux:button size="sm" icon="eye" :href="route('studio.world.map.atlas', ['world' => $world, 'map' => $map->id, 'revision' => $selected->revision])">Open this revision</flux:button>
                @endif
                <flux:button size="sm" icon="bookmark" wire:click="nameMilestone">{{ $milestone ? 'Rename milestone' : 'Name milestone' }}</flux:button>
                @if(! $selected->manifest && $foundationMap)
                <flux:button size="sm" icon="lock-closed" wire:click="establish({{ $map->revision }})" wire:confirm="{{ $established ? 'Make revision '.$selected->revision.' your world’s established map? The current map stays in history.' : 'Establish revision '.$selected->revision.' as your world’s map? New records are then added around it.' }}">Establish this map</flux:button>
                @endif
                @if($selected->revision !== $map->revision)
                <flux:button size="sm" icon="arrow-uturn-left" variant="primary" wire:click="restore({{ $map->revision }})" wire:confirm="Restore revision {{ $selected->revision }} as a new revision? The revisions after it stay in history.">Restore this map</flux:button>
                @endif
            </div>
            @endif
            @endcan
        </div>

        @if($previews->count() > 1)
        <div class="atlas-history-realms" role="tablist" aria-label="Realm">
            @foreach($previews as $id => $preview)
            <button role="tab" aria-selected="{{ $realm === $id ? 'true' : 'false' }}" wire:click="$set('realm', '{{ $id }}')" @class(['active' => $realm === $id])>{{ $realms[$id] ?? Str::headline($id) }}</button>
            @endforeach
        </div>
        @endif

        @if($previews->has($realm))
        @php($preview = $previews[$realm])
        @if($comparisons->isNotEmpty())
        <label class="compile-source-note">Compare revision {{ $selected->revision }} with
            <select wire:model.live.number="compareRevision" class="rounded border px-2 py-1">
                <option value="">No comparison</option>
                @foreach($comparisons as $number => $other)
                <option value="{{ $number }}">Revision {{ $number }}</option>
                @endforeach
            </select>
        </label>
        @endif
        <div x-data="{ split: 50 }" wire:key="comparison-{{ $selected->id }}-{{ $preview->id }}-{{ $comparison?->id }}">
            <div class="relative max-w-3xl">
            <img class="atlas-history-preview" src="{{ route('studio.world.map.preview', ['world' => $world, 'map' => $map->id, 'preview' => $preview->id]) }}" width="{{ $preview->width }}" height="{{ $preview->height }}" alt="{{ $realms[$realm] ?? Str::headline($realm) }} of revision {{ $selected->revision }}">
                @if($comparison)
                <img class="atlas-history-preview absolute inset-0" :style="'clip-path: inset(0 ' + (100 - split) + '% 0 0)'" src="{{ route('studio.world.map.preview', ['world' => $world, 'map' => $map->id, 'preview' => $comparison->id]) }}" alt="Revision {{ $compareRevision }}">
                <span class="absolute inset-y-0 border-l-2 border-white shadow" :style="'left:' + split + '%'"></span>
                @endif
            </div>
            @if($comparison)
            <label class="flex items-center gap-3 text-sm">
                <span>Revision {{ $compareRevision }}</span>
                <input class="grow" type="range" min="0" max="100" x-model="split" aria-label="Compare map revisions">
                <span>Revision {{ $selected->revision }}</span>
            </label>
            @if($comparison->approximate)<p class="compile-source-note">The comparison uses a redrawn preview.</p>@endif
            @endif
        </div>
        @if($preview->approximate)<p class="compile-source-note">Redrawn by the current map engine from this revision's saved settings.</p>@endif
        @if($selected->snapshot['image_path'] ?? null)
        <a class="compile-source-note underline" href="{{ route('studio.world.map.image', ['world' => $world, 'map' => $map->id, 'version' => $selected->id]) }}" target="_blank" rel="noopener">The image saved with this revision</a>
        @endif
        @elseif($drawing)
        <div class="atlas-history-preview atlas-history-drawing" role="status">Drawing previews</div>
        @elseif($selected->snapshot['image_path'] ?? null)
        <img class="atlas-history-preview atlas-history-saved" src="{{ route('studio.world.map.image', ['world' => $world, 'map' => $map->id, 'version' => $selected->id]) }}" alt="Revision {{ $selected->revision }} as saved">
        @else
        <p class="world-empty">No picture was kept for this revision.</p>
        @endif
    </div>
    @endif

    <ol class="atlas-history-list">
        @foreach($versions as $version)
        @php($thumbnail = $version->previews->firstWhere('realm', 'surface') ?? $version->previews->first())
        <li>
            <button wire:click="select({{ $version->revision }})" @class(['active' => $selected?->revision === $version->revision]) aria-current="{{ $selected?->revision === $version->revision ? 'true' : 'false' }}">
                @if($thumbnail)<img src="{{ route('studio.world.map.preview', ['world' => $world, 'map' => $map->id, 'preview' => $thumbnail->id]) }}" alt="" loading="lazy">@elseif($version->snapshot['image_path'] ?? null)<img src="{{ route('studio.world.map.image', ['world' => $world, 'map' => $map->id, 'version' => $version->id]) }}" alt="" loading="lazy">@else<span class="atlas-history-thumb-empty"></span>@endif
                <span class="atlas-history-row">
                    <strong>{{ $milestones->get($version->revision)?->name ?? 'Revision '.$version->revision }}</strong>
                    <span>{{ $version->created_at->asDateTime() }} · {{ $version->origin() }}</span>
                </span>
                @if($version->revision === $map->revision)<span class="atlas-history-current">Current</span>@endif
            </button>
        </li>
        @endforeach
    </ol>
    @if($total > $versions->count() || $showAll)
    <flux:button size="sm" variant="ghost" wire:click="$toggle('showAll')">{{ $showAll ? 'Show recent revisions' : 'Show all '.$total.' revisions' }}</flux:button>
    @endif

    <flux:modal wire:model="naming" class="md:w-[28rem]">
        <form wire:submit="saveMilestone" class="space-y-4">
            <flux:heading size="lg">Milestone for revision {{ $selected?->revision }}</flux:heading>
            <flux:input label="Name" wire:model="milestone.name" maxlength="120" />
            <div class="flex justify-between gap-2">
                @if($selected && $milestones->has($selected->revision))<flux:button variant="ghost" icon="trash" wire:click="removeMilestone">Remove name</flux:button>@else<span></span>@endif
                <flux:button type="submit" variant="primary" icon="check">Save milestone</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
