<?php

namespace App\Livewire\Forms\Worlds;

use Livewire\Form;

class SandboxStartForm extends Form
{
    public string $question = '';

    public string $instructions = '';

    public ?int $connection_id = null;

    // Records the author added by hand; records found in the question are not stored.
    public array $context_keys = [];

    // Records found in the question that the author removed from the chips.
    public array $excluded_keys = [];

    public function fields(): array
    {
        return $this->validate([
            'question' => 'required|string|max:30000',
            'instructions' => 'nullable|string|max:10000',
            'connection_id' => 'nullable|integer|min:1',
            'context_keys' => 'array|max:100',
            'context_keys.*' => 'string|max:80',
            'excluded_keys' => 'array|max:100',
            'excluded_keys.*' => 'string|max:80',
        ]);
    }
}
