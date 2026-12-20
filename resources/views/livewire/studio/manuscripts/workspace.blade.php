{{-- Preserve Alpine’s live buffer when save responses update the server-rendered initial chapter. --}}
<div wire:ignore.self x-data="manuscriptEditor(@js($initialChapter))" x-init="if (new URL(location).searchParams.has('save')) { const url = new URL(location); url.searchParams.delete('save'); history.replaceState(null, '', url); }" @studio-reference-updated.window="manuscriptRevision = $event.detail.revision; worldCatalogue = $event.detail.catalogue; updatePreview()" x-on:studio-draft-finished.window="load($event.detail.chapter)" @resize.window="selectionTools = false" @scroll.window="selectionTools = false" @keydown.escape.window="selectionTools = false" @pointerdown.window="if (!$event.target.closest('[data-selection-tools]') && $event.target !== $refs.writing) selectionTools = false">
    <div data-selection-tools class="writing-selection-tools" x-show="selectionTools" x-cloak
        :style="{ left: selectionX + 'px', top: selectionY + 'px' }"
        role="group" aria-label="Selected text actions" @pointerdown.prevent>
        @if($canBrowseWorld)<button type="button" @click="referenceBrowser(true)" :disabled="!selection || Array.from(selection).length > 2000"><flux:icon.link variant="micro" /> Link to world</button>@endif
        <button type="button" @click="openAssist()" :disabled="!selection || selection.length > 1000" title="Writing assistance (Alt + Enter)"><flux:icon.language variant="micro" /> Assist</button>
        @can('update', $manuscript)<button type="button" @mousedown.prevent @click="editorial(@js(route('studio.manuscript.editorial', $manuscript)), true)" :disabled="!canWrite || !chapterId" title="Edit selection" aria-label="Edit selection"><flux:icon.document-magnifying-glass variant="micro" /><span class="studio-toolbar-label">Edit selection</span></button>@endcan
        <span class="selection-tools-divider" aria-hidden="true"></span>
        <button type="button" @click="wrap('**')" aria-label="Bold selected text" title="Bold"><strong>B</strong></button>
        <button type="button" @click="wrap('*')" aria-label="Italicise selected text" title="Italic"><em>I</em></button>
        <button type="button" @click="selectionTools = false; $refs.writing.focus()" aria-label="Dismiss selected text actions" title="Dismiss (Escape)"><flux:icon.x-mark variant="micro" /></button>
    </div>
    <x-studio.header active="write" :guard="true" :manuscript="$manuscript" />
    <div class="studio-manuscript-bar book-bar">
        <flux:dropdown position="bottom" align="start" class="book-title-menu">
            <button type="button" class="book-title" aria-label="Book menu: {{ $manuscript->title }}"><span>{{ $manuscript->title }}</span><flux:icon.chevron-down variant="micro" /></button>
            <flux:menu>
                @can('update', $manuscript)<flux:menu.item icon="cog-6-tooth" href="{{ route('studio.manuscript.details', $manuscript) }}" x-on:click="guardLink($event)">Book details</flux:menu.item>@endcan
                @can('worlds.view')
                    @if($canBrowseWorld)<flux:menu.item icon="globe-alt" href="{{ route('studio.world', $manuscript->world_id) }}" x-on:click="guardLink($event)">Open world: {{ $manuscript->world->name }}</flux:menu.item>
                    @elseif(!$manuscript->world_id)@can('update', $manuscript)<flux:menu.item icon="link" x-on:click="linkWorld()">Link world</flux:menu.item>@endcan
                    @endif
                @endcan
                <flux:menu.item icon="book-open" href="{{ route('studio.index', ['all' => 1]) }}" x-on:click="guardLink($event)">All books</flux:menu.item>
                @can('create', \App\Models\Manuscript::class)<flux:menu.item icon="plus" href="{{ route('studio.index', ['create' => 1]) }}" x-on:click="guardLink($event)">New book</flux:menu.item>@endcan
                <div class="book-menu-mobile">
                    <flux:menu.separator />
                    <flux:menu.item icon="pencil-square" x-on:click="showTab('write')">Write</flux:menu.item>
                    <flux:menu.item icon="rectangle-stack" x-on:click="showTab('drafts')">Versions ({{ $drafts->count() }})</flux:menu.item>
                    @can('update', $manuscript)<flux:menu.item icon="chat-bubble-left-right" href="{{ route('studio.manuscript.review-access', $manuscript) }}" x-on:click="guardLink($event)">Get feedback</flux:menu.item>@endcan
                    @can('export', $manuscript)<flux:menu.item icon="arrow-down-tray" href="{{ route('studio.compile', $manuscript) }}" x-on:click="guardLink($event)">Export</flux:menu.item>@endcan
                    @can('finish', $manuscript)<flux:menu.item icon="check" x-on:click="finish()" x-bind:disabled="busy || conflict">Save as version {{ $manuscript->working_draft_number }}</flux:menu.item>@endcan
                    <flux:menu.separator />
                    <div class="book-menu-status"><span class="status-dot"></span> Current writing</div>
                </div>
            </flux:menu>
        </flux:dropdown>
        <div class="studio-tabs" aria-label="Book views">
            <button @click="showTab('write')" @class(['active' => $tab === 'write'])>Write</button>
            <button @click="showTab('drafts')" @class(['active' => $tab === 'drafts'])>Versions <span>{{ $drafts->count() }}</span></button>
        </div>
        <div class="book-bar-links">
            @can('update', $manuscript)<a href="{{ route('studio.manuscript.review-access', $manuscript) }}" @click="guardLink($event)"><flux:icon.chat-bubble-left-right variant="micro" /> Get feedback</a>@endcan
            @can('export', $manuscript)<a href="{{ route('studio.compile', $manuscript) }}" @click="guardLink($event)"><flux:icon.arrow-down-tray variant="micro" /> Export</a>@endcan
        </div>
        <div class="studio-working book-bar-status"><span class="status-dot"></span> Current writing</div>
        @can('finish', $manuscript)
            <flux:button size="sm" icon="check" class="book-bar-save" @click="finish()" x-bind:disabled="busy || conflict">Save as version {{ $manuscript->working_draft_number }}</flux:button>
            <flux:button size="sm" variant="primary" icon="arrow-up-tray" class="book-bar-publish" href="{{ route('studio.manuscript.publishing', $manuscript) }}" @click="guardLink($event)">Publish</flux:button>
        @endcan
    </div>
    <div class="studio-alert" x-show="error" x-cloak role="alert"><div><strong x-text="conflict ? 'Your local writing is safe. A newer version needs your attention.' : 'Your writing needs attention.'"></strong><p x-text="error"></p></div><button @click="downloadLocal()">Download local copy</button><button x-show="!conflict" @click="flush()">Retry save</button><button x-show="conflict" @click="compareServer()">Compare server copy</button></div>
    <div class="studio-recovery" x-show="recovery" x-cloak><div><strong>There is writing saved on this device.</strong><p>Compare it with this server version before continuing.</p></div><button @click="showRecovery = true">Compare copies</button><button @click="restoreRecovery()">Use local copy</button><button @click="discardRecovery()">Keep server copy</button></div>
    @error('structure')<p class="studio-alert">{{ $message }}</p>@enderror
    @if($tab === 'write')
        <div class="studio-workspace" :class="{ 'chapters-open': chaptersOpen }">
            <aside id="studio-chapter-list" class="studio-chapters" aria-label="Chapters">
                <div class="chapter-list-heading"><h2>Chapters · {{ $chapters->count() }}</h2><button class="studio-icon-button" title="Add chapter" aria-label="Add chapter" @click="newChapter()" x-bind:disabled="!canWrite"><flux:icon.plus variant="micro" /></button></div>
                @if($archivedChapters)
                    <x-studio.archived-link :archived="true" property="archivedChapters" :listens="false" />
                    <div class="chapter-list">@forelse($archivedChapterRows as $archivedChapter)<div class="chapter-list-row chapter-list-row-archived" wire:key="archived-chapter-{{ $archivedChapter->id }}"><span>{{ $archivedChapter->title }}</span>@can('update', $manuscript)<flux:button size="sm" icon="arrow-uturn-left" @click="archiveChapter({{ $archivedChapter->id }}, false)">Restore</flux:button>@endcan</div>
                    @empty<p>No archived chapters</p>@endforelse</div>
                @else
                    <div class="chapter-list">
                        @foreach($chapters as $chapter)
                            <div class="chapter-list-row" wire:key="chapter-row-{{ $chapter->id }}" :class="{ selected: chapterId === {{ $chapter->id }} }">
                                <button class="chapter-select" @click="switchChapter({{ $chapter->id }})"><span class="chapter-number">{{ $loop->iteration }}</span><span><span class="chapter-name">{{ $chapter->title }}</span>@if($chapter->summary_md)<span class="chapter-description">{{ Str::limit(strip_tags($chapter->summary_md), 75) }}</span>@endif</span></button>
                                <div class="chapter-move">
                                    @can('update', $manuscript)
                                        <flux:dropdown position="bottom" align="end">
                                            <button type="button" aria-label="More actions for {{ $chapter->title }}"><flux:icon.ellipsis-horizontal variant="micro" /></button>
                                            <flux:menu>
                                                <flux:menu.item icon="archive-box" x-on:click="archiveChapter({{ $chapter->id }}, true)">Archive</flux:menu.item>
                                            </flux:menu>
                                        </flux:dropdown>
                                    @endcan
                                    <span class="chapter-reorder"><button aria-label="Move {{ $chapter->title }} up" @disabled($loop->first || auth()->user()->cannot('update', $manuscript)) @click="move({{ $chapter->id }}, 'up')"><flux:icon.chevron-up variant="micro" /></button><button aria-label="Move {{ $chapter->title }} down" @disabled($loop->last || auth()->user()->cannot('update', $manuscript)) @click="move({{ $chapter->id }}, 'down')"><flux:icon.chevron-down variant="micro" /></button></span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <x-studio.archived-link :count="$archivedChapterRows->count()" property="archivedChapters" label="Archived chapters" :listens="false" />
                @endif
            </aside>
            <main id="studio-main" class="studio-writing">
                <div class="writing-toolbar flex-wrap" role="toolbar" aria-label="Writing tools">
                    <button type="button" class="studio-chapters-toggle" @click="chaptersOpen = !chaptersOpen" :aria-expanded="chaptersOpen" aria-controls="studio-chapter-list"><flux:icon.bars-3 variant="micro" /> Chapters</button>
                    <template x-if="canWrite && mode !== 'preview'">
                        <button type="button" class="studio-focus-toggle" aria-label="Focus" title="Focus"
                            :aria-pressed="$store.authorFocus.enabled" @click="$store.authorFocus.toggle()">
                            <flux:icon.arrows-pointing-out variant="micro" />
                            <span class="studio-focus-label" x-text="$store.authorFocus.enabled ? 'Exit focus' : 'Focus'"></span>
                        </button>
                    </template>
                    <div class="writing-format" aria-label="Formatting">
                        <button type="button" x-bind:disabled="!canWrite || mode === 'preview'" @mousedown.prevent @click="wrap('**')" title="Bold (Ctrl or Cmd B)" aria-label="Bold"><strong>B</strong></button>
                        <button type="button" x-bind:disabled="!canWrite || mode === 'preview'" @mousedown.prevent @click="wrap('*')" title="Italic (Ctrl or Cmd I)" aria-label="Italic"><em>I</em></button>
                        <button type="button" x-bind:disabled="!canWrite || mode === 'preview'" @mousedown.prevent @click="prefix('## ')" title="Heading" aria-label="Heading">H2</button>
                        <button type="button" x-bind:disabled="!canWrite || mode === 'preview'" @mousedown.prevent @click="prefix('> ')" title="Note or quotation" aria-label="Note"><flux:icon.chat-bubble-bottom-center-text variant="micro" /></button>
                        <button type="button" x-bind:disabled="!canWrite || mode === 'preview'" @mousedown.prevent @click="prefix('- ')" title="List" aria-label="List"><flux:icon.list-bullet variant="micro" /></button>
                    </div>
                    <span class="writing-save" role="status"><span x-text="status"></span><button type="button" class="writing-retry" x-show="error && !conflict" x-cloak @click="flush()">· Retry</button></span>
                    <div class="writing-tools-right">
                        @if($canBrowseWorld)<button type="button" @click="referenceBrowser()" aria-label="Encyclopedia"><flux:icon.book-open variant="micro" /><span class="studio-toolbar-label">Encyclopedia</span></button>@endif
                        <button type="button" class="writing-assist" @mousedown.prevent @click="openAssist()" :disabled="!selection || !canWrite" title="Writing assistance (Alt + Enter)" aria-label="Assist"><flux:icon.language variant="micro" /><span class="studio-toolbar-label">Assist</span></button>
                        @can('update', $manuscript)<button type="button" @mousedown.prevent @click="editorial(@js(route('studio.manuscript.editorial', $manuscript)), false)" :disabled="!canWrite || !chapterId" title="Editorial pass" aria-label="Editorial pass"><flux:icon.document-magnifying-glass variant="micro" /><span class="studio-toolbar-label">Editorial pass</span></button>@endcan
                        <flux:dropdown position="bottom" align="end">
                            <button type="button" class="writing-view" aria-label="View"><flux:icon.eye variant="micro" /><span class="studio-toolbar-label" x-text="({ write: 'Edit', preview: 'Preview', split: 'Side by side' })[mode]"></span><flux:icon.chevron-down variant="micro" /></button>
                            <flux:menu>
                                <flux:menu.item x-on:click="setMode('write')" x-bind:aria-checked="mode === 'write'" role="menuitemradio" icon="pencil">Edit</flux:menu.item>
                                <flux:menu.item x-on:click="setMode('preview')" x-bind:aria-checked="mode === 'preview'" role="menuitemradio" icon="eye">Preview</flux:menu.item>
                                <flux:menu.item x-on:click="setMode('split')" x-bind:aria-checked="mode === 'split'" role="menuitemradio" icon="view-columns">Side by side</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                </div>
                <div wire:key="chapter-surface-{{ $chapterId ?? 'none' }}-world-{{ $manuscript->world_id ?? 'none' }}">
                @if($chapterId)
                    <div class="writing-document" wire:ignore>
                        <div class="writing-document-heading"><span class="studio-eyebrow">Chapter <span x-text="chapterNumber"></span></span><label for="chapter-title" class="sr-only">Chapter title</label><input id="chapter-title" class="writing-title" x-bind:readonly="!canWrite || !!recovery || conflict" x-model="title" @input="changed()" maxlength="255" aria-label="Chapter title" /></div>
                        <div class="markdown-panes" :class="{ split: mode === 'split' }">
                            <textarea x-ref="writing" x-bind:readonly="!canWrite || !!recovery || conflict" x-model="content" @input="changed()" @select="captureSelection()" @keyup="if ($event.key !== 'Escape') captureSelection()" @pointerup="captureSelection()" @scroll="selectionTools = false" @keydown="shortcut($event)" x-show="mode !== 'preview'" class="markdown-input" aria-label="Chapter Markdown" spellcheck="true"></textarea>
                            <article class="markdown-preview studio-prose" x-show="mode !== 'write'" x-html="previewHtml" @click="inspectPreviewReference($event)" aria-label="Rendered Markdown preview"></article>
                        </div>
                        <details class="chapter-summary"><summary>Chapter summary <span>Optional · private</span></summary><textarea x-bind:readonly="!canWrite || !!recovery || conflict" x-model="summary" @input="changed()" aria-label="Private chapter summary" maxlength="50000"></textarea></details>
                        <div class="writing-document-footer"><span><span x-text="wordCount()"></span> words</span><span>Markdown · Current writing</span></div>
                    </div>
                
