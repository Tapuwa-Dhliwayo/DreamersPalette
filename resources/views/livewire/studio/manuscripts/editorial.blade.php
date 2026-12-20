<div>
    <x-studio.header active="write">
        <x-slot:context><a href="{{ route('studio.manuscript', $manuscript) }}">← {{ $manuscript->title }}</a></x-slot:context>
    </x-studio.header>
    <main id="studio-main" class="mx-auto min-h-0 w-full max-w-screen-2xl flex-1 overflow-y-auto bg-white/90 dark:bg-zinc-950 space-y-5 px-4 py-5 sm:px-8">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="studio-page-title">Editorial pass</h1>
            <div class="flex flex-wrap gap-2">
                @unless($configure)
                    <flux:button size="sm" icon="adjustments-horizontal" wire:click="$set('configure', true)">Settings</flux:button>
                @endunless
                <flux:button size="sm" icon="pencil" href="{{ route('studio.manuscript', ['manuscript'=>$manuscript,'chapter'=>$chapters->firstWhere('id',$pass?->chapter_id ?? $chapter)?->id]) }}">Return to writing</flux:button>
            </div>
        </div>
        @if($errors->any())<div class="studio-alert" role="alert">{{ $errors->first() }}</div>@endif
        @if($notice)<p role="status" class="text-sm font-medium">{{ $notice }}</p>@endif
        @if($configure)
            <form wire:submit="run" class="mx-auto max-w-5xl space-y-5">
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:select label="Chapter" wire:change="chooseChapter($event.target.value)">
                        @foreach($chapters as $entry)
                            <option value="{{ $entry->id }}" @selected($entry->id===$chapter)>{{ $loop->iteration }}. {{ $entry->title }} {{ $entry->editorial_settings?' · custom settings':'' }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model.live="form.scope" label="Check">
                        @if($selection)<option value="selection">Selected text ({{ $selection['length'] }} characters)</option>@endif
                        <option value="chapter">Current chapter</option>
                        <option value="selected">Selected chapters</option>
                        <option value="all">Entire working draft</option>
                    </flux:select>
                </div>
                @if($form->scope==='selected')
                    <div class="grid max-h-60 gap-3 overflow-auto sm:grid-cols-2">
                        @foreach($chapters as $entry)
                            <flux:checkbox wire:model="form.chapters" value="{{ $entry->id }}" label="{{ $loop->iteration }}. {{ $entry->title }} · {{ $entry->word_count }} words" />
                        @endforeach
                    </div>
                @endif
                @if(in_array($form->scope,['selected','all']))
                    <flux:checkbox wire:model="form.overrides" label="Use saved chapter overrides where available" />
                @endif
                <flux:separator />
                <flux:heading>Narrative targets</flux:heading>
                <flux:text>Choose which issues to flag. You write any changes to the wording. Only verified spelling, spacing and punctuation fixes can be applied, and only after you approve them.</flux:text>
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach($form::OPTIONS as $field=>$options)
                        <flux:select wire:model="form.{{ $field }}" label="{{ ucfirst($field) }}">
                            @foreach($options as $option)<option value="{{ $option }}">{{ ucfirst($option) }}</option>@endforeach
                        </flux:select>
                    @endforeach
                </div>
                <flux:input wire:model="form.narrator" label="Narrator or viewpoint character" placeholder="Optional" maxlength="150" />
                <div class="flex flex-wrap gap-2">
                    <flux:button type="button" size="sm" icon="user" wire:click="$set('form.categories', ['person','tense','perspective','pronoun'])">Narration only</flux:button>
                    <flux:button type="button" size="sm" icon="check" wire:click="$set('form.categories', {{ Js::from($form::CATEGORIES) }})">All checks</flux:button>
                </div>
                <fieldset class="grid grid-cols-2 gap-3 md:grid-cols-4">
                    <legend class="mb-3 font-medium">Checks</legend>
                    @foreach($form::CATEGORIES as $category)
                        <flux:checkbox wire:model="form.categories" value="{{ $category }}" label="{{ $category==='agreement'?'Subject–verb agreement':ucfirst($category) }}" />
                    @endforeach
                </fieldset>
                <div class="flex flex-wrap gap-5">
                    <flux:checkbox wire:model="form.preserve_dialogue" label="Preserve dialogue" />
                    <flux:checkbox wire:model="form.preserve_fragments" label="Preserve intentional fragments" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:button type="button" size="sm" icon="bookmark" wire:click="saveSettings(false)">Save manuscript defaults</flux:button>
                    <flux:button type="button" size="sm" icon="bookmark" wire:click="saveSettings(true)">Save chapter override</flux:button>
                    @if($chapters->firstWhere('id',$chapter)?->editorial_settings)
                        <flux:button type="button" size="sm" icon="arrow-uturn-left" wire:click="resetOverride">Use defaults</flux:button>
                    @endif
                </div>
                <flux:separator />
                <flux:select label="Analyse with" wire:model.live="form.provider">
                    <option value="mcp">Connected assistant (MCP)</option>
                    @foreach($connections as $connection)
                        <option value="{{ $connection->id }}">{{ $connection->name }} · {{ $connection->model }}</option>
                    @endforeach
                </flux:select>
                @if($form->provider==='mcp')
                    <flux:text>Start here, then ask your connected assistant to process the waiting pass. @can('account.external-access')<flux:link href="{{ route('account.connections') }}">Manage manuscript sharing</flux:link>@endcan</flux:text>
                @else
                    <flux:text>Writing and nearby context will go to this API account. Each section uses a request and may incur charges.</flux:text>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <flux:button type="button" href="{{ route('studio.assistant-connections') }}" icon="cog-6-tooth" variant="ghost">AI accounts</flux:button>
                    <flux:button type="submit" variant="primary" icon="document-magnifying-glass">{{ $form->provider==='mcp'?'Prepare assistant pass':'Run editorial pass' }}</flux:button>
                </div>
            </form>
        @endif
        @if($passes->isNotEmpty() && !$configure)
            <section @if(!$opened && $passes->whereIn('status',['queued','running','waiting'])->isNotEmpty()) wire:poll.5s @endif class="divide-y divide-zinc-300/50">
                @foreach($passes as $row)
                    @if($opened) @continue @endif
                    <div wire:key="pass-{{ $row->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div class="min-w-0 space-y-1">
                            <h2 class="font-medium">{{ $row->title }} · {{ ucfirst($row->status) }}</h2>
                            @if(in_array($row->status,['ready','applied','undone']))
                                <flux:text>{{ $row->corrections }} corrections · {{ $row->reviews }} for review · {{ $row->concerns }} concerns · {{ $row->affected }} of {{ $row->paragraphs }} paragraphs affected</flux:text>
                            @else
                                <flux:text>
                                    @if($row->status==='running')
                                        Waiting for {{ $row->model }} · Section {{ $row->completed + 1 }} of {{ $row->total }} · {{ (int) $row->updated_at->diffInSeconds(now(), true) }}s elapsed
                                    @else
                                        {{ $row->completed }} of {{ $row->total }} sections received · {{ $row->model ?? 'MCP' }}
                                    @endif
                                </flux:text>
                                @if($row->status==='waiting')<p class="select-all text-sm">Process DreamersPalette editorial pass {{ $row->id }} for manuscript {{ $manuscript->id }} using prepare_editorial_pass and submit_editorial_pass.</p>@endif
                                @if($row->notice)<p role="alert">{{ $row->notice }}</p>@endif
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if(in_array($row->status,['ready','applied','undone']))<flux:button size="sm" variant="primary" icon="eye" wire:click="preview({{ $row->id }})">Preview</flux:button>@endif
                            @if(in_array($row->status,['queued','running','waiting']))<flux:button size="sm" icon="pause" wire:click="changeStatus({{ $row->id }}, 'stop')">{{ $row->status==='running'?'Pause after section':'Pause' }}</flux:button>@endif
                            @if(in_array($row->status,['paused','failed']))<flux:button size="sm" icon="play" wire:click="changeStatus({{ $row->id }}, 'resume')" wire:confirm="Resume processing? A new provider request may incur charges.">Resume</flux:button>@endif
                            @if($chapters->contains('id',$row->chapter_id))<flux:button size="sm" icon="adjustments-horizontal" wire:click="adjust({{ $row->id }})">Adjust and rerun</flux:button>@endif
                            @unless($row->applied_revision || in_array($row->status,['discarded','applied','undone']))<flux:button size="sm" icon="x-mark" wire:click="changeStatus({{ $row->id }}, 'discard')" wire:confirm="Discard this pass and leave your writing untouched?">Discard</flux:button>@endunless
                        </div>
                    </div>
                @endforeach
            </section>
            @if($preview)
                @include('livewire.studio.manuscripts.editorial-preview')
            @endif
        @endif
        @if($history->isNotEmpty())
            <details class="border-t border-zinc-300/50 py-4" @if($configure) open @endif>
                <summary class="cursor-pointer font-medium">Pass history</summary>
                @foreach($history as $row)
                    <button type="button" class="flex w-full flex-wrap justify-between gap-2 border-b border-zinc-300/40 py-3 text-left text-sm hover:underline" wire:click="preview({{ $row->id }})">
                        <span>{{ $row->title }} · Draft {{ $row->draft_number }} · {{ $row->model ?? 'MCP' }}</span>
                        <span>{{ ucfirst($row->status) }} · {{ $row->created_at->asDateTime() }}</span>
                    </button>
                @endforeach
                @if($history->count()===$historyLimit)<flux:button size="sm" icon="chevron-down" wire:click="moreHistory">Older passes</flux:button>@endif
            </details>
        @endif
    </main>
</div>
