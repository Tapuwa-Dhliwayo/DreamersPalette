<div>
    <x-studio.header active="worlds" :world="$world" />
    @unless($world->trashed())<x-studio.world-tools :world="$world" active="home" />@endunless
    <main id="studio-main" class="world-home">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="studio-page-title">World activity</h1>
            <flux:button href="{{ $world->trashed() ? route('studio.worlds', ['show' => 'archived']) : route('studio.world', $world) }}" wire:navigate icon="arrow-left">{{ $world->trashed() ? 'Archived worlds' : 'World overview' }}</flux:button>
        </div>
        @if($notice)
            <flux:callout variant="success" icon="check-circle" role="status">{{ $notice }}</flux:callout>
        @endif
        @error('structure')
            <flux:callout variant="danger" icon="exclamation-circle" role="alert">{{ $message }}</flux:callout>
        @enderror
        <div class="divide-y divide-current/10">
            @forelse($batches as $batch)
                <section class="world-activity-batch" wire:key="world-batch-{{ $batch->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <flux:heading>{{ $batch->title }}</flux:heading>
                            <flux:text size="sm">{{ $batch->client_name }} · {{ $batch->created_at->asDateTime() }} · {{ count($batch->summary) }} {{ Str::plural('record', count($batch->summary)) }}</flux:text>
                        </div>
                        @if($batch->reversed_at)
                            <flux:badge>Undone</flux:badge>
                        @else
                            @can($world->trashed() ? 'restore' : 'update', $world)
                                <flux:button size="sm" icon="arrow-uturn-left" wire:click="undo({{ $batch->id }})" wire:confirm="Undo this batch of world changes?">Undo batch</flux:button>
                            @endcan
                        @endif
                    </div>
                    <details wire:ignore.self @if($loop->first) open @endif>
                        <summary>Records changed</summary>
                        <ul class="grid gap-1 pl-0 text-sm sm:grid-cols-2">
                        @foreach($batch->summary as $change)
                            @php($action = match ($change['action']) { 'create' => 'Created', 'update' => 'Updated', 'archive' => 'Archived', 'restore' => 'Restored' })
                            <li class="flex items-baseline gap-2">
                                <span class="opacity-75">{{ $action }}</span>
                                @if($world->trashed())
                                    <span>{{ $change['name'] }}</span>
                                @else
                                    <flux:link href="{{ $context->url($world, $change['key']) }}" wire:navigate>{{ $change['name'] }}</flux:link>
                                @endif
                            </li>
                        @endforeach
                        </ul>
                    </details>
                </section>
            @empty
                <flux:text>Connected apps haven’t changed this world yet.</flux:text>
            @endforelse
        </div>
        {{ $batches->links() }}
    </main>
</div>
