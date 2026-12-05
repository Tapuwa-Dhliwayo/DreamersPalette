<div x-data="{ dirty: false, browse: false }" @input="if ($event.target.closest('form')) dirty = true" @world-saved.window="dirty = false" @world-rule-opened.window="$nextTick(() => { const rule = document.getElementById('magic-rule-' + $event.detail.id); rule?.scrollIntoView({ block: 'start' }); rule?.focus(); })" @beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = ''; }">
    <x-studio.header active="worlds" :world="$world" />
    <x-studio.world-tools :world="$world" />
    <div class="world-development" :class="{ 'browse-open': browse }">
        <aside class="world-browser" aria-label="Rules and systems">
            <div class="world-section-heading"><h2>Rules &amp; systems</h2><button class="development-browse-toggle" x-ref="closeBrowse" @click="browse = false; $nextTick(() => $refs.openBrowse.focus())" aria-label="Close browse"><flux:icon.x-mark /></button></div>
            <flux:input wire:model.live.debounce.250ms="search" label="Search" icon="magnifying-glass" />
            @if($systems->isNotEmpty() || $search !== '')@can('update', $world)<flux:button icon="plus" variant="primary" wire:click="editSystem(true)">New system</flux:button>@endcan @endif
            <div class="development-entries">
                @forelse($systems as $listedSystem)
                    @if($listedSystem->trashed())
                        <div class="world-archive-actions" wire:key="system-{{ $listedSystem->id }}"><span>{{ $listedSystem->name }}</span>@can('update', $world)<flux:button size="sm" icon="arrow-uturn-left" wire:click="archiveSystem({{ $listedSystem->id }}, {{ $listedSystem->revision }}, false)">Restore</flux:button>@endcan</div>
                    @else
                        <button wire:key="system-{{ $listedSystem->id }}" @class(['active' => $listedSystem->id === $systemId]) @click="browse = false; $wire.selectSystem({{ $listedSystem->id }})"><span>{{ $listedSystem->name }}</span></button>
                    @endif
                @empty<p class="world-empty">{{ $search ? 'No matches' : 'No systems yet' }}</p>@endforelse
            </div>
            <x-studio.archived-link :count="$archivedSystemsCount" :archived="$archivedSystems" property="archivedSystems" />
        </aside>
        <main id="studio-main" class="world-document development-document" :inert="browse">
            <button class="development-browse-toggle" x-ref="openBrowse" @click="browse = true; $nextTick(() => $refs.closeBrowse.focus())"><flux:icon.bars-3 variant="micro" />Browse systems</button>
            @if($system)
                <div class="world-entry-heading"><div><h1>{{ $system->name }}</h1><div class="world-aliases">@foreach($system->aliases as $alias)<span>{{ $alias }}</span>
@endforeach
</div></div>@if(!$system->trashed())@can('update', $world)<div class="studio-heading-actions"><flux:button size="sm" icon="pencil-square" wire:click="editSystem">Edit system</flux:button>@if(!$manuscript)<flux:button size="sm" icon="archive-box" wire:click="archiveSystem({{ $system->id }}, {{ $system->revision }}, true)">Archive world system</flux:button>@endif</div>@endcan @endif</div>
                <div class="world-scope"><label for="world-scope">Showing rules for</label><select id="world-scope" wire:model.live="manuscriptId"><option value="">{{ $world->name }} · World</option>@foreach($linkedManuscripts as $linked)<option value="{{ $linked->id }}">{{ $linked->title }} · Book</option>
@endforeach
</select>@can('update', $world)<flux:button size="sm" icon="link" wire:click="beginLink">Link book</flux:button>
@endcan
</div>
                <nav class="world-tabs" aria-label="System views">@foreach(['overview' => 'Overview', 'rules' => 'Rules', 'cases' => 'Cases', 'history' => 'History'] as $key => $label)<button wire:click="changeTab('{{ $key }}')" @class(['active' => $tab === $key]) aria-current="{{ $tab === $key ? 'page' : 'false' }}">{{ $label }}</button>
