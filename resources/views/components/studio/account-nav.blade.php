@props(['current'])

<flux:navbar aria-label="Settings" class="account-tabs mb-6 border-b border-neutral-200">
    @can('account.view')<flux:navbar.item :href="route('account.profile')" :current="$current === 'profile'" icon="user-circle">Profile</flux:navbar.item>@endcan
    @can('account.security.manage')<flux:navbar.item :href="route('account.security')" :current="$current === 'security'" icon="shield-check">Sign-in &amp; security</flux:navbar.item>@endcan
    @canany(['worlds.update', 'poems.update'])<flux:navbar.item :href="route('studio.assistant-connections')" :current="$current === 'ai'" icon="sparkles">AI accounts</flux:navbar.item>@endcanany
    @can('account.external-access')<flux:navbar.item :href="route('account.connections')" :current="$current === 'connections'" icon="link">Apps that can read your writing</flux:navbar.item>@endcan
    @can('trash.view')<flux:navbar.item href="/dashboard/trash" icon="archive-box">Archived</flux:navbar.item>@endcan
</flux:navbar>
