<div x-data="{ browse: false }">
<x-studio.header active="worlds" :world="$world" /><x-studio.world-tools :world="$world" active="calendars" />
<div class="world-development" :class="{ 'browse-open': browse }"><aside class="world-browser" aria-label="Calendars"><div class="world-section-heading"><h2>Calendars</h2><button class="development-browse-toggle" @click="browse = false" aria-label="Close browse"><flux:icon.x-mark /></button></div>@if($calendars->isNotEmpty())@can('update',$world)<flux:button icon="plus" variant="primary" wire:click="edit">New calendar</flux:button>@endcan @endif<div class="development-entries">@forelse($calendars as $listed)<button wire:click="select({{ $listed->id }})" @click="browse = false">{{ $listed->name }}</button>
@empty<p class="world-empty">No calendars yet</p>
@endforelse</div>            <x-studio.archived-link :count="$archivedCount" :archived="$archived" />
        </aside>
<main id="studio-main" class="world-document development-document" :inert="browse"><button class="development-browse-toggle" @click="browse = true"><flux:icon.bars-3 variant="micro" />Browse calendars</button><p role="status">{{ $notice }}</p>@error('conflict')<p class="studio-alert">{{ $message }}</p>
@enderror
@if($calendar)<div class="world-entry-heading"><h1>{{ $calendar->name }}</h1>@can('update',$world)<div class="studio-heading-actions">@if(!$calendar->trashed())<flux:button icon="pencil-square" wire:click="edit({{ $calendar->id }})">Edit calendar</flux:button>
@endif<flux:button :icon="$calendar->trashed() ? 'arrow-uturn-left' : 'archive-box'" wire:click="archiveRecord({{ $calendar->id }}, {{ $calendar->revision }}, {{ $calendar->trashed() ? 'false' : 'true' }})">{{ $calendar->trashed() ? 'Restore' : 'Archive' }}</flux:button></div>
@endcan</div>
@php($previewMonths = collect($calendar->months)->map(fn ($month, $index) => [...$month, 'days' => $calendar->monthDays(1, $index + 1)])->all())
<div class="calendar-year-workspace" wire:key="calendar-year-{{ $calendar->id }}-{{ $calendar->revision }}"
    x-data="{
        month: 0, day: 1,
        months: @js($previewMonths), weekdays: @js($calendar->weekdays), moons: @js($moons),
        get offset() { return this.months.slice(0, this.month).reduce((sum, item) => sum + Number(item.days), 0) + Number(this.day) - 1 },
        get weekday() { return this.weekdays.length ? this.weekdays[this.offset % this.weekdays.length] : '' },
        phaseIndex(period) { return Math.round((this.offset % period) / period * 8) % 8 },
        phase(period) {
            return ['New', 'Waxing crescent', 'First quarter', 'Waxing gibbous', 'Full', 'Waning gibbous', 'Last quarter', 'Waning crescent'][this.phaseIndex(period)]
        },
        litSide(period) {
            const index = this.phaseIndex(period);
            return ['', 'M0 -8 A8 8 0 0 1 0 8 A5 8 0 0 0 0 -8', 'M0 -8 A8 8 0 0 1 0 8 Z', 'M0 -8 A8 8 0 0 1 0 8 A5 8 0 0 1 0 -8', 'M0 -8 A8 8 0 1 1 0 8 A8 8 0 1 1 0 -8'][index > 4 ? 8 - index : index]
        }
    }">
    <section aria-labelledby="year-overview">
        <div class="world-visual-heading"><h2 id="year-overview">Year overview</h2><small>{{ count($calendar->months) }} months · {{ array_sum(array_column($previewMonths, 'days')) }} days{{ $calendar->leap_every ? ' in year 1' : '' }}</small></div>
        <div class="calendar-year-grid">
            @foreach($previewMonths as $index => $month)
                <button type="button" @click="month = {{ $index }}; day = 1" :aria-pressed="month === {{ $index }}">
                    <strong>{{ $month['name'] }}</strong><small>{{ $month['days'] }} {{ Str::plural('day', $month['days']) }}</small>
                </button>
            @endforeach
        </div>
    </section>
    <section class="calendar-day-inspector" aria-labelledby="day-preview">
        <div class="world-visual-heading"><h2 id="day-preview">Day preview</h2><small x-text="'Day ' + (offset + 1) + ' of year 1'"></small></div>
        <p class="calendar-preview-date" x-text="[weekday, months[month].name + ' ' + day].filter(Boolean).join(' · ')"></p>
        <label class="calendar-scrubber"><span x-text="'Day of ' + months[month].name"></span><input type="range" min="1" :max="months[month].days" x-model.number="day"></label>
        @if($moons)
            <h3>Moon phases</h3>
            <dl class="calendar-moons">
                <template x-for="moon in moons" :key="moon.name">
                    <div><dt>
                        <svg viewBox="-10 -10 20 20" aria-hidden="true"><circle class="calendar-moon-disc" r="8.5" /><path class="calendar-moon-light" :d="litSide(moon.period)" :transform="phaseIndex(moon.period) > 4 ? 'scale(-1 1)' : null" /></svg>
                        <span x-text="moon.name"></span>
                    </dt><dd x-text="phase(moon.period)"></dd></div>
                </template>
            </dl>
        @endif
        <flux:button size="sm" icon="calendar-days" x-on:click="$wire.$set('dateForm.year', 1, false); $wire.$set('dateForm.month', month + 1, false); $wire.$set('dateForm.day', day, false); $wire.convert()">Use this date</flux:button>
    </section>
