<?php

namespace App\Livewire\Forms\Worlds;

use Illuminate\Validation\Rule;
use Livewire\Form;

class CityMapForm extends Form
{
    public ?int $settlement = null;

    /** The chosen settlement's entry id, which must be one the records have read as a settlement. */
    public function settlementId(array $settlements): int
    {
        $this->validate(['settlement' => ['required', 'integer', Rule::in(array_keys($settlements))]], [
            'settlement.required' => 'Choose a settlement to draw.',
            'settlement.in' => 'Choose a settlement the records have read.',
        ]);

        return $this->settlement;
    }
}
