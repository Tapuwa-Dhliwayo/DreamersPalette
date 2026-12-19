<?php

namespace App\Livewire\Forms\Studio;

use Livewire\Form;

class EditorialForm extends Form
{
    public const OPTIONS = [
        'tense' => ['preserve', 'past', 'present', 'future'],
        'person' => ['preserve', 'first', 'second', 'third'],
        'perspective' => ['preserve', 'limited', 'omniscient', 'objective'],
        'english' => ['preserve', 'British', 'American', 'South African'],
    ];

    public const CATEGORIES = ['tense', 'person', 'perspective', 'pronoun', 'agreement', 'spelling', 'grammar', 'punctuation', 'spacing', 'duplicates', 'possessives'];

    public string $tense = 'preserve';

    public string $person = 'preserve';

    public string $perspective = 'preserve';

    public string $english = 'preserve';

    public string $narrator = '';

    public array $categories = self::CATEGORIES;

    public bool $preserve_dialogue = true;

    public bool $preserve_fragments = true;

    public string $scope = 'chapter';

    public array $chapters = [];

    public string $provider = 'mcp';

    public bool $overrides = true;

    public function rules(): array
    {
        $rules = [
            'narrator' => 'nullable|string|max:150',
            'categories' => 'required|array|min:1',
            'categories.*' => 'distinct|string|in:'.implode(',', self::CATEGORIES),
            'preserve_dialogue' => 'boolean', 'preserve_fragments' => 'boolean',
            'scope' => 'required|in:chapter,selection,selected,all',
            'chapters' => 'array|required_if:scope,selected',
            'chapters.*' => 'integer|distinct|min:1',
            'provider' => 'required|string|max:20', 'overrides' => 'boolean',
        ];
        foreach (self::OPTIONS as $name => $choices) {
            $rules[$name] = 'required|in:'.implode(',', $choices);
        }

        return $rules;
    }

    public function settings(): array
    {
        return collect($this->validate())->except(['scope', 'chapters', 'provider', 'overrides'])->all();
    }
}
