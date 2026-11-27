<div>
    <x-studio.header active="write">
        <x-slot:context><a href="{{ route('studio.manuscript', $manuscript) }}">← {{ $manuscript->title }}</a></x-slot:context>
    </x-studio.header>
    <main id="studio-main" class="manuscript-library">
        <h1 class="studio-page-title">Restore {{ $draft->name }}</h1>
        <form wire:submit="restore" class="studio-form manuscript-details-form">
            <p>Your current writing is first saved as a version, so nothing is lost. Version {{ $form->draft_number + 1 }} then starts from {{ $draft->name }}.</p>
            <p>This restores the book title, chapter order, writing and summaries. World records stay as they are.</p>
            <dl class="restore-summary"><dt>Title</dt><dd>{{ $draft->manuscript_title }}</dd><dt>Chapters</dt><dd>{{ $draft->chapters->count() }}</dd><dt>Saved</dt><dd>{{ $draft->created_at->asDateTime() }}</dd></dl>
            @error('finishForm.name')<p class="studio-alert" role="alert">{{ $message }}</p>
            @enderror
            <div class="studio-form-actions"><flux:button href="{{ route('studio.manuscript', $manuscript) }}">Keep current writing</flux:button><flux:button type="submit" variant="primary" icon="arrow-path" wire:loading.attr="disabled">Save current writing & restore</flux:button></div>
        </form>
    </main>
</div>
