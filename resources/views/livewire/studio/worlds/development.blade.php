<div x-data="{ dirty: false, browse: false, moveError: '' }" @input="if ($event.target.closest('form')) dirty = true" @world-saved.window="dirty = false" @alignment-moved.window="moveError = ''" @alignment-move-failed.window="moveError = 'Position was not saved. Please try again.'" @beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = ''; }">
    <x-studio.header active="worlds" :world="$world" />
    <x-studio.world-tools :world="$world" :active="$section" />
    @php
        $titles = ['entries' => 'Encyclopedia', 'people' => 'Characters', 'timeline' => 'Timeline', 'arcs' => 'Story arcs', 'alignments' => 'Alignment charts'];
        $kinds = ['entries' => 'entry', 'people' => 'person', 'timeline' => 'event', 'arcs' => 'arc', 'alignments' => 'alignment'];
        $addLabels = ['entries' => 'New entry', 'people' => 'Add character', 'timeline' => 'Add event', 'arcs' => 'New arc', 'alignments' => 'New chart'];
        $plurals = ['entries' => 'entries', 'people' => 'characters', 'timeline' => 'events', 'arcs' => 'arcs', 'alignments' => 'charts'];
        $emptyIcons = ['entries' => 'book-open', 'people' => 'users', 'timeline' => 'clock', 'arcs' => 'chart-bar', 'alignments' => 'squares-2x2'];
        $emptyText = [
            'entries' => 'Entries record the places, peoples, objects and ideas of this world.',
            'people' => 'Characters record who lives in this world, with their roles, aliases and allegiances.',
            'timeline' => 'Events place what happens in this world in order, dated by a calendar or a free-form label.',
            'arcs' => 'Arcs track how a character or theme changes beat by beat on a measure you choose.',
            'alignments' => 'Alignment charts place characters and concepts on two axes to show where each stands.',
        ];
        $chronologyBands = [];
        if ($section === 'timeline' && $timelineView === 'sequence') {
            foreach ($entries as $event) {
                $caption = $event->calendar?->name;
                if (!$caption && str_contains($event->date_label ?? '', ' — ')) {
                    $caption = Str::before($event->date_label, ' — ');
                }
                $last = array_key_last($chronologyBands);
                if ($last === null || $chronologyBands[$last]['caption'] !== $caption) {
                    $chronologyBands[] = ['caption' => $caption, 'events' => []];
                    $last = array_key_last($chronologyBands);
                }
                $chronologyBands[$last]['events'][] = $event;
            }
        }
    @endphp
    <div @class(['world-development', 'tool-'.$section, 'timeline-lanes-open' => $section === 'timeline' && $timelineView === 'lanes', 'timeline-overview-open' => $section === 'timeline' && $timelineView === 'sequence']) :class="{ 'browse-open': browse }">
        <aside class="world-browser" aria-label="{{ $titles[$section] }}">
            <div class="world-section-heading"><h2>{{ $titles[$section] }}</h2><button class="development-browse-toggle" x-ref="closeBrowse" @click="browse = false; $nextTick(() => $refs.openBrowse.focus())" aria-label="Close browse"><flux:icon.x-mark /></button></div>
            <flux:input wire:model.live.debounce.250ms="search" label="Search" icon="magnifying-glass" />
            @if($section === 'entries')<flux:select label="Type" wire:model.live="typeFilter"><flux:select.option value="0">All types</flux:select.option>@foreach($types as $entryType)<flux:select.option value="{{ $entryType->id }}">{{ $entryType->name }}</flux:select.option>@endforeach</flux:select>@endif
            @if($section === 'people')<flux:select label="Role" wire:model.live="role"><flux:select.option value="">All roles</flux:select.option>@foreach($roles as $listedRole)<flux:select.option :value="$listedRole">{{ $listedRole }}</flux:select.option>@endforeach</flux:select>@endif
            @if($entries->isNotEmpty() || $search !== '' || $typeFilter || $role !== '')@can('update', $world)<flux:button variant="primary" icon="plus" wire:click="edit('{{ $kinds[$section] }}')">{{ $addLabels[$section] }}</flux:button>@endcan @endif
            @if($section === 'timeline')
                <div class="timeline-controls">
                    <flux:select label="Character" wire:model.live.number="character"><flux:select.option value="0">All characters</flux:select.option>@foreach($timelineCharacters as $person)<flux:select.option :value="$person->id">{{ $person->name }}{{ $person->trashed() ? ' · Archived' : '' }}</flux:select.option>@endforeach</flux:select>
                    <flux:select label="View" wire:model.live="timelineView"><flux:select.option value="sequence">Shared timeline</flux:select.option><flux:select.option value="lanes">Character lanes</flux:select.option></flux:select>
                </div>
                @if($timelineView === 'lanes')
                    @include('livewire.studio.worlds.timeline-lanes')
                @endif
            @else
            <div class="development-entries">
                @forelse($entries as $listed)
                    <button wire:key="{{ $section }}-{{ $listed->id }}" wire:click="select({{ $listed->id }})" @click="browse = false" @class(['active' => $selected === $listed->id])>
                        <span>{{ in_array($section, ['people','entries']) ? $listed->name : $listed->title }}</span>
                        @if($section === 'people' && count($listed->roles))<small>{{ implode(' · ', $listed->roles) }}</small>@endif
                        @if($section === 'timeline')<small>{{ $listed->calendarLabel() ?: ($listed->date_label ?: 'Undated') }}</small>@endif
                    </button>
                @empty<p class="world-empty">{{ $search || $role ? 'No matches' : 'No '.$plurals[$section].' yet' }}</p>@endforelse
            </div>
            @endif
                    <x-studio.archived-link :count="$archivedCount" :archived="$archived" />
        </aside>
        <main id="studio-main" class="world-document development-document" :inert="browse">
            <button class="development-browse-toggle" x-ref="openBrowse" @click="browse = true; $nextTick(() => $refs.closeBrowse.focus())"><flux:icon.bars-3 variant="micro" />Browse {{ strtolower($titles[$section]) }}</button>
            <p class="development-notice" role="status">{{ $notice }}</p>
            @if($section === 'timeline' && $timelineView === 'sequence')
                <section class="chronology-overview" aria-label="World chronology">
                    <div class="world-visual-heading"><span>{{ $entries->count() }} {{ Str::plural('event', $entries->count()) }}</span><small>Earlier to later · sequence, not elapsed time</small></div>
                    <div class="chronology-overview-bands">
                        @forelse($chronologyBands as $band)
                            <section class="chronology-band" style="--band-events: {{ min(8, count($band['events'])) }}" wire:key="chronology-band-{{ $band['events'][0]->id }}">
                                @if($band['caption'] && (count($band['events']) > 1 || Str::endsWith(Str::lower($band['caption']), ' epoch')))
                                    <h2>{{ $band['caption'] }}</h2>
                                @endif
                                <ol class="chronology-overview-events">
                                    @foreach($band['events'] as $event)
                                        <li wire:key="chronology-{{ $event->id }}">
                                            <button type="button" wire:click="select({{ $event->id }})" aria-pressed="{{ $selected === $event->id ? 'true' : 'false' }}">
                                                <span class="chronology-overview-mark" aria-hidden="true"></span>
                                                <strong>{{ $event->title }}</strong>
                                                <span>{{ $event->calendarLabel() ?: ($event->date_label ?: 'Undated') }}</span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ol>
                            </section>
                        @empty
                            <p class="world-empty">{{ $search || $character ? 'No matching events' : 'No events yet' }}</p>
                        @endforelse
                    </div>
                </section>
            @endif
            @if($entry)
                <div class="world-entry-heading"><div><h1>{{ in_array($section, ['people','entries']) ? $entry->name : $entry->title }}</h1>@if($section === 'people')<div class="world-aliases">@foreach($entry->roles as $personRole)<span>{{ $personRole }}</span>@endforeach</div>@endif</div>@can('update', $world)<div class="studio-heading-actions">@if($section === 'people' && !$entry->trashed())<flux:button size="sm" icon="language" :href="route('studio.world.sandbox', ['world' => $world, 'nameFor' => $entry->id])">Explore names</flux:button>@endif @if(!$entry->trashed())<flux:button icon="pencil-square" size="sm" wire:click="edit('{{ $kinds[$section] }}', {{ $entry->id }})">Edit</flux:button>@endif<flux:button size="sm" :icon="$entry->trashed() ? 'arrow-uturn-left' : 'archive-box'" wire:click="archiveRecord({{ $entry->id }}, {{ $entry->revision }}, {{ $entry->trashed() ? 'false' : 'true' }})">{{ $entry->trashed() ? 'Restore' : 'Archive' }}</flux:button></div>@endcan</div>
                @if($entry->trashed())<p class="studio-alert">Archived. Existing links and saved book versions are kept.</p>@endif
                @if($section === 'entries')
                    <p class="world-state">{{ $entry->type->name }}</p>
                    @if(count($entry->aliases))<div class="development-fact"><h2>Also known as</h2><p>{{ implode(' · ', $entry->aliases) }}</p></div>@endif
                    <div class="world-record-spread">
                        <article class="world-record-prose"><x-studio.markdown :text="$entry->notes_md ?? ''" /></article>
                        @if($atlas || $subjectConnections->isNotEmpty())
                            <aside class="world-record-context" aria-label="Record context">
                                @if($atlas)
                                    <section class="world-context-location">
                                        @if($atlas->image_path)<img src="{{ route('studio.world.map.image', ['world' => $world, 'map' => $atlas->id]) }}" alt="{{ $atlas->title }} map overview" loading="lazy">@endif
                                        @can('update', $world)
                                            <a href="{{ route('studio.world.map.atlas', ['world' => $world, 'map' => $atlas->id, 'entry' => $entry->id]) }}"><flux:icon.globe-alt variant="micro" /> Open in Atlas</a>
                                        @else
                                            <a href="{{ route('studio.world.maps', ['world' => $world, 'kind' => 'atlas', 'selected' => $atlas->id]) }}" wire:navigate><flux:icon.globe-alt variant="micro" /> View map</a>
                                        @endcan
                                    </section>
                                @endif
                                @if($subjectConnections->isNotEmpty())
                                    <section class="world-context-links">
                                        <h2>Connections <span>{{ $subjectConnections->count() }}</span></h2>
                                        @foreach($subjectConnections->take(5) as $connection)
                                            @php
                                                $linked = $connection->source_key === 'entry:'.$entry->id
                                                    ? [$connection->target_key, $connection->target_name]
                                                    : [$connection->source_key, $connection->source_name];
                                            @endphp
                                            <a href="{{ $worldContext->url($world, $linked[0]) }}" wire:navigate><strong>{{ $linked[1] }}</strong><small>{{ $connection->displayLabel() }}</small></a>
                                        @endforeach
                                        <a href="{{ route('studio.world.thinking', ['world' => $world, 'section' => 'relationships', 'subjectFilter' => 'entry:'.$entry->id]) }}" wire:navigate><flux:icon.share variant="micro" /> Open connection map</a>
                                    </section>
                                @endif
                            </aside>
                        @endif
                    </div>
                @elseif($section === 'people')
                    @if(count($entry->aliases))<div class="development-fact"><h2>Also known as</h2><p>{{ implode(' · ', $entry->aliases) }}</p></div>@endif
                    <div class="world-character-overview">
                        @if($entry->domain)<div><flux:icon.map-pin variant="micro" /><span>Domains & allegiances</span><strong>{{ $entry->domain }}</strong></div>@endif
                        <a href="{{ route('studio.world.thinking', ['world' => $world, 'section' => 'relationships', 'subjectFilter' => 'person:'.$entry->id]) }}" wire:navigate><flux:icon.share variant="micro" /><span>Connections</span><strong>{{ $subjectConnections->count() }}</strong></a>
                        <a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'timeline', 'character' => $entry->id]) }}" wire:navigate><flux:icon.clock variant="micro" /><span>Timeline appearances</span><strong>{{ $entry->events->count() }}</strong></a>
                    </div>
                    @if($entry instanceof \App\Models\WorldPerson)
                    @foreach($entry->profile ?? [] as $profileSection => $content)@if(filled($content))<section><h3>{{ ucfirst($profileSection) }}</h3><x-studio.markdown :text="$content" /></section>@endif @endforeach
                @endif
                    <x-studio.markdown :text="$entry->notes_md ?? ''" />
                    <section class="character-connections"><div class="world-section-heading"><h2>Relationships</h2><a href="{{ route('studio.world.thinking', ['world' => $world, 'section' => 'relationships', 'subjectFilter' => 'person:'.$entry->id]) }}">Open connection map →</a></div>
                        @forelse($subjectConnections as $connection)<a href="{{ route('studio.world.thinking', ['world' => $world, 'section' => 'relationships', 'selected' => $connection->id]) }}"><strong>{{ $connection->source_name }} {{ $connection->is_mutual ? '↔' : '→' }} {{ $connection->target_name }}</strong><span>{{ $connection->displayLabel() }}</span></a>@empty<p>No recorded relationships.</p>@endforelse
                    </section>
                    <section class="development-related"><h2>Timeline appearances</h2>@forelse($entry->events as $event)<a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'timeline', 'selected' => $event->id]) }}"><span>{{ $event->title }}</span><span>{{ $event->calendarLabel() ?: $event->date_label }}</span></a>@empty<p>No linked events</p>@endforelse</section>
                @elseif($section === 'timeline')
                    <p class="development-date">{{ $entry->calendarLabel() ?: ($entry->date_label ?: 'Undated') }}</p>
                    <x-studio.markdown :text="$entry->notes_md ?? ''" />
                    <section class="development-related"><h2>Participants</h2>@forelse($entry->people as $person)<a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'people', 'selected' => $person->id]) }}">{{ $person->name }}<span>{{ implode(' · ', $person->roles) }}</span></a>@empty<p>No participants</p>@endforelse</section>

                @elseif($section === 'arcs')
                    <flux:select class="archive-filter" label="Show beats" wire:model.live.boolean="archivedChildren"><flux:select.option value="false">Active</flux:select.option><flux:select.option value="true">Archived</flux:select.option></flux:select>
                    <div class="world-aliases">@if($entry->person)<a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'people', 'selected' => $entry->person_id]) }}">{{ $entry->person->name }}</a>@endif @if($entry->manuscript)<a @if(!$entry->manuscript->trashed()) href="{{ route('studio.manuscript', $entry->manuscript) }}" @endif>{{ $entry->manuscript->title }}{{ $entry->manuscript->trashed() ? ' · Archived' : '' }}</a>@endif</div>
                    @if(filled($entry->notes_md))<details class="world-tool-notes"><summary>Arc notes</summary><x-studio.markdown :text="$entry->notes_md" /></details>@endif
                    <div class="world-section-heading"><h2>{{ $entry->measure }}</h2>@can('update', $world)@if(!$entry->trashed() && !$archivedChildren)<flux:button icon="plus" size="sm" wire:click="edit('beat')">Add beat</flux:button>@endif@endcan</div>
                    @if($beats->isNotEmpty())
                        <x-studio.arc-explorer :arc="$entry" :beats="$beats" :world="$world" :archived="$archivedChildren" />
                    @else<p class="world-empty">No beats yet</p>@endif
                @else
                    @if(filled($entry->notes_md))<details class="world-tool-notes"><summary>What these axes mean</summary><x-studio.markdown :text="$entry->notes_md" /></details>@endif
                    <flux:select class="archive-filter" label="Show placements" wire:model.live.boolean="archivedChildren"><flux:select.option value="false">Active</flux:select.option><flux:select.option value="true">Archived</flux:select.option></flux:select>
                    <div class="world-section-heading"><h2>Alignment chart</h2>@can('update', $world)@if(!$entry->trashed() && !$archivedChildren)<flux:button icon="plus" size="sm" wire:click="edit('placement')">Add to chart</flux:button>@endif@endcan</div>
                    @can('update', $world)@if(!$entry->trashed() && !$archivedChildren)<p class="alignment-instructions">Click a region to add a character or concept. Drag a name to move it; click it to edit.</p>@endif@endcan
                    <p x-cloak x-show="moveError" x-text="moveError" role="alert" class="studio-alert"></p>
                    @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
                    <x-studio.alignment-board :chart="$entry" :placements="$placements" :editable="!$archivedChildren && !$entry->trashed() && auth()->user()->can('update', $world)" />
                    <details class="alignment-index" @if($placements->isEmpty()) open @endif>
                    <summary>Placements · {{ $placements->count() }}</summary>
                    <ol class="development-placements">@forelse($placements as $placement)<li wire:key="placement-{{ $placement->id }}"><div class="world-rule-heading"><h3>{{ $loop->iteration }}. {{ $placement->name }}</h3>@can('update', $world)@if(!$entry->trashed())<flux:button size="sm" :icon="$placement->trashed() ? 'arrow-uturn-left' : 'archive-box'" wire:click="archiveChild('placement', {{ $placement->id }}, {{ $placement->revision }}, {{ $placement->trashed() ? 'false' : 'true' }})">{{ $placement->trashed() ? 'Restore' : 'Archive' }}</flux:button>@endif@endcan<span>({{ $placement->x }}, {{ $placement->y }})</span>@can('update', $world)@if(!$archivedChildren && !$entry->trashed())<flux:button icon="pencil-square" size="sm" wire:click="edit('placement', {{ $placement->id }})">Edit placement</flux:button>@endif@endcan</div>@if($placement->person)<a href="{{ route('studio.world.develop', ['world' => $world, 'section' => 'people', 'selected' => $placement->person_id]) }}">{{ $placement->person->name }}</a>@endif @if($placement->system)<a @if(!$placement->system->trashed()) href="{{ route('studio.world.magic', ['world' => $world, 'system' => $placement->system_id]) }}" @endif>{{ $placement->system->name }}{{ $placement->system->trashed() ? ' · Archived' : '' }}</a>@endif<x-studio.markdown :text="$placement->reason_md ?? ''" /></li>@empty<p>No subjects placed</p>@endforelse</ol>
                    </details>
                @endif
            @else
                <x-studio.empty-state :icon="$emptyIcons[$section]" :title="$titles[$section]" as="h1">{{ $emptyText[$section] }}<x-slot:action>@can('update', $world)<flux:button variant="primary" icon="plus" wire:click="edit('{{ $kinds[$section] }}')">{{ $addLabels[$section] }}</flux:button>@endcan</x-slot:action></x-studio.empty-state>
            @endif
        </main>
    </div>
    <flux:modal wire:model.live="editing" class="world-form-modal" x-on:close="dirty = false" :closable="false">
        <form wire:submit="save" class="studio-form" wire:key="world-form-{{ $editingKind }}-{{ $editingId ?? 'new' }}">
            <flux:heading size="lg">{{ $editingId ? 'Edit' : 'New' }} {{ ['entry' => 'encyclopedia entry', 'person' => 'character', 'event' => 'event', 'arc' => 'arc', 'beat' => 'arc beat', 'alignment' => 'alignment chart', 'placement' => 'placement'][$editingKind] }}</flux:heading>
            @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
            @if($editingKind === 'entry')
                <flux:input label="Name" wire:model="entryForm.name" />
                <flux:select label="Type" wire:model="entryForm.type_id"><flux:select.option value="0">Choose type</flux:select.option>@foreach($types as $entryType)<flux:select.option value="{{ $entryType->id }}">{{ $entryType->name }}</flux:select.option>@endforeach</flux:select>
                <flux:textarea label="Aliases · one per line" wire:model="entryForm.aliases" rows="2" />
                <flux:textarea label="Notes · Markdown" wire:model="entryForm.notes_md" rows="10" />
            @elseif($editingKind === 'person')
                <flux:input label="Name" wire:model="personForm.name" />
                <flux:input label="Roles · comma separated" description="For example: Character, God, Herald. A person can have several roles." wire:model="personForm.roles" />
                <flux:textarea label="Aliases · one per line" wire:model="personForm.aliases" rows="2" />
                <flux:textarea label="Domains & allegiances" wire:model="personForm.domain" rows="2" />
                @foreach(\App\Services\Worldbuilding\ProposalTypes::PROFILE as $profileSection)<flux:textarea :label="ucfirst($profileSection)" wire:model="personForm.profile.{{ $profileSection }}" rows="3" />@endforeach
                <flux:textarea label="Notes · Markdown" wire:model="personForm.notes_md" rows="10" />
            @elseif($editingKind === 'event')
                <flux:input label="Title" wire:model="eventForm.title" />
                @if($editingCalendarEvent?->calendar_id)
