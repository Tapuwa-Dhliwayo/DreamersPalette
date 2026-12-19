@props(['active' => null, 'guard' => false, 'world' => null, 'manuscript' => null])
@php
    $user = auth()->user();
    $navigation = \App\Support\AppNavigation::for($user);
    $activeKey = \App\Support\AppNavigation::activeKey($active);
@endphp
<header class="app-header studio-header">
    <a href="/dashboard" class="app-brand studio-brand" @if($guard) @click="guardLink($event)" @endif>Dreamer’s Palette</a>
    @if(isset($context) && $context->hasActualContent())<div class="studio-header-context">{{ $context }}</div>@endif
    <nav class="app-nav" aria-label="Application">
        @foreach($navigation['items'] as $item)
            <a href="{{ $item['href'] }}" @if($item['key'] === 'worlds' && ! $guard) wire:navigate @endif @if($activeKey === $item['key']) aria-current="page" @endif @if($guard) @click="guardLink($event)" @endif>{{ $item['label'] }}</a>
        @endforeach
    </nav>
    <flux:dropdown class="app-menu" position="bottom" align="end">
        <button type="button" class="app-menu-button" aria-label="Menu"><flux:icon.bars-3 variant="micro" /></button>
        <flux:navmenu>
            @if(isset($context) && $context->hasActualContent())<div class="studio-header-context-menu">{{ $context }}</div><flux:navmenu.separator />@endif
            @foreach($navigation['items'] as $item)
                <flux:navmenu.item :href="$item['href']" :icon="$item['icon']" :wire:navigate="$item['key'] === 'worlds' && ! $guard" :aria-current="$activeKey === $item['key'] ? 'page' : null" :x-on:click="$guard ? 'guardLink($event)' : null">{{ $item['label'] }}</flux:navmenu.item>
            @endforeach
            <flux:navmenu.separator />
            @foreach($navigation['account'] as $item)
                @if($item['divider'] ?? false)<flux:navmenu.separator />@endif
                @if(($item['action'] ?? null) === 'sign-out')
                    <form method="POST" action="{{ $item['href'] }}">@csrf<flux:navmenu.item as="button" type="submit" :icon="$item['icon']">{{ $item['label'] }}</flux:navmenu.item></form>
                @else
                    <flux:navmenu.item :href="$item['href']" :icon="$item['icon']" :x-on:click="$guard ? 'guardLink($event)' : null">{{ $item['label'] }}</flux:navmenu.item>
                @endif
            @endforeach
        </flux:navmenu>
    </flux:dropdown>
    <div class="app-header-tools">
        @can('worlds.view')
            <div class="app-world-search" x-data="{ sheet: false }" :class="{ 'is-sheet': sheet }" @keydown.escape="sheet = false">
                <button type="button" class="app-world-search-toggle" aria-label="Search worlds" @click="sheet = true; $nextTick(() => $el.parentElement.querySelector('input')?.focus())"><flux:icon.magnifying-glass variant="micro" /></button>
                <div class="app-world-search-field"><livewire:studio.world-search :world="$world" :manuscript="$manuscript" /><button type="button" class="app-world-search-close" aria-label="Close search" @click="sheet = false"><flux:icon.x-mark variant="micro" /></button></div>
            </div>
        @endcan
        @canany(['worlds.update', 'poems.update', 'manuscripts.update'])<livewire:studio.assistant-activity />@endcanany
    </div>
    <flux:dropdown class="app-user-menu" position="bottom" align="end">
        <button type="button" class="app-user" aria-label="Account menu">{{ $user->profile?->display_name ?: $user->name }}<flux:icon.chevron-down variant="micro" /></button>
        <flux:navmenu>
            @foreach($navigation['account'] as $item)
                @if($item['divider'] ?? false)<flux:navmenu.separator />@endif
                @if(($item['action'] ?? null) === 'sign-out')
                    <form method="POST" action="{{ $item['href'] }}">@csrf<flux:navmenu.item as="button" type="submit" :icon="$item['icon']">{{ $item['label'] }}</flux:navmenu.item></form>
                @else
                    <flux:navmenu.item :href="$item['href']" :icon="$item['icon']" :x-on:click="$guard ? 'guardLink($event)' : null">{{ $item['label'] }}</flux:navmenu.item>
                @endif
            @endforeach
        </flux:navmenu>
    </flux:dropdown>
</header>
