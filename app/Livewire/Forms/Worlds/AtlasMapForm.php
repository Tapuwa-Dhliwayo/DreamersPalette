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

    public function fields(): array
    {
        $fields = $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'template' => ['required', Rule::enum(AtlasTemplate::class)],
            'seed' => ['nullable', 'string', 'max:60'],
        ]);

        return [...$fields, 'template' => AtlasTemplate::from($fields['template'])];
    }
}