@endforeach
</nav>
                @error('conflict')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
                @error('source')<p class="studio-alert" role="alert">{{ $message }}</p>@enderror
                @if(in_array($tab, ['rules', 'cases']))<x-studio.archived-link :count="$archivedPartsCount" :archived="$archivedParts" property="archivedParts" :listens="false" />@endif

                @if($tab === 'overview')
                    @if($system->notes_md)<x-studio.markdown :text="$system->notes_md" />@else<div class="world-empty"><p>No notes</p>@can('update', $world)<flux:button size="sm" wire:click="editSystem" icon="pencil-square">Write notes</flux:button>
@endcan
</div>
@endif

                    <div class="world-overview-links"><button wire:click="changeTab('rules')"><flux:icon.list-bullet />Rules <span>{{ $rules->count() }}</span></button><button wire:click="changeTab('cases')"><flux:icon.document-text />Cases <span>{{ $cases->count() }}</span></button></div>
                @elseif($tab === 'rules')
                    <div class="world-section-heading"><h2>{{ $manuscript ? $manuscript->title.' · Rules' : 'World rules' }}</h2>@can('update', $world)@if(!$manuscript && !$system->trashed())<flux:button size="sm" icon="plus" wire:click="editRule">Add rule</flux:button>
@endif

@endcan
</div>
                    @if($rules->isNotEmpty())
                        <details class="world-rule-index" open>
                            <summary>Find a rule <span>{{ $rules->count() }}</span></summary>
                            <nav aria-label="Rules in this system">
                                @foreach($rules as $indexedRule)
                                    <button type="button" x-on:click="const rule = document.getElementById('magic-rule-{{ $indexedRule->id }}'); rule.scrollIntoView({ block: 'start' }); rule.focus({ preventScroll: true })"><span>{{ $indexedRule->title }}</span><small>{{ $indexedRule->decision->name }}</small></button>
                                @endforeach
                            </nav>
                        </details>
                    @endif
                    @forelse($rules as $rule)
                        @php($variation = $variations->get($rule->id))
                        <article id="magic-rule-{{ $rule->id }}" tabindex="-1" class="world-rule" wire:key="magic-rule-{{ $rule->id }}">
                            <div class="world-rule-heading">
                                <h3>{{ $rule->title }}</h3>
                                <span class="world-state">{{ $rule->decision->name }}</span>
                                @can('update', $world)
                                    @if(!$manuscript && !$system->trashed())
                                        <flux:button size="sm" :icon="$rule->trashed() ? 'arrow-uturn-left' : 'archive-box'" wire:click="archivePart('rule', {{ $rule->id }}, {{ $rule->trashed() ? 'false' : 'true' }}, {{ $system->revision }})">{{ $rule->trashed() ? 'Restore' : 'Archive' }}</flux:button>
                                    
@endif

                                    @if(!$rule->trashed() && !$system->trashed())
                                        @if($manuscript)
                                            @can('update', $manuscript)
                                                <flux:button size="sm" wire:click="adjustRule({{ $rule->id }})">{{ $variation ? 'Edit adjustment' : 'Adjust for book' }}</flux:button>
                                            
@endcan

                                        @else
                                            <flux:button size="sm" icon="pencil-square" wire:click="editRule({{ $rule->id }})">Edit</flux:button>
                                        
@endif

                                    
@endif

                                
@endcan

                            </div>
                            @if($variation && $variation->hasSourceChanges($rule))
                                <div class="world-source-change"><span>World rule changed since this adjustment.</span><flux:button size="sm" wire:click="compareSource({{ $rule->id }})">Review source</flux:button></div>
                            
@endif

                            @if(!$variation || $variation->mode->key === 'qualify')
                                <x-studio.markdown :text="$rule->statement_md" />
                            
@endif

                            @if($variation)
                                <div class="world-variation">
                                    <h4>{{ $variation->mode->name }}</h4>
                                    @if($variation->text_md)
                                        <x-studio.markdown :text="$variation->text_md" />
                                    
@endif

                                    <x-studio.markdown :text="$variation->reason_md" />
                                </div>
                            
@endif

                            <details class="world-rule-details">
                                <summary>{{ $variation ? 'World rule and details' : 'Conditions, consequences and reasoning' }}</summary>
                                @if($variation && $variation->mode->key !== 'qualify')
                                    <h4>World rule</h4><x-studio.markdown :text="$rule->statement_md" />
                                
