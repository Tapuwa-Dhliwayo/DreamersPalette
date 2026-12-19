<?php

namespace App\Mcp\Tools\Account;

use App\Services\EditorialAnalysis;
use App\Services\EditorialDiff;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('prepare_editorial_pass')]
#[Description('Fetch the next outstanding source section, context, settings and instructions for an author-requested editorial preview.')]
class PrepareEditorialPass extends EditorialTool
{
    public function handle(Request $request, EditorialAnalysis $engine)
    {
        return $this->answer(function () use ($request, $engine) {
            $pass = $this->pass($request);
            if ($pass->status !== 'waiting') {
                return $this->receipt($pass);
            }

            $chunk = $engine->chunks($pass)[$pass->completed];
            $chunk['target'] = (object) EditorialDiff::paragraphs($chunk);
            unset($chunk['text']);

            return $this->receipt($pass) + ['run' => $pass->run_uuid, 'section' => $pass->completed, 'chunk' => $chunk];
        });
    }
}
