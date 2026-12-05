@props(['world', 'active' => 'magic'])
@php
    $groups = \App\Support\WorldTools::groups();
    $activeGroup = \App\Support\WorldTools::groupOf($active);
    $activeTool = $activeGroup ? $groups[$activeGroup]['tools'][$active] : null;
@endphp
<nav class="world-bar" aria-label="World tools">
    {{-- With one world, Worlds opens it directly, so the way back to the list and to a new world lives here. --}}
    <flux:dropdown position="bottom" align="start">
        <button type="button" class="world-bar-home" @if($active === 'home') aria-current="page" @endif><flux:icon.globe-alt variant="micro" /><span class="world-bar-name">{{ $world->name }}</span><flux:icon.chevron-down variant="micro" /></button>
        <flux:menu>
            <flux:menu.item icon="home" wire:navigate :href="route('studio.world', $world)">World home</flux:menu.item>
            <flux:menu.item icon="globe-alt" wire:navigate :href="route('studio.worlds', ['all' => 1])">All worlds</flux:menu.item>
            @can('create', \App\Models\World::class)<flux:menu.item icon="plus" wire:navigate :href="route('studio.worlds', ['create' => 1])">New world</flux:menu.item>@endcan
        </flux:menu>
    </flux:dropdown>
    <span class="world-bar-divider" aria-hidden="true"></span>
    <div class="world-bar-groups">
        @foreach($groups as $groupKey => $group)
            <flux:dropdown position="bottom" align="start" wire:key="world-group-{{ $groupKey }}">
                <flux:button size="sm" variant="ghost" icon:trailing="chevron-down" :class="$groupKey === $activeGroup ? 'world-bar-group is-active' : 'world-bar-group'">{{ $group['label'] }}</flux:button>
                <flux:menu>
                    @foreach($group['tools'] as $toolKey => $tool)
                        <flux:menu.item wire:navigate :href="\App\Support\WorldTools::url($world, $toolKey)" :icon="$tool['icon']" :class="$toolKey === $active ? 'is-active' : ''" :aria-current="$toolKey === $active ? 'page' : null">{{ $tool['label'] }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
        @endforeach
    </div>
    <div class="world-bar-mobile">
        <flux:dropdown position="bottom" align="end">
            <flux:button size="sm" variant="ghost" icon:trailing="chevron-down">{{ $activeTool['label'] ?? 'Tools' }}</flux:button>
            <flux:menu>
                @foreach($groups as $groupKey => $group)
                    <flux:menu.group :heading="$group['label']">
                        @foreach($group['tools'] as $toolKey => $tool)
                            <flux:menu.item wire:navigate :href="\App\Support\WorldTools::url($world, $toolKey)" :icon="$tool['icon']" :aria-current="$toolKey === $active ? 'page' : null">{{ $tool['label'] }}</flux:menu.item>
                        @endforeach
                    </flux:menu.group>
                @endforeach
            </flux:menu>
        </flux:dropdown>
    </div>
</nav>
@if($activeGroup)
    <nav class="world-tool-strip" aria-label="{{ $groups[$activeGroup]['label'] }} tools">
        @foreach($groups[$activeGroup]['tools'] as $toolKey => $tool)
            <a href="{{ \App\Support\WorldTools::url($world, $toolKey) }}" wire:navigate @if($toolKey === $active) aria-current="page" @endif>{{ $tool['label'] }}</a>
        @endforeach
    </nav>
@endif