@else

                    <x-studio.empty-state icon="document-text" title="No chapters">Chapters hold your writing in Markdown. Add one to begin.<x-slot:action><flux:button variant="primary" @click="newChapter()" x-bind:disabled="!canWrite" icon="plus">Add a chapter</flux:button></x-slot:action></x-studio.empty-state>
                
@endif

                </div>
            </main>
        </div>
    
@else

        <main id="studio-main" class="drafts-page">
            <div class="drafts-heading"><div><h1>Versions</h1></div></div>
            <div class="active-draft-row"><div class="draft-symbol"><flux:icon.pencil-square /></div><div><h2>Current writing</h2><p>{{ $chapters->count() }} {{ Str::plural('chapter', $chapters->count()) }}</p></div><flux:button variant="primary" icon="arrow-right" @click="showTab('write')">Continue writing</flux:button></div>
            <h2 class="finished-heading">Saved versions <span>{{ $drafts->count() }}</span></h2>
            @forelse($drafts as $draft)
                <div class="finished-draft-row" wire:key="draft-{{ $draft->id }}">
                    <flux:icon.lock-closed class="draft-lock" />
                    <div>
                        <h3>{{ $draft->name }}@if($loop->first) <span class="version-marker">Latest</span>@endif @if($draft->id === $publishedDraftId)<span class="version-marker version-marker-live">Published</span>@endif</h3>
                        <p>Version {{ $draft->number }} · {{ $draft->chapters_count }} {{ Str::plural('chapter', $draft->chapters_count) }} · {{ $draft->created_at->asDateTime() }} · {{ $draft->creator?->name ?? 'Author' }}</p>
                        @if($draft->note)<p class="draft-note">{{ $draft->note }}</p>@endif
                    </div>
                    <div class="draft-row-actions">
                        @can('finish', $manuscript)<flux:button size="sm" variant="primary" icon="arrow-up-tray" href="{{ route('studio.manuscript.publishing', ['manuscript' => $manuscript, 'draft' => $draft->id]) }}" @click="guardLink($event)">Publish this version</flux:button>@endcan
                        <flux:button size="sm" wire:click="readDraft({{ $draft->id }})" icon="document-magnifying-glass">Compare with current</flux:button>
                        @can('export', $manuscript)<flux:button size="sm" href="{{ route('studio.draft.export', [$manuscript, $draft->id]) }}" icon="arrow-down-tray">Download</flux:button>@endcan
                        @php($canRestore = auth()->user()->can('restoreDraft', $manuscript))
                        @php($canUndo = auth()->user()->can('undoFinish', $manuscript) && $manuscript->canUndoFinish($draft))
                        @if($canRestore || $canUndo)
                            <flux:dropdown position="bottom" align="end">
                                <flux:button size="sm" icon="ellipsis-horizontal" aria-label="More actions for {{ $draft->name }}" />
                                <flux:menu>
                                    @if($canRestore)<flux:menu.item icon="arrow-path" href="{{ route('studio.draft.restore', [$manuscript, $draft->id]) }}" x-on:click="guardLink($event)">Restore</flux:menu.item>@endif
                                    @if($canUndo)<flux:menu.item icon="arrow-uturn-left" x-on:click="undoFinish({{ $draft->id }})" x-bind:disabled="busy || undoing || dirty || conflict || !!recovery">Undo save</flux:menu.item>@endif
                                </flux:menu>
                            </flux:dropdown>
                        @endif
                    </div>
                </div>
            @empty
                <p class="studio-empty-inline">No saved versions yet. Save as version {{ $manuscript->working_draft_number }} to keep a copy of this writing and carry on in version {{ $manuscript->working_draft_number + 1 }}.</p>
            @endforelse
        </main>
    
