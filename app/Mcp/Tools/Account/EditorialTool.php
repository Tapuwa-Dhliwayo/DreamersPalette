<?php

namespace App\Mcp\Tools\Account;

use App\Models\EditorialPass;
use App\Models\Manuscript;
use App\Services\Exchange\AccountAccess;
use App\Services\Exchange\ExternalMaterialUnavailable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

abstract class EditorialTool extends AccountTool
{
    protected function pass(Request $request): EditorialPass
    {
        $user = $this->user($request);
        $fields = $request->validate(['pass_id' => 'required|integer|min:1']);
        $pass = EditorialPass::where('author_id', $user->id)->where('provider', 'mcp')->find($fields['pass_id']);
        $book = $pass ? Manuscript::find($pass->manuscript_id) : null;
        if (! $book || ! app(AccountAccess::class)->canReviewManuscript($user, $book) || ! $pass->isCurrent()) {
            throw new ExternalMaterialUnavailable;
        }

        return $pass;
    }

    protected function receipt(EditorialPass $pass): array
    {
        return $pass->only(['id', 'title', 'status', 'completed', 'total', 'corrections', 'reviews', 'concerns']) + [
            'url' => route('studio.manuscript.editorial', ['manuscript' => $pass->manuscript_id, 'chapter' => $pass->chapter_id, 'pass' => $pass->id]),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['pass_id' => $schema->integer()->min(1)->required()];
    }
}