@endif

                                <dl class="world-rule-flow">
                                    @foreach(['conditions_md' => 'Conditions', 'consequences_md' => 'Consequences', 'exceptions_md' => 'Exceptions', 'reasoning_md' => 'Reasoning'] as $field => $label)
                                        @if($rule->{$field})
                                            <div><dt>{{ $label }}</dt><dd><x-studio.markdown :text="$rule->{$field}" /></dd></div>
                                        @endif
                                    @endforeach
                                </dl>

                            </details>
                        </article>
                    @empty
                        <p class="world-empty">No rules yet</p>
                    
@endforelse

                @elseif($tab === 'cases')
                    <div class="world-section-heading"><h2>World cases</h2>@if(!$system->trashed())@can('update', $world)<flux:button size="sm" icon="plus" wire:click="editCase">Add world case</flux:button>
@endcan

@endif
</div>
                    @forelse($cases as $case)
                        <article class="world-rule" wire:key="magic-case-{{ $case->id }}">
                            <div class="world-rule-heading">
                                <h3>{{ $case->title }}</h3>
                                @can('update', $world)
                                    @if(!$manuscript && !$system->trashed())
                                        <flux:button size="sm" :icon="$case->trashed() ? 'arrow-uturn-left' : 'archive-box'" wire:click="archivePart('case', {{ $case->id }}, {{ $case->trashed() ? 'false' : 'true' }}, {{ $system->revision }})">{{ $case->trashed() ? 'Restore' : 'Archive' }}</flux:button>
                                    
@endif

                                    @if(!$case->trashed() && !$system->trashed())
                                        <flux:button size="sm" wire:click="editCase({{ $case->id }})" icon="pencil-square">Edit world case</flux:button>
                                    
@endif

                                
@endcan

                            </div>
                            <h4>Situation</h4><x-studio.markdown :text="$case->situation_md" />
                            @if($case->outcome_md)
                                <h4>Outcome</h4><x-studio.markdown :text="$case->outcome_md" />
                            
@endif

                            @if($case->reasoning_md)
                                <h4>Reasoning</h4><x-studio.markdown :text="$case->reasoning_md" />
                            
@endif

                            <div class="world-case-links">
                                @forelse($case->rules as $linkedRule)
                                    <button wire:click="openRule({{ $linkedRule->id }})">{{ $linkedRule->title }} <span>{{ $linkedRule->decision->name }}{{ $linkedRule->trashed() ? ' · Archived' : '' }}</span></button>
                                @empty
                                    <span>No linked rules</span>
                                
@endforelse

                            </div>
                        </article>
                    @empty
                        <p class="world-empty">No cases</p>
                    
@endforelse

                @else
                    <div class="world-section-heading"><h2>World versions</h2></div>
                    @foreach($versions as $savedVersion)<button class="world-version-row" wire:click="viewVersion({{ $savedVersion->id }})"><span>Version {{ $savedVersion->revision }}</span><span>{{ $savedVersion->created_at->asDateTime() }}</span><flux:icon.arrow-up-right variant="micro" /></button>
@endforeach

                
@endif

            @else
                <x-studio.empty-state icon="sparkles" title="Magic systems" as="h1">Magic systems record the rules, cases and history of how magic works in this world.<x-slot:action>@can('update', $world)<flux:button variant="primary" icon="plus" wire:click="editSystem(true)">New system</flux:button>@endcan</x-slot:action></x-studio.empty-state>
            
