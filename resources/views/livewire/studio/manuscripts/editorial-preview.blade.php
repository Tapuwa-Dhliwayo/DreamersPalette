@php
    $settings = $preview['settings'];
    $configuration = [
        'Narrative person' => $settings['person'] ?? null,
        'Tense' => $settings['tense'] ?? null,
        'Perspective' => $settings['perspective'] ?? null,
        'Narrator' => $settings['narrator'] ?? null,
        'English' => $settings['english'] ?? null,
    ];
    $warnings = array_values(array_filter([
        $pass->rejected ? $pass->rejected.' returned '.str('paragraph')->plural($pass->rejected).' had no usable edits' : null,
        $preview['blocked'] ? count($preview['blocked']).' '.str('suggestion')->plural(count($preview['blocked'])).' locked because the line changed; rerun on the latest text' : null,
        $preview['status'] === 'stale' && $newerWriting === null ? 'The chapter has changed, so this review is read-only' : null,
        $newerWriting !== null ? 'Newer writing is protected' : null,
    ]));
    $canDiscard = ! $pass->applied_revision && ! in_array($pass->status, ['discarded', 'applied', 'undone'], true);
    $sheetButton = 'max-sm:min-h-11 max-sm:flex-1';
@endphp
<section
    wire:key="editorial-preview-{{ $preview['id'] }}-{{ $preview['status'] }}-{{ $preview['review_version'] }}"
    x-data="editorialPreview(@js($preview))"
    x-init="(() => { const url = new URL(window.location.href); url.searchParams.set('pass', @js($preview['id'])); history.replaceState(history.state, '', url) })()"
    x-on:keydown.window="onKey($event)"
    class="min-w-0 space-y-3"
    aria-label="Chapter editorial review"
