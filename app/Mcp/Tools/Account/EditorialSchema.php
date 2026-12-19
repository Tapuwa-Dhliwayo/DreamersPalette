<?php

namespace App\Mcp\Tools\Account;

use App\Models\EditorialPass;
use App\Models\Manuscript;
use App\Services\Exchange\AccountAccess;
use App\Services\Exchange\ExternalMaterialUnavailable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('editorial_schema')]
#[Description('List waiting editorial previews authorised in Studio and the submission contract for a shared manuscript.')]
class EditorialSchema extends AccountTool
{
    public function handle(Request $request, AccountAccess $access)
    {
        $fields = $request->validate(['manuscript_id' => 'required|integer|min:1']);

        return $this->answer(function () use ($request, $access, $fields) {
            $user = $this->user($request);
            $book = Manuscript::findOrFail($fields['manuscript_id']);
            if (! $access->canReviewManuscript($user, $book)) {
                throw new ExternalMaterialUnavailable;
            }

            return [
                'instructions' => 'The author starts an MCP pass in Studio. Call prepare_editorial_pass for each next section, follow its instructions, and submit the exact run, section and changes to submit_editorial_pass. Use get_editorial_pass for progress and the preview link. Only the author can apply.',
                'waiting' => EditorialPass::where('author_id', $user->id)->where('manuscript_id', $book->id)->where('provider', 'mcp')->where('status', 'waiting')
                    ->get(['id', 'chapter_id', 'title', 'completed', 'total', 'revision', 'draft_number', 'author_id', 'manuscript_id'])->filter->isCurrent()->values()->toArray(),
            ];
        });
    }

    public function schema(JsonSchema $schema): array
    {
        return ['manuscript_id' => $schema->integer()->min(1)->required()];
    }
}
