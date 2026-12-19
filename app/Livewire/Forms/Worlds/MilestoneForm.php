<?php

namespace App\Livewire\Forms\Worlds;

use Livewire\Form;

class MilestoneForm extends Form
{
    public string $name = '';

    public function name(): string
    {
        return trim($this->validate(['name' => ['required', 'string', 'max:120']])['name']);
    }
}