@endif

    <flux:modal wire:model="linkingWorld" class="md:w-[32rem]" :dismissible="false" :closable="false">
        <form wire:submit="attachWorld" class="studio-form">
            <flux:heading size="lg">Link a world</flux:heading>
            <flux:select label="World" wire:model="attachWorldForm.world_id"><flux:select.option value="0">Choose world</flux:select.option>@foreach($availableWorlds as $availableWorld)<flux:select.option value="{{ $availableWorld->id }}">{{ $availableWorld->name }}</flux:select.option>
@endforeach
</flux:select>
            @error('linkForm.manuscript_id')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
            @if($availableWorlds->isEmpty())<a href="{{ route('studio.worlds') }}" @click="guardLink($event)">Create a world</a>
@endif

            <div class="studio-form-actions"><flux:button wire:click="$set('linkingWorld', false)">Cancel</flux:button><flux:button type="submit" variant="primary" icon="link">Link world</flux:button></div>
        </form>
    </flux:modal>
    <flux:modal wire:model="referencesOpen" class="studio-reference-modal" :dismissible="!$creatingReference" :closable="!$creatingReference">
        <flux:heading size="lg">World encyclopedia</flux:heading>
        <p role="status" class="development-notice">{{ $referenceNotice }}</p>
        @if($referenceForm->wording)<p class="reference-selection">Selected: <strong>{{ $referenceForm->wording }}</strong></p>
