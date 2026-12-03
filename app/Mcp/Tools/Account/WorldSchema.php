<?php

namespace App\Mcp\Tools\Account;

use App\Services\Worldbuilding\DirectWorldWrites;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('world_schema')]
#[Description('Get the writable record types, required fields, and lookup IDs for a specific world with edit access. The world ID is the number in a world reference returned by list_material.')]
#[IsReadOnly]
class WorldSchema extends AccountTool
{
    public function handle(Request $request, DirectWorldWrites $writes)
    {
        $fields = $request->validate(['world_id' => 'required|integer|min:1']);

        return $this->answer(fn (): array => $writes->specification($this->user($request), (int) $fields['world_id']));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['world_id' => $schema->integer()->min(1)->required()];
    }
}
