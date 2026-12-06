<?php

namespace App\Mcp\Tools\Account;

use App\Services\Worldbuilding\DirectWorldWrites;
use App\Services\Worldbuilding\WorldWriteFields;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('apply_world_changes')]
#[Description('Write world details, records or book links directly when the author requests it. Omit world_id only for a single world create with an account creation grant. Fetch existing revisions and call world_schema for fields, lookup IDs and Atlas location guidance. Return the receipt and record links to the author.')]
class ApplyWorldChanges extends AccountTool
{
    public function handle(Request $request, DirectWorldWrites $writes)
    {
        $fields = $request->validate([
            'world_id' => 'nullable|integer|min:1',
            'request_id' => 'required|uuid',
            'title' => 'required|string|max:255',
            'operations' => 'required|array|list|min:1|max:'.DirectWorldWrites::MAX_OPERATIONS,
            'operations.*' => 'array:action,kind,target,revision,ref,fields,image_base64,clear_image',
            'operations.*.action' => 'required|in:create,update,archive,restore',
            'operations.*.kind' => 'required|in:'.implode(',', WorldWriteFields::kinds()),
            'operations.*.target' => 'required_unless:operations.*.action,create|prohibited_if:operations.*.action,create|regex:/^[a-z]+:[1-9][0-9]{0,17}$/D',
            'operations.*.revision' => 'required_unless:operations.*.action,create|prohibited_if:operations.*.action,create|integer|min:1',
            'operations.*.ref' => 'sometimes|prohibited_unless:operations.*.action,create|regex:/^[a-zA-Z][a-zA-Z0-9_-]{0,59}$/D',
            'operations.*.fields' => 'required_if:operations.*.action,create|present_if:operations.*.action,update|prohibited_if:operations.*.action,archive,restore|array',
            'operations.*.image_base64' => 'sometimes|prohibited_unless:operations.*.kind,map|prohibited_if:operations.*.action,archive,restore|prohibits:operations.*.clear_image|string|max:'.(4 * (int) ceil(DirectWorldWrites::MAX_IMAGE_BYTES / 3)),
            'operations.*.clear_image' => 'sometimes|prohibited_unless:operations.*.kind,map|prohibited_unless:operations.*.action,update|boolean',
        ]);
        if (strlen(json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) > 18 * 1024 * 1024) {
            throw ValidationException::withMessages(['operations' => 'This batch is too large. Send smaller batches.']);
        }
        foreach ($fields['operations'] as $operation) {
            if (in_array($operation['action'], ['archive', 'restore'], true) && array_key_exists('fields', $operation)) {
                throw ValidationException::withMessages(['operations' => 'An archive or restore takes only a target and its revision.']);
            }
        }

        return $this->answer(fn (): array => $writes->apply($this->user($request), $fields));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'world_id' => $schema->integer()->min(1)->description('Numeric world ID. Omit only for a single world create operation.'),
            'request_id' => $schema->string()->description('A UUID unique to this batch. Reuse on an identical retry.')->required(),
            'title' => $schema->string()->description('A short label for the world activity history.')->max(255)->required(),
            'operations' => $schema->array()->min(1)->max(DirectWorldWrites::MAX_OPERATIONS)->items($schema->object([
                'action' => $schema->string()->enum(['create', 'update', 'archive', 'restore'])->required(),
                'kind' => $schema->string()->enum(WorldWriteFields::kinds())->required(),
                'target' => $schema->string()->description('Record key from fetch, such as entry:12. Required except for create.'),
                'revision' => $schema->integer()->min(1)->description('Current revision from fetch. Required except for create.'),
                'ref' => $schema->string()->description('Optional name on a create operation. Refer to it as @name in later operations.'),
                'fields' => $schema->object()->description('Required for create and update. Get field rules from world_schema.'),
                'image_base64' => $schema->string()->description('Optional JPEG, PNG or WebP map image as raw base64.'),
                'clear_image' => $schema->boolean()->description('On a map update, true removes the existing image.'),
            ])->withoutAdditionalProperties())->required(),
        ];
    }
}
