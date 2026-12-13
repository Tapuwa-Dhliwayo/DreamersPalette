<div>
    <x-studio.header active="write" />
    <main id="studio-main" class="manuscript-library">
        <div class="library-heading"><h1>Books</h1>
            @can('create', \App\Models\Manuscript::class)<div class="studio-heading-actions"><flux:button icon="book-open" wire:click="$set('adopting', true)">Import a book</flux:button><flux:button variant="primary" icon="plus" wire:click="$set('creating', true)">New book</flux:button></div>@endcan
        </div>
        <p class="studio-notice"><flux:icon.lock-closed variant="micro" /> Your writing here is private. Saving a version does not change what readers see.</p>
        <div class="manuscript-shelf">
            @forelse($manuscripts as $manuscript)
                <div class="studio-library-record"><a class="manuscript-book" @if(!$archived) href="{{ route('studio.manuscript', $manuscript) }}" @endif wire:key="manuscript-{{ $manuscript->id }}">
                    <div class="book-spine"><flux:icon.book-open /></div>
                    <div><span class="draft-label">Current writing</span><h2>{{ $manuscript->title }}</h2>
                        @if($manuscript->description)<p>{{ $manuscript->description }}</p>@endif
                        <div class="manuscript-meta">{{ $manuscript->chapters_count }} {{ Str::plural('chapter', $manuscript->chapters_count) }} <span>·</span> {{ $manuscript->drafts_count }} saved {{ Str::plural('version', $manuscript->drafts_count) }} <span>·</span> {{ $manuscript->updated_at->asDate() }}</div>
                    </div>
                    @if(!$archived)<flux:icon.arrow-right class="book-open-arrow" aria-hidden="true" />@endif
                </a>@can($archived ? 'restore' : 'update', $manuscript)<flux:dropdown align="end" class="record-menu"><flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="Actions for {{ $manuscript->title }}" /><flux:menu><flux:menu.item :icon="$archived ? 'arrow-uturn-left' : 'archive-box'" wire:click="archiveRecord({{ $manuscript->id }}, {{ $archived ? 'false' : 'true' }})">{{ $archived ? 'Restore' : 'Archive' }}</flux:menu.item></flux:menu></flux:dropdown>@endcan</div>
            @empty
                <x-studio.empty-state icon="book-open" title="No books">Create a book, add a chapter, and begin in Markdown. Summaries and planning can come later.<x-slot:action>@can('create', \App\Models\Manuscript::class)<flux:button variant="primary" icon="plus" wire:click="$set('creating', true)">New book</flux:button>@endcan</x-slot:action></x-studio.empty-state>
            @endforelse
        </div>
        <x-studio.archived-link :count="$archivedCount" :archived="$archived" />
    </main>
    <flux:modal wire:model="creating" class="md:w-[32rem]">
        <form wire:submit="createManuscript" class="studio-form">
            <div><flux:heading size="lg">A new book</flux:heading></div>
            <flux:input label="Working title" wire:model="form.title" maxlength="255" placeholder="Give your story a name" autofocus />
            <flux:textarea label="Description" badge="Optional" wire:model="form.description" rows="3" />
            <div class="studio-form-actions"><flux:button wire:click="$set('creating', false)">Cancel</flux:button><flux:button type="submit" variant="primary" icon="arrow-right">Start writing</flux:button></div>
        </form>
    </flux:modal>
    <flux:modal wire:model="adopting" class="md:w-[32rem]">
        <form wire:submit="adoptBook" class="studio-form"><h2>Import a book</h2><p>This copies writing into a private book. Public pages and chapter addresses stay unchanged. Further chapter editing then belongs to the studio.</p>
            <flux:select label="Book" wire:model="adoption.book_id"><option value="">Choose a book</option>@foreach($adoptableBooks as $book)<option value="{{ $book->id }}">{{ $book->title }} · {{ $book->chapters_count }} active, {{ $book->archived_chapters_count }} archived chapters</option>
            @endforeach</flux:select><div class="studio-form-actions"><flux:button wire:click="$set('adopting', false)">Cancel</flux:button><flux:button type="submit" variant="primary" icon="arrow-right">Import book</flux:button></div>
        </form>
    </flux:modal>
</div>