@endif

        @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
        @error('referenceForm.wording')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
        @if($creatingReference)
            <form wire:submit="createReferenceEntry" class="studio-form">
                <flux:input label="Name" wire:model="entryForm.name" />
                <flux:checkbox label="Character" wire:model.live="entryForm.character" />
                @if(!$entryForm->character)<flux:select label="Type" wire:model="entryForm.type_id"><flux:select.option value="0">Choose type</flux:select.option>@foreach($referenceTypes as $type)<flux:select.option value="{{ $type->id }}">{{ $type->name }}</flux:select.option>
@endforeach
</flux:select>
@endif

                <flux:textarea label="Notes · Markdown" wire:model="entryForm.notes_md" rows="4" />
                <div class="studio-form-actions"><flux:button wire:click="$set('creatingReference', false)">Cancel</flux:button><flux:button type="submit" variant="primary">Create and link</flux:button></div>
            </form>
        
@else

            <flux:input label="Search names and aliases" wire:model.live.debounce.250ms="referenceSearch" icon="magnifying-glass" />
            @if($referenceForm->wording)@can('update', $manuscript->world)<flux:button icon="plus" wire:click="beginReferenceEntry">Create from selection</flux:button>
@endcan
 
@endif

            <div @class(['reference-browser', 'has-reading' => $inspectedTarget])>
                <div class="reference-results">@forelse($referenceMatches as $match)<div class="reference-result" wire:key="reference-{{ $match['key'] }}"><button wire:click="inspectReference('{{ $match['key'] }}')"><strong>{{ $match['name'] }}</strong><span>{{ $match['type'] }}</span></button>@if($referenceForm->wording)@can('update', $manuscript)<flux:button size="sm" icon="link" wire:click="linkReference('{{ $match['key'] }}')">Link</flux:button>@can('update', $manuscript->world)<flux:button size="sm" wire:click="linkReference('{{ $match['key'] }}', true)">Add as alias</flux:button>