@endif

        </main>
    </div>
    <flux:modal wire:model.live="editingSystem" class="world-form-modal" x-on:close="dirty = false" :closable="false"><form wire:submit="saveSystem" class="studio-form"><flux:heading size="lg">{{ $newSystem ? 'New system' : 'Edit magic system' }}</flux:heading>@error('conflict')<p role="alert" class="studio-alert">{{ $message }}</p>@enderror<flux:input label="Name" wire:model="systemForm.name" maxlength="255" /><flux:textarea label="Aliases · one per line" badge="Optional" wire:model="systemForm.aliases" rows="2" /><flux:textarea label="Notes · Markdown" wire:model="systemForm.notes_md" rows="12" /><div class="studio-form-actions"><flux:modal.close><flux:button type="button">Cancel</flux:button></flux:modal.close><flux:button variant="primary" type="submit">Save system</flux:button></div></form></flux:modal>
    <flux:modal wire:model.live="editingRule" class="world-form-modal" x-on:close="dirty = false" :closable="false"><form wire:submit="saveRule" class="studio-form"><flux:heading size="lg">{{ $ruleId ? 'Edit world rule' : 'New world rule' }}</flux:heading>@error('conflict')<p role="alert" class="studio-alert">{{ $message }}</p>@enderror<flux:input label="Title" wire:model="ruleForm.title" maxlength="255" /><flux:select label="Decision" wire:model="ruleForm.decision_id">@foreach($decisions as $decision)<flux:select.option value="{{ $decision->id }}">{{ $decision->name }}</flux:select.option>
@endforeach
</flux:select><flux:textarea label="Rule · Markdown" wire:model="ruleForm.statement_md" rows="4" /><flux:textarea label="Conditions" badge="Optional" wire:model="ruleForm.conditions_md" rows="3" /><flux:textarea label="Consequences" badge="Optional" wire:model="ruleForm.consequences_md" rows="3" /><flux:textarea label="Exceptions" badge="Optional" wire:model="ruleForm.exceptions_md" rows="3" /><flux:textarea label="Reasoning" badge="Optional" wire:model="ruleForm.reasoning_md" rows="3" /><div class="studio-form-actions"><flux:modal.close><flux:button type="button">Cancel</flux:button></flux:modal.close><flux:button type="submit" variant="primary">Save rule</flux:button></div></form></flux:modal>
    <flux:modal wire:model.live="editingCase" class="world-form-modal" x-on:close="dirty = false" :closable="false"><form wire:submit="saveCase" class="studio-form"><flux:heading size="lg">{{ $caseId ? 'Edit world case' : 'New world case' }}</flux:heading>@error('conflict')<p role="alert" class="studio-alert">{{ $message }}</p>@enderror<flux:input label="Title" wire:model="caseForm.title" maxlength="255" /><flux:textarea label="Situation · Markdown" wire:model="caseForm.situation_md" rows="4" /><flux:textarea label="Outcome" badge="Optional" wire:model="caseForm.outcome_md" rows="3" /><flux:textarea label="Reasoning" badge="Optional" wire:model="caseForm.reasoning_md" rows="3" /><fieldset class="world-rule-choices"><legend>Linked rules</legend>@foreach($caseRuleChoices as $rule)<label><input type="checkbox" wire:model="caseForm.rule_ids" value="{{ $rule->id }}" />{{ $rule->title }}{{ $rule->trashed() ? ' · Archived' : '' }}</label>
@endforeach
 @error('caseForm.rule_ids.*')<p role="alert">{{ $message }}</p>@enderror</fieldset><div class="studio-form-actions"><flux:modal.close><flux:button type="button">Cancel</flux:button></flux:modal.close><flux:button type="submit" variant="primary">Save case</flux:button></div></form></flux:modal>
    <flux:modal wire:model.live="editingVariation" class="world-form-modal" x-on:close="dirty = false" :closable="false"><form wire:submit="saveVariation" class="studio-form"><flux:heading size="lg">Adjust rule · {{ $manuscript?->title }}</flux:heading>@error('conflict')<p role="alert" class="studio-alert">{{ $message }}</p>@enderror<flux:select label="Behaviour" wire:model="variationForm.mode_id"><flux:select.option value="0">Use world rule unchanged</flux:select.option>@foreach($modes as $mode)<flux:select.option value="{{ $mode->id }}">{{ $mode->name }}</flux:select.option>
@endforeach
</flux:select><flux:textarea label="Book adjustment · Markdown" wire:model="variationForm.text_md" rows="5" /><flux:textarea label="Reason" wire:model="variationForm.reason_md" rows="3" /><div class="studio-form-actions"><flux:modal.close><flux:button type="button">Cancel</flux:button></flux:modal.close><flux:button variant="primary" type="submit">Save adjustment</flux:button></div></form></flux:modal>
    <flux:modal wire:model.live="linking" class="md:w-[32rem]" x-on:close="dirty = false" :closable="false"><form wire:submit="linkManuscript" class="studio-form"><flux:heading size="lg">Link book to {{ $world->name }}</flux:heading><flux:select label="Book" wire:model.live="linkForm.manuscript_id"><flux:select.option value="0">Choose book</flux:select.option>@foreach($availableManuscripts as $available)<flux:select.option value="{{ $available->id }}">{{ $available->title }}</flux:select.option>
