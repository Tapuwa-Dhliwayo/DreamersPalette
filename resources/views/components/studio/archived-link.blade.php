@props(['count' => 0, 'archived' => false, 'property' => 'archived', 'label' => 'Archived', 'disabled' => false, 'listens' => true])
{{-- Quiet link under a list. Also hosts the page's single listener for the undo action of the archive toast. --}}
<div class="archived-link" @if($listens) x-data x-on:undo-archive.window="$wire.$call($event.detail.method, ...$event.detail.arguments)" @endif>
    @if($archived)
        <button type="button" wire:click="$set('{{ $property }}', false)" @disabled($disabled)>← Back to active</button>
    @elseif($count > 0)
        <button type="button" wire:click="$set('{{ $property }}', true)" @disabled($disabled)>{{ $label }} ({{ $count }})</button>
    @endif
</div>