@endcan
 
@endcan
 
@endif
</div>
@empty
<p>No matching entries</p>@endforelse</div>
                @if($inspectedTarget)<article class="reference-reading"><h2>{{ $inspectedTarget->name }}</h2>@if($inspectedTarget->trashed())<p class="studio-alert">Archived</p>
@endif
<div class="world-aliases">@foreach($inspectedTarget->aliases as $alias)<span>{{ $alias }}</span>
@endforeach
</div><x-studio.markdown :text="$inspectedTarget->notes_md ?? ''" /></article>
@endif

            </div>
            @if($chapterReferenceCount)<details class="reference-links"><summary>Links in this chapter ({{ $chapterReferenceCount }})</summary><flux:select label="Show links" wire:model.live.boolean="archivedReferences"><flux:select.option value="false">Active</flux:select.option><flux:select.option value="true">Archived</flux:select.option></flux:select>@foreach($chapterReferences as $reference)<div class="reference-result"><button wire:click="inspectReference('{{ $reference->target_kind }}:{{ $reference->target_id }}')">{{ $reference->wording }} → {{ $reference->target_name }}</button><span>{{ $referenceChapter && $reference->isResolved($referenceChapter->content_md) ? 'Linked' : 'Needs review — passage changed' }}</span>@can('update', $manuscript)<flux:button size="sm" :icon="$reference->trashed() ? 'arrow-uturn-left' : 'archive-box'" wire:click="archiveReference({{ $reference->id }}, {{ $reference->trashed() ? 'false' : 'true' }})">{{ $reference->trashed() ? 'Restore' : 'Archive link' }}</flux:button>