@endforeach
</flux:select><div class="studio-form-actions"><flux:modal.close><flux:button type="button">Cancel</flux:button></flux:modal.close><flux:button type="submit" variant="primary">Link book</flux:button></div></form></flux:modal>
    <flux:modal wire:model="reviewingSource" class="studio-draft-modal">@if($sourceRule && $sourceVariation)<flux:heading size="lg">Review world rule · {{ $sourceRule->title }}</flux:heading><div class="draft-compare-columns"><article><h4>Source used by this adjustment</h4><h3>{{ $sourceVariation->source_rule['title'] }}</h3><p class="world-state">{{ $sourceVariation->source_rule['decision_name'] ?? $decisions->firstWhere('id', $sourceVariation->source_rule['decision_id'])?->name }}</p>@foreach(['statement_md'=>'Rule','conditions_md'=>'Conditions','consequences_md'=>'Consequences','exceptions_md'=>'Exceptions','reasoning_md'=>'Reasoning'] as $field=>$label)@if($sourceVariation->source_rule[$field] ?? '')<h4>{{ $label }}</h4><x-studio.markdown :text="$sourceVariation->source_rule[$field]" />
@endif
 
@endforeach
</article><article><h4>Current world rule</h4><h3>{{ $sourceRule->title }}</h3><p class="world-state">{{ $sourceRule->decision->name }}</p>@foreach(['statement_md'=>'Rule','conditions_md'=>'Conditions','consequences_md'=>'Consequences','exceptions_md'=>'Exceptions','reasoning_md'=>'Reasoning'] as $field=>$label)@if($sourceRule->{$field})<h4>{{ $label }}</h4><x-studio.markdown :text="$sourceRule->{$field}" />
@endif
 
@endforeach
</article></div>@error('source')<p role="alert" class="studio-alert">{{ $message }}</p>@enderror @can('update', $world)@if($manuscript)@can('update', $manuscript)<div class="studio-form-actions"><flux:button variant="primary" wire:click="confirmSource">Mark current source reviewed</flux:button></div>
@endcan
 
@endif
 
@endcan
 
@endif
</flux:modal>
    <flux:modal wire:model="readingVersion" class="studio-draft-modal">@if($version)<flux:heading size="lg">{{ $version->snapshot['name'] }} · Version {{ $version->revision }}</flux:heading><div class="world-aliases">@foreach($version->snapshot['aliases'] as $alias)<span>{{ $alias }}</span>
@endforeach
</div><x-studio.markdown :text="$version->snapshot['notes_md']" />@foreach($version->snapshot['rules'] as $savedRule)<article class="world-rule"><h3>{{ $savedRule['title'] }}</h3><span class="world-state">{{ $savedRule['decision']['name'] }}</span>@foreach(['statement_md'=>'Rule','conditions_md'=>'Conditions','consequences_md'=>'Consequences','exceptions_md'=>'Exceptions','reasoning_md'=>'Reasoning'] as $field=>$label)@if($savedRule[$field])<h4>{{ $label }}</h4><x-studio.markdown :text="$savedRule[$field]" />
@endif
 
@endforeach
</article>
@endforeach
 @foreach($version->snapshot['cases'] as $savedCase)<article class="world-rule"><h3>{{ $savedCase['title'] }}</h3><x-studio.markdown :text="$savedCase['situation_md']" />@if($savedCase['outcome_md'])<h4>Outcome</h4><x-studio.markdown :text="$savedCase['outcome_md']" />
@endif
 @if($savedCase['reasoning_md'])<h4>Reasoning</h4><x-studio.markdown :text="$savedCase['reasoning_md']" />
@endif
<div class="world-case-links">@foreach($savedCase['rules'] as $savedLinkedRule)<span>{{ $savedLinkedRule['title'] }}</span>
@endforeach
</div></article>
@endforeach
 
@endif
</flux:modal>
</div>
