<?php

namespace App\Mcp\Tools\Account;

use App\Services\Worldbuilding\DirectWorldWrites;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('undo_world_changes')]
#[Description('Undo a batch submitted by this connected app when the author asks. Uses the world ID and batch ID from the write receipt. Refuses to overwrite newer edits.')]
class UndoWorldChanges extends AccountTool
{
    public function handle(Request $request, DirectWorldWrites $writes)
    {
        $fields = $request->validate(['world_id' => 'required|integer|min:1', 'batch_id' => 'required|integer|min:1']);

        return $this->answer(fn (): array => $writes->undoFromClient($this->user($request), (int) $fields['world_id'], (int) $fields['batch_id']));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['world_id' => $schema->integer()->min(1)->required(), 'batch_id' => $schema->integer()->min(1)->required()];
    }
}
