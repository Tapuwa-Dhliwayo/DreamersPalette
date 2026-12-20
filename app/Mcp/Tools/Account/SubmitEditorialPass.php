<?php

namespace App\Mcp\Tools\Account;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('submit_editorial_pass')]
#[Description('Flag exact source quotes and enabled categories only. Never submit replacements. Does not modify writing. Submit an empty list only when there are no findings.')]
class SubmitEditorialPass extends EditorialTool
{
    public function handle(Request $request)
    {
        $fields = $request->validate(['run' => 'required|uuid', 'section' => 'required|integer|min:0', 'changes' => 'present|array']);

        return $this->answer(function () use ($request, $fields) {
            $pass = $this->pass($request);
            if ($pass->status !== 'waiting' || $pass->run_uuid !== $fields['run']) {
                throw new \InvalidArgumentException('This pass is closed or has been restarted.');
            }
            $pass->receive((int) $fields['section'], $fields['changes']);

            return $this->receipt($pass);
        });
    }

    public function schema(JsonSchema $schema): array
    {
        $proposal = ['id' => $schema->integer()->min(0)->required(), 'quote' => $schema->string()->max(100)->required(), 'category' => $schema->string()->required()];

        return parent::schema($schema) + [
            'run' => $schema->string()->required(), 'section' => $schema->integer()->min(0)->required(),
            'changes' => $schema->array()->items($schema->object($proposal)->withoutAdditionalProperties())->required(),
        ];
    }
}