</div>
@if($calendar->leap_every)<p>Every {{ $calendar->leap_every }} years, {{ $calendar->leap_days }} extra {{ Str::plural('day', $calendar->leap_days) }} {{ $calendar->leap_days === 1 ? 'is' : 'are' }} added to {{ $calendar->months[$calendar->leap_month-1]['name'] }}.</p>
@endif
@if(count($calendar->weekdays))<p>Week: {{ implode(' → ',$calendar->weekdays) }}</p>
@endif
<form wire:submit="convert" class="studio-form manuscript-details-form calendar-event-form"><h2>Date an event</h2><div class="calendar-date-fields"><flux:input type="number" label="Year" wire:model="dateForm.year" min="1" /><flux:select label="Month" wire:model="dateForm.month">@foreach($calendar->months as $index=>$month)<option value="{{ $index+1 }}">{{ $month['name'] }}</option>
@endforeach</flux:select><flux:input type="number" label="Day" wire:model="dateForm.day" min="1" /></div><flux:button type="submit" icon="calendar-days">Show date</flux:button><p role="status">{{ $converted }}</p>
@can('update',$world)@if(!$calendar->trashed())<flux:select label="Event" wire:model.live="dateForm.event_id"><option value="">Choose event</option>@foreach($events as $event)<option value="{{ $event->id }}">{{ $event->title }}</option>
@endforeach</flux:select><flux:button icon="check" wire:click="assign">Save event date</flux:button>
@if($events->firstWhere('id', $dateForm->event_id)?->calendar_id)
<p>Current date: {{ $events->firstWhere('id', $dateForm->event_id)->calendarLabel() }}</p>
<flux:button icon="x-mark" wire:click="clearEventDate">Remove calendar date</flux:button>
@endif
@endif
@endcan</form>
<section class="compile-recent"><h2>Chronology in this calendar</h2>@forelse($datedEvents as $event)<a class="compile-export-row" href="{{ route('studio.world.develop',['world'=>$world,'section'=>'timeline','selected'=>$event->id]) }}"><span>{{ $event->calendarLabel() }}</span><strong>{{ $event->title }}</strong></a>
@empty<p>No dated events yet.</p>
@endforelse</section><x-studio.markdown :text="$calendar->notes_md ?? ''" />
@else<x-studio.empty-state icon="calendar-days" title="Calendars" as="h1">Define your world's months, week and leap cycle, then date its events.<x-slot:action>@can('update',$world)<flux:button icon="plus" variant="primary" wire:click="edit">New calendar</flux:button>@endcan</x-slot:action></x-studio.empty-state>
@endif</main></div>
<flux:modal wire:model.live="editing" class="thinking-modal" :closable="false"><form wire:submit="save" class="thinking-form"><h2>{{ $editingId ? 'Edit calendar' : 'New calendar' }}</h2>@error('conflict')<p class="studio-alert">{{ $message }}</p>
@enderror<flux:input label="Name" wire:model="form.name" /><section><h3>Months, in order</h3>@foreach($form->months as $index=>$month)<div class="calendar-month-input" wire:key="calendar-month-{{ $index }}"><flux:input label="Month {{ $index+1 }}" wire:model="form.months.{{ $index }}.name" /><flux:input label="Days" type="number" wire:model="form.months.{{ $index }}.days" /><flux:button icon="trash" wire:click="removeMonth({{ $index }})" aria-label="Remove month {{ $index+1 }}" /></div>
@endforeach<flux:button icon="plus" size="sm" wire:click="addMonth">Add month</flux:button><flux:error name="form.months" /></section>
<section><h3>Weekdays, starting on the epoch day (optional)</h3>@foreach($form->weekdays as $index=>$weekday)<div class="thinking-field-action"><flux:input label="Day {{ $index+1 }} name" wire:model="form.weekdays.{{ $index }}" /><flux:button icon="trash" wire:click="removeWeekday({{ $index }})" aria-label="Remove weekday {{ $index+1 }}" /></div>
@endforeach<flux:button size="sm" icon="plus" wire:click="addWeekday">Add weekday</flux:button></section>
<section><h3>Leap cycle (optional)</h3><div class="calendar-date-fields"><flux:input label="Every N years" type="number" wire:model="form.leap_every" /><flux:input label="Month number" type="number" wire:model="form.leap_month" /><flux:input label="Extra days" type="number" wire:model="form.leap_days" /></div></section><p>Years start at 1. Dates count from the first day of that year. Changing months or leap rules can change existing event date labels.</p><flux:textarea label="Calendar notes" wire:model="form.notes_md" rows="4" /><div class="thinking-actions"><flux:modal.close><flux:button type="button">Cancel</flux:button></flux:modal.close><flux:button type="submit" variant="primary" icon="check">Save calendar</flux:button></div></form></flux:modal>
</div>
