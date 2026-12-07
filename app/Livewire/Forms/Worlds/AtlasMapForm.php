<?php

namespace App\Livewire\Forms\Worlds;

use App\Enums\AtlasTemplate;
use Illuminate\Validation\Rule;
use Livewire\Form;

class AtlasMapForm extends Form
{
    public string $title = '';

    public string $template = 'planet';

    public string $seed = '';

    /** For a city: the settlement entry to draw from the records, or empty for a random city. */
    public string $settlement = '';

    /** `$settlements` are the settlements the records have read, by entry id. */
    public function fields(array $settlements): array
    {
        $fromRecords = $this->template === AtlasTemplate::City->value && $this->settlement !== '';
        $fields = $this->validate([
            // a city drawn from the records is named after its settlement unless titled
            'title' => [Rule::requiredIf(! $fromRecords), 'nullable', 'string', 'max:255'],
            'template' => ['required', Rule::enum(AtlasTemplate::class)],
            'seed' => ['nullable', 'string', 'max:60'],
            'settlement' => ['nullable', 'integer', Rule::in(array_keys($settlements))],
        ], ['settlement.in' => 'Choose a settlement the records have read.']);

        return [
            ...$fields,
            'template' => AtlasTemplate::from($fields['template']),
            'settlement' => $fromRecords ? (int) $fields['settlement'] : null,
        ];
    }
}
