<div @if($active) wire:poll.5s="refreshReading" @endif>
    <div class="compile-section-heading">
        <div>
            <p class="compile-source-note">
                {{ $progress['read'] }} of {{ $progress['total'] }} records read
                @if(!$active && isset($progress['last_read_at'])) · last read {{ $progress['last_read_at']->asDateTime() }}@endif
                @if(!$active && $progress['pending'] > 0) · {{ $progress['pending'] }} pending @endif
            </p>
            @if($active)
                <p class="compile-source-note" role="status">{{ match($reading->status) {
                    'queued' => 'Waiting to start. You can leave this page.',
                    'waiting' => 'The reading service is busy. Atlas will retry '.($reading->retry_at?->isFuture() ? $reading->retry_at->diffForHumans() : 'shortly').'. You can leave this page.',
                    'pausing' => 'Pausing after the current batch finishes.',
                    default => 'Reading in the background. You can leave this page.',
                } }}</p>
            @endif
        </div>
        @can('update', $world)
            @if($active)
                <flux:button size="sm" icon="pause" wire:click="pauseReading" wire:loading.attr="disabled" wire:target="pauseReading" :disabled="$reading->status === 'pausing'">Pause reading</flux:button>
            @else
                <flux:button size="sm" icon="book-open" wire:click="startReading" wire:loading.attr="disabled" wire:target="startReading" :disabled="! $configured || $progress['pending'] === 0">{{ match (true) {
                    $progress['pending'] === 0 => 'Records up to date',
                    $reading?->status === 'paused' => 'Resume reading',
                    $progress['read'] === 0 => 'Read world records',
                    default => 'Read '.$progress['pending'].' pending records',
                } }}</flux:button>
            @endif
        @endcan
    </div>
    @if($active || $progress['pending'] > 0)
        <div class="atlas-progress" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $progress['total'] }}" aria-valuenow="{{ $progress['read'] }}" aria-label="Records read"><span style="width: {{ $progress['total'] ? round($progress['read'] / $progress['total'] * 100, 1) : 0 }}%"></span></div>
    @endif
    @if($reading?->status === 'failed')
        <p class="studio-alert" role="status">Reading stopped. Completed readings are still available. Retry to continue.</p>
    @elseif($reading?->status === 'complete' && count($reading->failed_keys ?? []) > 0)
        <p class="studio-alert" role="status">{{ count($reading->failed_keys) }} records couldn’t be read. Their last readings, where available, were kept.</p>
    @endif
    @unless($configured)
        <p class="studio-alert">The extraction service key is not set on this server, so records cannot be read.</p>
    @endunless
</div>
