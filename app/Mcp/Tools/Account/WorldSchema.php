<?php

namespace App\Mcp\Tools\Account;

use App\Services\Worldbuilding\DirectWorldWrites;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('world_schema')]
#[Description('Get writable kinds, fields and Atlas authoring guidance for a shared world, using the numeric ID from list_material. Read atlas_authoring before drafting or editing a location. Omit world_id to check permission and the format for creating a new world.')]
#[IsReadOnly]
class WorldSchema extends AccountTool
{
    public function handle(Request $request, DirectWorldWrites $writes)
    {
        $fields = $request->validate(['world_id' => 'nullable|integer|min:1']);

        return $this->answer(fn (): array => $writes->specification($this->user($request), isset($fields['world_id']) ? (int) $fields['world_id'] : null));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['world_id' => $schema->integer()->min(1)];
    }
}