@endcan
</div>
@endforeach
</details>
@endif

        
@endif

    </flux:modal>
    <flux:modal wire:model="readingDraft" class="studio-draft-modal">
            @if($selectedDraft)
                <section class="draft-reading" aria-label="Version comparison">
                    @if($selectedDraft->world_context)<details class="world-draft-context"><summary>World context · {{ $selectedDraft->world_context['world_name'] }}</summary>@if(isset($selectedDraft->world_context['development']))<x-studio.world-development-snapshot :snapshot="$selectedDraft->world_context['development']" :manuscript="$manuscript" :draft="$selectedDraft" />
@endif
@foreach($selectedDraft->world_context['systems'] as $capturedSystem)<p><a href="{{ route('studio.world.magic', ['world' => $selectedDraft->world_context['world_id'], 'system' => $capturedSystem['system_id'], 'version' => $capturedSystem['version_id']]) }}">{{ $capturedSystem['name'] }} · Version {{ $capturedSystem['revision'] }}</a></p>@foreach($capturedSystem['variations'] as $capturedVariation)<div class="world-variation"><h4>{{ $capturedVariation['source_rule']['title'] }} · {{ $capturedVariation['mode']['name'] }}</h4><x-studio.markdown :text="$capturedVariation['text_md']" /><x-studio.markdown :text="$capturedVariation['reason_md']" /></div>
@endforeach
 
