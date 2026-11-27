<div>
    <x-studio.header active="write">
        <x-slot:context><a href="{{ route('studio.manuscript', $manuscript) }}">← {{ $manuscript->title }}</a></x-slot:context>
    </x-studio.header>
    <main id="studio-main" class="manuscript-library release-page">
        <div class="library-heading">
            <h1 class="studio-page-title">Publish</h1>
        </div>
        @if($notice)<p class="studio-notice" role="status">{{ $notice }}</p>@endif
        @if($drafts->isEmpty())
            <x-studio.empty-state icon="document-text" title="No saved versions yet">Publishing uses a saved version, so readers never see writing in progress.<x-slot:action><flux:button variant="primary" icon="check" href="{{ route('studio.manuscript', ['manuscript' => $manuscript, 'save' => 1]) }}">Save as version {{ $manuscript->working_draft_number }}</flux:button></x-slot:action></x-studio.empty-state>
        @else
            <form wire:submit="publish" class="studio-form release-form">
                <section class="release-source">
                    <h2>Version to publish</h2>
                    <flux:select label="Version to publish" wire:model.live="release.draft_id">
                        @foreach($drafts as $draft)<option value="{{ $draft->id }}">{{ $draft->name }} · {{ $draft->created_at->asDate() }}</option>@endforeach
                    </flux:select>
                    @if($source)
                        <div class="release-preview">
                            <h3>{{ $source->manuscript_title }}</h3>
                            <p>{{ $source->chapters->count() }} {{ Str::plural('chapter', $source->chapters->count()) }} will be visible to readers. Private summaries and worldbuilding are excluded.</p>
                            <ol class="release-chapters">
                                @foreach($source->chapters as $chapter)
                                    <li><details><summary>{{ $chapter->title }}</summary><div class="release-prose"><x-studio.markdown :text="$chapter->content_md" /></div></details></li>
                                @endforeach
                            </ol>
                        </div>
                    @endif
                </section>
                <section class="release-confirm">
                    <h2>What readers see</h2>
                    <flux:textarea label="Public synopsis" wire:model="release.public_synopsis" rows="5" />
                    @if($book)
                        <p class="release-destination">Reader address: <span>{{ url('/books/'.$book->slug) }}</span>. Existing chapter addresses are kept.</p>
                    @else
                        <p>A reader book is created when you publish.</p>
                    @endif
                    <flux:checkbox label="I've read this version and want readers to see it." wire:model="release.confirmed" />
                    <flux:error name="release.confirmed" />
                    <flux:error name="release.draft_id" />
                    <div class="studio-form-actions"><flux:button icon="arrow-up-tray" variant="primary" type="submit" wire:loading.attr="disabled" wire:target="publish"><span wire:loading.remove wire:target="publish">Publish to readers</span><span wire:loading wire:target="publish">Publishing…</span></flux:button></div>
                </section>
            </form>
        @endif
        @if($book && ! $book->trashed())
            <section class="release-site" aria-label="Reader site">
                @if($book->cover_image_url)<img class="release-cover-image" src="{{ $book->cover_image_url }}" alt="Cover of {{ $book->title }}">
                @else<span class="release-cover-image release-cover-empty"><flux:icon.photo /></span>@endif
                <div class="release-site-body">
                    <strong>Reader site</strong>
                    <p>
                        @if($book->is_published)Live on the reader site · <a class="release-reader-link" href="{{ url('/books/'.$book->slug) }}">Open reader book ↗</a>@else Offline @endif
                        · {{ $book->cover_image_url ? 'Cover set' : 'No cover yet' }}
                    </p>
                    <div class="release-site-actions">
                        @can('update', $book)<flux:button size="sm" icon="photo" href="/dashboard/books/{{ $book->id }}/edit">Change cover</flux:button>@endcan
                        @if($book->is_published)
                            @can('publish', $book)
                                @if($confirmingOffline)
                                    <p>Readers will no longer be able to open this book. Your writing, versions and publishing history are kept.</p>
                                    <flux:button size="sm" wire:click="$set('confirmingOffline', false)">Keep it online</flux:button>
                                    <flux:button size="sm" variant="danger" icon="eye-slash" wire:click="takeOffline" wire:loading.attr="disabled" wire:target="takeOffline">Take offline</flux:button>
                                @else
                                    <flux:button size="sm" icon="eye-slash" wire:click="$set('confirmingOffline', true)">Take offline</flux:button>
                                @endif
                            @endcan
                        @endif
                    </div>
                </div>
            </section>
        @endif
        <section class="compile-recent release-history">
            <h2>Publishing history</h2>
            @forelse($releases as $published)
                <details><summary>Release {{ $published->number }} · {{ $published->created_at->asDateTime() }}{{ $published->draft_id ? '' : ' · Imported from the old editor' }}</summary>
                    <h3>{{ $published->snapshot['book']['title'] }}</h3>
                    @foreach($published->snapshot['chapters'] as $chapter)
                        <details><summary>{{ $chapter['title'] }}{{ $chapter['is_published'] && !$chapter['deleted_at'] ? '' : ' · Not public' }}</summary><div class="release-prose"><x-studio.markdown :text="$chapter['content_md']" /></div></details>
                    @endforeach
                </details>
            @empty<p>Nothing published yet.</p>@endforelse
        </section>
    </main>
</div>