>
    <header class="space-y-2">
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
            <div class="min-w-0">
                <h2 class="flex flex-wrap items-center gap-2 font-medium">
                    <span class="truncate">{{ $pass->title }}</span>
                    @if ($preview['status'] !== 'ready')
                        <flux:badge size="sm" color="{{ $preview['status'] === 'applied' ? 'green' : 'zinc' }}">{{ ucfirst($preview['status']) }}</flux:badge>
                    @endif
                </h2>
                <p class="text-sm tabular-nums text-zinc-600 dark:text-zinc-300" x-text="summary" aria-live="polite"></p>
            </div>
            <flux:dropdown position="bottom" align="end">
                <flux:button size="sm" type="button" icon="ellipsis-horizontal" aria-label="Pass actions">Pass</flux:button>
                <flux:menu>
                    @if ($chapters->contains('id', $pass->chapter_id))
                        <flux:menu.item icon="adjustments-horizontal" wire:click="adjust({{ $pass->id }})">Adjust and rerun</flux:menu.item>
                    @endif
                    <flux:menu.item icon="cog-6-tooth" x-on:click="configOpen = !configOpen">Pass configuration</flux:menu.item>
                    @if ($passes->count() > 1)
                        <flux:menu.item icon="list-bullet" wire:click="overview">All chapters</flux:menu.item>
                    @endif
                    @if ($canDiscard)
                        <flux:menu.separator />
                        <flux:menu.item icon="x-mark" variant="danger" wire:click="changeStatus({{ $pass->id }}, 'discard')" wire:confirm="Discard this pass and leave your writing untouched?">Discard</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
        <div x-show="ready && progress.decidable" x-cloak class="h-1 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700" role="progressbar" aria-label="Suggestions decided" aria-valuemin="0" aria-valuemax="100" x-bind:aria-valuenow="progress.percent">
            <div class="h-full rounded-full bg-emerald-500 transition-[width] duration-300" x-bind:style="{ width: progress.percent + '%' }"></div>
        </div>
        <dl x-show="configOpen" x-cloak class="grid gap-x-6 gap-y-1 border-l-2 border-zinc-300 pl-3 text-xs text-zinc-600 sm:grid-cols-2 dark:border-zinc-600 dark:text-zinc-300">
            @foreach ($configuration as $label => $value)
                @if (filled($value))
                    <div class="flex items-baseline justify-between gap-2">
                        <dt>{{ $label }}</dt>
                        <dd class="text-right">{{ str($value)->replace(['_', '-'], ' ')->ucfirst() }}</dd>
                    </div>
                @endif
            @endforeach
            <div class="flex items-baseline justify-between gap-2">
                <dt>Preserve dialogue</dt>
                <dd>{{ ($settings['preserve_dialogue'] ?? false) ? 'Yes' : 'No' }}</dd>
            </div>
            <div class="flex items-baseline justify-between gap-2">
                <dt>Preserve fragments</dt>
                <dd>{{ ($settings['preserve_fragments'] ?? false) ? 'Yes' : 'No' }}</dd>
            </div>
            @if (! empty($settings['categories']))
                <div class="sm:col-span-2">
                    <dt class="inline">Categories checked: </dt>
                    <dd class="inline">{{ collect($settings['categories'])->map(fn ($category) => str($category)->replace(['_', '-'], ' ')->ucfirst())->implode(', ') }}</dd>
                </div>
            @endif
        </dl>
        @if ($warnings)
            <div x-show="noticeOpen" class="flex items-start justify-between gap-2 border-l-2 border-amber-500 pl-3 text-sm text-zinc-700 dark:text-zinc-200" role="status">
                <span>{{ implode(' · ', $warnings) }}</span>
                <button type="button" class="shrink-0 rounded-sm p-0.5 text-zinc-500 hover:text-zinc-900 dark:hover:text-white" aria-label="Dismiss notice" x-on:click="noticeOpen = false">
                    <flux:icon.x-mark class="size-4" />
                </button>
            </div>
        @endif
        @if ($newerWriting !== null)
            <details class="border-l-2 border-amber-500 pl-3 text-sm">
                <summary class="cursor-pointer">Compare the source with the current chapter</summary>
                <div class="grid gap-4 py-4 sm:grid-cols-2">
                    <div><flux:heading>Before this pass</flux:heading><p class="whitespace-pre-wrap break-words font-serif">{{ $pass->source }}</p></div>
                    <div><flux:heading>Current chapter</flux:heading><p class="whitespace-pre-wrap break-words font-serif">{{ $newerWriting }}</p></div>
                </div>
            </details>
        @endif
    </header>

    <div x-ref="toolbar" class="sticky -top-5 z-10 -mx-4 flex flex-wrap items-center justify-between gap-x-3 gap-y-2 border-b border-zinc-200 bg-white/95 px-4 pb-2 pt-7 backdrop-blur sm:-mx-8 sm:px-8 dark:border-zinc-700 dark:bg-zinc-950/95">
        <div class="flex flex-wrap items-center gap-2">
            <flux:button.group role="group" aria-label="Reading mode">
                @foreach (['inline' => 'Changes', 'compare' => 'Compare', 'clean' => 'Clean read'] as $mode => $label)
                    <flux:button size="sm" type="button" x-bind:aria-pressed="mode === '{{ $mode }}'" x-on:click="setMode('{{ $mode }}')" class="aria-pressed:bg-zinc-200 aria-pressed:text-zinc-950 dark:aria-pressed:bg-zinc-600 dark:aria-pressed:text-white" x-bind:title="'{{ $mode }}' === 'clean' ? 'The chapter with all suggestions you have not declined' : null">{{ $label }}</flux:button>
                @endforeach
            </flux:button.group>
            <flux:dropdown position="bottom" align="start">
                <flux:button size="sm" type="button" icon="funnel" aria-label="Filter suggestions">
                    Filter
                    <span x-show="filterCount" x-cloak x-text="filterCount" class="ms-1 rounded-full bg-sky-600 px-1.5 text-xs text-white"></span>
                </flux:button>
                <flux:popover class="w-72 space-y-3 p-3">
                    <flux:select size="sm" aria-label="Finding category" x-model="category" x-on:change="active = null">
                        <option value="">All categories</option>
                        <template x-for="entry in categories" :key="entry.name">
                            <option :value="entry.name" x-text="label(entry.name) + ' (' + entry.count + ')'"></option>
                        </template>
                    </flux:select>
                    <div x-show="patterns.length" x-cloak>
                        <flux:select size="sm" aria-label="Repeated pattern" x-model="pattern" x-on:change="active = null">
                            <option value="">All repeated patterns</option>
                            <template x-for="row in patterns" :key="row.key">
                                <option :value="row.key" x-text="row.label + ' (' + row.count + ')'"></option>
                            </template>
                        </flux:select>
                    </div>
                    <label class="flex items-center gap-2 text-sm" x-show="ready">
                        <input type="checkbox" x-model="undecidedOnly" class="size-4 rounded border-zinc-300 accent-sky-600">
                        Undecided only
                    </label>
                </flux:popover>
            </flux:dropdown>
            <flux:button size="sm" type="button" icon="list-bullet" class="xl:hidden" x-on:click="listOpen = true">List</flux:button>
        </div>
        <div class="flex items-center gap-2">
            <span class="text-sm tabular-nums text-zinc-600 dark:text-zinc-300" aria-live="polite" x-text="currentPosition ? currentPosition + ' of ' + visible.length : visible.length + ' shown'"></span>
            <flux:button.group>
                <flux:button size="sm" type="button" icon="chevron-up" aria-label="Previous suggestion" x-on:click="step(-1)" x-bind:disabled="!visible.length" />
                <flux:button size="sm" type="button" icon="chevron-down" aria-label="Next suggestion" x-on:click="step(1)" x-bind:disabled="!visible.length" />
            </flux:button.group>
        </div>
    </div>

    <div class="grid min-w-0 gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]">
        <div class="relative min-w-0 pb-24 pt-2" x-ref="reader" x-on:click="if (! $event.target.closest('[data-finding], [data-card]')) active = null">
            <div x-show="mode === 'compare'" x-cloak class="mx-auto mb-2 grid max-w-5xl grid-cols-2 text-xs font-medium text-zinc-500 max-sm:hidden dark:text-zinc-400">
                <span class="px-5">Original</span>
                <span class="px-5">Revised</span>
            </div>
            <template x-for="passageRow in passages" :key="passageRow.start">
                <article :data-passage="passageRow.start" class="break-words font-serif text-base leading-8 text-zinc-800 sm:text-lg sm:leading-8 dark:text-zinc-100">
                    <template x-if="mode === 'inline'"><div class="mx-auto max-w-3xl px-1 sm:px-4"><template x-for="(segment, index) in segments(passageRow, true)" :key="index"><span><template x-if="!segment.change"><span x-text="segment.text" class="whitespace-pre-wrap"></span></template><template x-if="segment.change"><span
                            role="button" tabindex="0"
                            :data-finding="segment.change.index"
                            :aria-label="ariaLabel(segment.change)"
                            :aria-pressed="active === segment.change.index"
                            :title="state(segment.change) === 'locked' ? 'Locked: this line changed since the pass' : null"
                            @click.stop="inspect(segment.change.index, false)"
                            @keydown.enter.prevent="inspect(segment.change.index, false)"
                            @keydown.space.prevent="inspect(segment.change.index, false)"
                            :class="active === segment.change.index && 'ring-2 ring-sky-500 ring-offset-2 ring-offset-white dark:ring-offset-zinc-950'"
                            class="cursor-pointer rounded-sm box-decoration-clone outline-none focus-visible:ring-2 focus-visible:ring-sky-500"
                        ><template x-if="state(segment.change) === 'undecided'"><span><del x-show="segment.change.original" x-text="isChip(segment.change) ? mark(segment.change.original) : segment.change.original" :class="isChip(segment.change) ? 'inline-block min-w-[1.5ch] rounded-full px-1.5 text-center font-sans text-sm font-semibold' : 'rounded-sm px-0.5'" class="bg-rose-100 text-rose-900 line-through decoration-rose-500 dark:bg-rose-900/50 dark:text-rose-100"></del><ins x-show="segment.change.replacement" x-text="isChip(segment.change) ? mark(segment.change.replacement) : segment.change.replacement" :class="[isChip(segment.change) ? 'inline-block min-w-[1.5ch] rounded-full px-1.5 text-center font-sans text-sm font-semibold' : 'rounded-sm px-0.5', segment.change.original && 'ms-1.5']" class="bg-emerald-100 text-emerald-900 no-underline dark:bg-emerald-900/50 dark:text-emerald-100"></ins></span></template><template x-if="state(segment.change) === 'accepted'"><span><span x-show="segment.change.replacement" x-text="isChip(segment.change) ? mark(segment.change.replacement) : segment.change.replacement" :class="isChip(segment.change) ? 'inline-block min-w-[1.5ch] rounded-full bg-emerald-50 px-1.5 text-center font-sans text-sm font-semibold text-emerald-700 ring-1 ring-emerald-400 dark:bg-emerald-950 dark:text-emerald-300 dark:ring-emerald-700' : 'underline decoration-emerald-500 decoration-2 underline-offset-4'"></span><span x-show="!segment.change.replacement" :class="isChip(segment.change) ? 'inline-block h-4 w-2.5 rounded-full bg-emerald-50 align-middle ring-1 ring-emerald-400 dark:bg-emerald-950 dark:ring-emerald-700' : 'inline-block w-3 border-b-2 border-emerald-500'" aria-hidden="true"></span></span></template><template x-if="state(segment.change) === 'declined'"><span><span x-show="segment.change.original" x-text="segment.change.original" class="underline decoration-dotted decoration-zinc-400 underline-offset-4"></span><span x-show="!segment.change.original" class="inline-block w-2 border-b border-dotted border-zinc-400" aria-hidden="true"></span></span></template><template x-if="state(segment.change) === 'concern'"><span x-text="segment.change.original" class="underline decoration-wavy decoration-amber-500 underline-offset-4"></span></template><template x-if="state(segment.change) === 'applied'"><span><span x-text="segment.change.replacement" class="text-zinc-700 dark:text-zinc-200"></span><flux:icon.check class="ms-0.5 inline size-3.5 align-baseline text-emerald-600/70 dark:text-emerald-400/70" /></span></template><template x-if="state(segment.change) === 'locked'"><span x-text="segment.change.original || '·'" class="cursor-help text-zinc-500 underline decoration-dotted underline-offset-4 dark:text-zinc-400"></span></template></span></template></span></template></div></template>
                    
                    <template x-if="mode === 'compare'">
                        <div class="mx-auto grid max-w-5xl gap-y-3 sm:grid-cols-2 sm:divide-x sm:divide-zinc-200 dark:sm:divide-zinc-700">
                            <div class="px-1 sm:px-5">
                                <span class="font-sans text-xs font-medium text-zinc-500 sm:hidden dark:text-zinc-400">Original</span>
                                <div class="whitespace-pre-wrap" x-text="text(passageRow.start, passageRow.end)"></div>
                            </div>
                            <div class="px-1 sm:px-5">
                                <span class="font-sans text-xs font-medium text-zinc-500 sm:hidden dark:text-zinc-400">Revised</span>
                                <div class="whitespace-pre-wrap" x-text="revised(passageRow)"></div>
                            </div>
                        </div>
                    </template>
                    <template x-if="mode === 'clean'">
                        <div class="mx-auto max-w-3xl whitespace-pre-wrap px-1 sm:px-4" x-text="revised(passageRow)"></div>
                    </template>
                </article>
            </template>
            <div x-show="!passages[0].end" x-cloak class="p-5">
                <flux:text>This chapter has no text.</flux:text>
            </div>

            <div
                x-ref="card" data-card x-show="current" x-cloak role="group" aria-label="Suggestion"
                :style="isSheet ? null : { top: card.top + 'px', left: card.left + 'px' }"
                :class="isSheet ? 'fixed inset-x-2 bottom-16 z-30 mb-[env(safe-area-inset-bottom)] max-h-[60dvh] overflow-y-auto' : 'absolute z-[5] w-[min(23rem,100%)]'"
                class="space-y-2.5 rounded-lg border border-zinc-200 bg-white p-3 font-sans shadow-lg dark:border-zinc-600 dark:bg-zinc-900"
            >
                <template x-if="current">
                    <div class="space-y-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="text-sm font-medium" x-text="label(current.category)"></span>
                                <span class="text-xs text-zinc-500 dark:text-zinc-400" x-text="kindLabel(current.kind)"></span>
                                <span class="rounded px-1.5 text-xs" :class="chipClass(current)" x-text="stateLabel(current)"></span>
                            </div>
                            <button type="button" class="-m-1 shrink-0 rounded-sm p-1 text-zinc-500 hover:text-zinc-900 dark:hover:text-white" aria-label="Close suggestion" x-on:click="active = null"><flux:icon.x-mark class="size-4" /></button>
                        </div>
                        <p class="break-words font-serif text-sm leading-6 text-zinc-700 dark:text-zinc-200">
                            <span class="text-zinc-500 dark:text-zinc-400" x-text="context(current).before"></span><del x-show="current.original" x-text="isChip(current) ? mark(current.original) : current.original" class="rounded-sm bg-rose-100 px-0.5 text-rose-900 line-through dark:bg-rose-900/50 dark:text-rose-100" :class="current.kind === 'concern' && 'bg-amber-100 text-amber-900 no-underline dark:bg-amber-900/40 dark:text-amber-100'"></del><ins x-show="current.kind !== 'concern' && current.replacement" x-text="isChip(current) ? mark(current.replacement) : current.replacement" class="rounded-sm bg-emerald-100 px-0.5 text-emerald-900 no-underline dark:bg-emerald-900/50 dark:text-emerald-100" :class="current.original && 'ms-1.5'"></ins><span class="text-zinc-500 dark:text-zinc-400" x-text="context(current).after"></span>
                        </p>
                        <p x-show="reasons[current.index] || current.reason" class="break-words text-sm text-zinc-600 dark:text-zinc-300" x-text="reasons[current.index] || current.reason"></p>
                        @if($pass->connection_id)
                            <flux:button type="button" size="sm" icon="question-mark-circle" class="{{ $sheetButton }}" x-on:click="explain(current.index)" x-bind:disabled="explaining" x-show="!reasons[current.index]">Explain · paid request</flux:button>
                        @endif
                        <p x-show="state(current) === 'locked'" class="text-sm text-zinc-600 dark:text-zinc-300">This line changed after the pass. Rerun on the latest text to review it.</p>
                        <div class="flex flex-wrap gap-2" x-show="current.kind === 'concern'">
                            <flux:button size="sm" type="button" icon="x-mark" class="{{ $sheetButton }}" x-on:click="active = null">Dismiss</flux:button>
                        </div>
                        <div class="flex flex-wrap gap-2" x-show="ready && eligible(current)">
                            <flux:button size="sm" type="button" icon="check" variant="primary" class="{{ $sheetButton }} bg-emerald-600! text-white! hover:bg-emerald-700!" x-on:click="choose(current, 'accept')" x-bind:disabled="saving">Accept</flux:button>
                            <flux:button size="sm" type="button" icon="x-mark" class="{{ $sheetButton }}" x-on:click="choose(current, 'decline')" x-bind:disabled="saving">Decline</flux:button>
                            <flux:button size="sm" type="button" icon="arrow-uturn-left" variant="ghost" class="{{ $sheetButton }}" x-show="['accepted', 'declined'].includes(state(current))" x-on:click="choose(current, 'clear')" x-bind:disabled="saving">Undo decision</flux:button>
                        </div>
                        <p x-show="ready && eligible(current)" class="text-xs text-zinc-500 max-sm:hidden dark:text-zinc-400">A accept · D decline · U undo · J/K move · Esc close</p>
                    </div>
                </template>
            </div>
        </div>

        <div x-show="listOpen" x-cloak class="fixed inset-0 z-30 bg-zinc-950/40 xl:hidden" x-on:click="listOpen = false"></div>
        <aside
            :class="!listOpen && 'max-xl:hidden'"
            class="flex min-h-0 flex-col bg-white max-xl:fixed max-xl:inset-y-0 max-xl:right-0 max-xl:z-40 max-xl:w-[min(24rem,92vw)] max-xl:border-l max-xl:border-zinc-200 max-xl:shadow-xl xl:sticky xl:top-16 xl:max-h-[calc(100dvh-14rem)] xl:self-start xl:rounded-lg xl:border xl:border-zinc-200 dark:bg-zinc-950 max-xl:dark:border-zinc-700 xl:dark:border-zinc-700"
            aria-label="Suggestion list"
        >
            <div class="flex items-center justify-between gap-2 border-b border-zinc-200 px-3 py-2 dark:border-zinc-700">
                <h3 class="text-sm font-medium">Changes <span class="font-normal tabular-nums text-zinc-500 dark:text-zinc-400" x-text="visible.length"></span></h3>
                <div class="flex items-center gap-1">
                    <flux:dropdown position="bottom" align="end" x-show="ready">
                        <flux:button size="xs" type="button" icon="ellipsis-horizontal" aria-label="Bulk decisions in view">Bulk</flux:button>
                        <flux:menu>
                            <flux:menu.item icon="check" x-on:click="bulk(undecidedInView, 'accept')" x-bind:disabled="saving || !undecidedInView.length">Accept all undecided in view</flux:menu.item>
                            <flux:menu.item icon="x-mark" x-on:click="bulk(undecidedInView, 'decline')" x-bind:disabled="saving || !undecidedInView.length">Decline all undecided in view</flux:menu.item>
                            <flux:menu.item icon="arrow-uturn-left" x-on:click="bulk(decidedInView, 'clear')" x-bind:disabled="saving || !decidedInView.length">Clear decisions in view</flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                    <button type="button" class="rounded-sm p-1 text-zinc-500 hover:text-zinc-900 xl:hidden dark:hover:text-white" aria-label="Close list" x-on:click="listOpen = false"><flux:icon.x-mark class="size-4" /></button>
                </div>
            </div>
            <div x-ref="list" class="min-h-0 flex-1 overflow-y-auto overscroll-contain">
                <template x-for="group in groups" :key="group.passage">
                    <div>
                        <div class="sticky top-0 bg-zinc-50 px-3 py-1 text-xs font-medium text-zinc-500 dark:bg-zinc-900 dark:text-zinc-400" x-text="'¶ ' + group.number"></div>
                        <template x-for="change in group.rows" :key="change.index">
                            <button type="button" :data-row="change.index" x-on:click="pick(change.index)" :aria-current="active === change.index" :class="active === change.index && 'bg-sky-50 dark:bg-sky-950/40'" class="flex w-full items-start justify-between gap-2 border-b border-zinc-100 px-3 py-2 text-start text-sm hover:bg-zinc-50 dark:border-zinc-800 dark:hover:bg-zinc-900">
                                <span class="min-w-0 break-words font-serif leading-6">
                                    <span class="text-zinc-500 dark:text-zinc-400" x-text="context(change, 28).before"></span><del x-show="change.original" x-text="isChip(change) ? mark(change.original) : change.original" :class="change.kind === 'concern' ? 'text-amber-700 underline decoration-wavy dark:text-amber-300' : 'text-rose-700 line-through dark:text-rose-300'"></del><ins x-show="change.kind !== 'concern' && change.replacement" x-text="isChip(change) ? mark(change.replacement) : change.replacement" :class="change.original && 'ms-1'" class="text-emerald-700 no-underline dark:text-emerald-300"></ins><span class="text-zinc-500 dark:text-zinc-400" x-text="context(change, 28).after"></span>
                                </span>
                                <span class="mt-0.5 shrink-0 rounded px-1.5 text-xs" :class="chipClass(change)" x-text="stateLabel(change)"></span>
                            </button>
                        </template>
                    </div>
                </template>
                <p x-show="!visible.length" x-cloak class="p-3 text-sm text-zinc-600 dark:text-zinc-300" x-text="changes.length ? 'No suggestions match these filters.' : 'This pass returned no suggestions.'"></p>
            </div>
        </aside>
    </div>

    @if(in_array($preview['status'],['ready','applied']))
        <div x-ref="bar" class="sticky -bottom-5 z-10 -mx-4 flex flex-wrap items-center justify-between gap-2 border-t border-zinc-200 bg-white/95 px-4 pb-7 pt-2 backdrop-blur sm:-mx-8 sm:px-8 dark:border-zinc-700 dark:bg-zinc-950/95">
            <span class="text-sm text-zinc-600 dark:text-zinc-300" aria-live="polite" x-text="failed ? 'Not saved — reload the review' : saving ? 'Saving…' : ready ? 'All decisions saved' : 'Applied to the working draft'"></span>
            <div class="flex items-center gap-2 max-sm:w-full max-sm:justify-end">
                @if($preview['accepted'])
                    <flux:button size="sm" icon="arrow-uturn-left" type="button" x-on:click="apply($wire, true)" x-bind:disabled="saving || applying || failed">Undo last application</flux:button>
                @endif
                @if($preview['status']==='ready')
                    <flux:button size="sm" variant="primary" icon="check" type="button" x-on:click="apply($wire)" x-bind:disabled="saving || failed || applying || !selected.length" x-bind:class="readyToApply && 'ring-2 ring-emerald-400 ring-offset-2 ring-offset-white dark:ring-offset-zinc-950'">
                        <span x-text="applying ? 'Saving…' : selected.length ? 'Apply ' + selected.length + ' accepted' : 'Accept changes to apply'"></span>
                    </flux:button>
                @endif
            </div>
        </div>
    @endif
</section>