@endforeach
</details>
@endif
<div class="draft-reading-heading"><div><flux:heading size="lg">{{ $selectedDraft->name }} compared with current writing</flux:heading></div><flux:icon.lock-closed /></div>
                    @foreach($selectedDraft->chapters as $snapshot)
                        @php($current = $currentChapters->get($snapshot->source_chapter_id))
                        <details class="draft-chapter-compare" @if($loop->first) open 
@endif
><summary>{{ $snapshot->title }} <span>{{ ! $current ? 'Not in the current writing' : (($current->content_md === $snapshot->content_md && $current->summary_md === $snapshot->summary_md && $current->title === $snapshot->title && $current->position === $snapshot->position) ? 'Unchanged' : 'Changed') }}</span></summary>
                            <div class="draft-compare-columns"><article><h4>{{ $selectedDraft->name }} · Saved</h4><div class="studio-prose">{!! Str::markdown($snapshot->content_md, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>@if($snapshot->summary_md)<p class="compare-summary"><strong>Summary</strong><br>{{ $snapshot->summary_md }}</p>
@endif
</article><article><h4>Current writing</h4>@if($current)<div class="studio-prose">{!! Str::markdown($current->content_md, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>@if($current->summary_md)<p class="compare-summary"><strong>Summary</strong><br>{{ $current->summary_md }}</p>
@endif
 
@else
 <p>This chapter is no longer in the current writing.</p>
@endif
</article></div>
                        </details>
                    
@endforeach

                    @foreach($currentChapters->except($selectedDraft->chapters->pluck('source_chapter_id')->all()) as $added)<p class="studio-notice">Added in the current draft: {{ $added->title }}</p>
@endforeach

                </section>
            
@endif

    </flux:modal>
    <flux:modal wire:model="finishing" class="md:w-[32rem]">
        <form wire:submit="finishDraft" class="studio-form">
            <div><flux:heading size="lg">Save as version {{ $finishForm->draft_number }} and keep writing in version {{ $finishForm->draft_number + 1 }}</flux:heading><flux:text>Keeps a copy of every chapter and summary saved to the server, as a version you can restore or publish. Version {{ $finishForm->draft_number + 1 }} starts with the same writing. Nothing is published.</flux:text></div>
            <flux:input label="Version name" wire:model="finishForm.name" maxlength="160" />
            <flux:textarea label="Version note" badge="Optional" wire:model="finishForm.note" rows="3" />
            <div class="studio-form-actions"><flux:button wire:click="$set('finishing', false)">Keep writing</flux:button><flux:button type="submit" variant="primary" icon="lock-closed">Save version</flux:button></div>
        </form>
    </flux:modal>
    <div class="studio-assist" x-show="assistOpen" x-trap.inert.noscroll="assistOpen" x-cloak role="dialog" aria-modal="true" aria-label="Writing assistance" @keydown.escape.window="assistOpen = false">
        <div class="assist-backdrop" @click="assistOpen = false"></div><section class="assist-drawer"><div class="assist-heading"><div><h2>Writing assistance</h2></div><button class="studio-icon-button" @click="assistOpen = false" aria-label="Close assistance"><flux:icon.x-mark /></button></div><p class="assist-selection" x-text="selection"></p><div class="assist-modes"><button @click="lookup('grammar')">Grammar</button><button @click="lookup('synonyms')">Thesaurus</button><button @click="lookup('spelling')">Spelling</button><button @click="lookup('definitions')">Dictionary</button></div><p class="studio-muted" x-text="assistStatus" role="status"></p><template x-for="suggestion in suggestions" :key="suggestion.id"><div class="assist-result"><span class="assist-result-type" x-show="suggestion.type" x-text="({ synonym: 'Synonym', antonym: 'Antonym', related: 'Related word', spelling: 'Spelling' })[suggestion.type] || suggestion.partOfSpeech || ''"></span><template x-if="suggestion.label"><div class="assist-replacements"><button type="button" @click="replaceWord(suggestion)" x-text="suggestion.label"></button></div></template><p x-show="!suggestion.label" x-text="suggestion.message ? [suggestion.category, suggestion.original].filter(Boolean).join(' · ') : suggestion.definition || suggestion.label"></p><template x-if="suggestion.replacements"><div class="assist-replacements"><template x-for="replacement in suggestion.replacements" :key="replacement.id"><button @click="replaceSuggestion(suggestion, replacement.replacement)" x-text="replacement.label === ' ' ? 'Use one space' : replacement.label"></button></template></div></template></div></template></section>
    </div>
    <div class="studio-local-compare" x-show="showRecovery" x-trap.inert.noscroll="showRecovery" @keydown.escape.window="showRecovery = false" x-cloak role="dialog" aria-modal="true" aria-label="Compare local and server writing"><div class="assist-backdrop" @click="showRecovery = false"></div><section><div class="assist-heading"><h2>Compare copies</h2><button @click="showRecovery = false" aria-label="Close comparison"><flux:icon.x-mark /></button></div><p>Both copies remain available. Download local writing before reloading if you need to combine them.</p><div class="draft-compare-columns"><article><h3>Local writing</h3><pre x-text="recovery?.content_md ?? content"></pre></article><article><h3>Server writing</h3><pre x-text="serverText"></pre></article></div><div class="studio-form-actions"><button @click="downloadLocal()">Download local copy</button><button @click="showRecovery = false">Back to writing</button></div></section></div>
</div>