<p>Calendar date: {{ $editingCalendarEvent->calendarLabel() }}. <a href="{{ route('studio.world.calendars', ['world' => $world, 'selected' => $editingCalendarEvent->calendar_id]) }}">Change or remove it in Calendars</a>.</p>
<flux:error name="eventForm.date_label" />
@else
<flux:input label="World date or era" description="To group an event under an epoch, start with the epoch name, as in Third Epoch — 1500 AC." wire:model="eventForm.date_label" />
@endif
                <flux:input label="Chronological order" description="Lower numbers appear earlier. Decimals let you insert events between others." type="number" step="0.001" wire:model="eventForm.position" />
                <flux:textarea label="What happened · Markdown" wire:model="eventForm.notes_md" rows="8" />
                <fieldset class="world-rule-choices"><legend>Participants</legend>@foreach($people as $person)<label><input type="checkbox" wire:model="eventForm.person_ids" value="{{ $person->id }}" />{{ $person->name }}{{ $person->trashed() ? ' · Archived' : '' }}</label>@endforeach @error('eventForm.person_ids.*')<p role="alert">{{ $message }}</p>@enderror</fieldset>
            @elseif($editingKind === 'arc')
                <flux:input label="Title" wire:model="arcForm.title" />
                <flux:select label="Focus" wire:model="arcForm.person_id"><flux:select.option value="">Whole story</flux:select.option>@foreach($people as $person)<flux:select.option value="{{ $person->id }}">{{ $person->name }}{{ $person->trashed() ? ' · Archived' : '' }}</flux:select.option>@endforeach</flux:select>
                <flux:select label="Book" wire:model="arcForm.manuscript_id"><flux:select.option value="">World arc</flux:select.option>@foreach($manuscripts as $manuscript)<flux:select.option value="{{ $manuscript->id }}">{{ $manuscript->title }}{{ $manuscript->trashed() ? ' · Archived' : '' }}</flux:select.option>@endforeach</flux:select>
                <flux:input label="Chart measures" description="Name what your 0–100 beat values represent, such as pressure, trust or influence." wire:model="arcForm.measure" />
                <flux:textarea label="Arc · Markdown" wire:model="arcForm.notes_md" rows="8" />
            @elseif($editingKind === 'beat')
                <flux:input label="Title" wire:model="beatForm.title" />
                <flux:input label="Beat order" type="number" step="0.001" wire:model="beatForm.position" />
                <flux:input label="Value · 0 to 100" type="number" min="0" max="100" wire:model="beatForm.intensity" />
                <flux:select label="Timeline event" wire:model="beatForm.event_id"><flux:select.option value="">No linked event</flux:select.option>@foreach($availableEvents as $event)<flux:select.option value="{{ $event->id }}">{{ $event->calendarLabel() ?: $event->date_label }} · {{ $event->title }}{{ $event->trashed() ? ' · Archived' : '' }}</flux:select.option>@endforeach</flux:select>
                <flux:textarea label="Change & consequences · Markdown" wire:model="beatForm.notes_md" rows="8" />
            @elseif($editingKind === 'alignment')
                <flux:input label="Title" wire:model="alignmentForm.title" />
                <div class="development-field-pair"><flux:input label="Left" wire:model="alignmentForm.left_label" /><flux:input label="Right" wire:model="alignmentForm.right_label" /></div>
                <div class="development-field-pair"><flux:input label="Top" wire:model="alignmentForm.top_label" /><flux:input label="Bottom" wire:model="alignmentForm.bottom_label" /></div>
                <flux:textarea label="What these axes mean · Markdown" wire:model="alignmentForm.notes_md" rows="6" />
            @else
                <flux:select label="Character" wire:model.live="placementForm.person_id"><flux:select.option value="">Choose a character, or name another subject below</flux:select.option>@foreach($people as $person)<flux:select.option value="{{ $person->id }}">{{ $person->name }}{{ $person->trashed() ? ' · Archived' : '' }}</flux:select.option>@endforeach</flux:select>
                <flux:input label="Name on chart" wire:model="placementForm.name" />
                <flux:text>Choose a position on the chart.</flux:text>
                @if($entry instanceof \App\Models\AlignmentChart)<x-studio.alignment-board :chart="$entry" :picker="true" />@endif
                <details class="alignment-options"><summary>Link a magic system or set an exact position</summary>
                    <flux:select label="Magic system" wire:model.live="placementForm.system_id"><flux:select.option value="">No system link</flux:select.option>@foreach($systems as $system)<flux:select.option value="{{ $system->id }}">{{ $system->name }}{{ $system->trashed() ? ' · Archived' : '' }}</flux:select.option>@endforeach</flux:select>
                    <div class="development-field-pair"><flux:input label="Horizontal · −100 left, +100 right" type="number" min="-100" max="100" wire:model="placementForm.x" /><flux:input label="Vertical · −100 bottom, +100 top" type="number" min="-100" max="100" wire:model="placementForm.y" /></div>
                </details>
                <flux:textarea label="Reasoning · Markdown" wire:model="placementForm.reason_md" rows="3" />
            @endif
            <div class="studio-form-actions"><flux:modal.close><flux:button type="button">Cancel</flux:button></flux:modal.close><flux:button type="submit" variant="primary" icon="check">Save</flux:button></div>
        </form>
    </flux:modal>
</div>
