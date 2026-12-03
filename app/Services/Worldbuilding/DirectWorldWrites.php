<?php

namespace App\Services\Worldbuilding;

use App\Models\ExternalWorldGrant;
use App\Models\MagicDecision;
use App\Models\User;
use App\Models\World;
use App\Models\WorldEntryType;
use App\Models\WorldWriteBatch;
use App\Services\Exchange\AccountAccess;
use App\Services\Exchange\ExternalMaterialUnavailable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use RuntimeException;
use Throwable;

class DirectWorldWrites
{
    public const MAX_OPERATIONS = 40;

    public const MAX_IMAGE_BYTES = 12 * 1024 * 1024;

    public function __construct(
        private AccountAccess $access,
        private WorldContext $context,
        private WorldRecords $records,
        private WorldWriteFields $fields,
    ) {}

    public function specification(User $author, int $worldId): array
    {
        $world = $this->authorisedWorld($author, $worldId);

        return [
            'world' => ['id' => 'world:'.$world->id, 'name' => $world->name, 'url' => route('studio.world', $world)],
            'operations' => ['create', 'update', 'archive', 'restore'],
            'batch' => 'Operations run in order and save together. Use a new UUID for each batch; reuse it only to retry the same input. Create operations can define a ref, such as elf, and later reference fields can use @elf. Updates, archives and restores use a target like entry:12 and the revision from fetch. Update fields are a patch; supplied arrays replace their contents except nested children, which merge unless children_mode is replace.',
            'record_kinds' => collect(WorldWriteFields::kinds())->mapWithKeys(fn (string $kind) => [
                $kind => [
                    'required_on_create' => [ProposalTypes::definition($kind)['title'], ...WorldWriteFields::required($kind)],
                    'fields' => WorldWriteFields::rules($kind),
                    'example_fields' => ProposalTypes::examples()[$kind] ?? [],
                ],
            ])->all(),
            'entry_types' => WorldEntryType::orderBy('id')->get(['id', 'key', 'name'])->toArray(),
            'magic_decisions' => MagicDecision::orderBy('id')->get(['id', 'key', 'name'])->toArray(),
            'map_images' => 'On a map create or update, pass image_base64 as an operation property. Supply raw base64 for a JPEG, PNG or WebP image up to 12 MiB, from 100 to 16000 pixels in each dimension. Pass clear_image=true to remove the current image.',
        ];
    }

    public function apply(User $author, array $input): array
    {
        $imagePaths = [];
        try {
            return DB::transaction(function () use ($author, $input, &$imagePaths): array {
                $world = $this->authorisedWorld($author, $input['world_id'], lock: true);
                $client = ExternalWorldGrant::clientId($author);
                $hash = hash('sha256', json_encode($this->canonicalInput($input), JSON_THROW_ON_ERROR));
                $prior = $world->writeBatches()->where('client_id', $client)->where('request_id', $input['request_id'])->first();
                if ($prior) {
                    if (! hash_equals($prior->request_hash, $hash)) {
                        ProposalTypes::invalid('This request_id already belongs to a different batch. Use a new UUID for a new change.');
                    }

                    return $this->receipt($world, $prior);
                }

                $changes = $this->applyOperations($world, $author, $input['operations'], $imagePaths);
                $batch = $world->writeBatches()->create([
                    'user_id' => $author->id,
                    'client_id' => $client,
                    'client_name' => Passport::client()->findOrFail($client)->name,
                    'request_id' => $input['request_id'],
                    'request_hash' => $hash,
                    'title' => $input['title'],
                    'summary' => array_map($this->summarise(...), $changes),
                    'changes' => $changes,
                ]);

                return $this->receipt($world, $batch);
            });
        } catch (Throwable $exception) {
            if ($imagePaths !== []) {
                Storage::disk('local')->delete($imagePaths);
            }

            throw $exception;
        }
    }

    public function undo(World $world, User $author, int $batchId): void
    {
        DB::transaction(function () use ($world, $author, $batchId): void {
            $world = World::lockForUpdate()->findOrFail($world->id);
            Gate::forUser($author)->authorize('update', $world);
            $batch = $world->writeBatches()->lockForUpdate()->findOrFail($batchId);
            if ($batch->reversed_at) {
                return;
            }

            foreach ($batch->changes as $change) {
                $record = $this->lockedRecord($world, $change['key']);
                if ($this->context->snapshot($record, true) != $change['after']) {
                    ProposalTypes::invalid('A record or one of its linked details has changed since this batch. The newer work was kept.');
                }
                if ($change['before'] === null && ! $record->trashed()) {
                    $this->records->requireNoNewLinks($world, $change['key'], $batch->changes);
                }
            }

            foreach (array_reverse($batch->changes) as $change) {
                $record = $this->context->target($world, $change['key'], true);
                $this->records->restore($change['kind'], $record, $change['before'], $author);
            }
            $batch->update(['reversed_at' => now()]);
        });
    }

    private function authorisedWorld(User $author, int $worldId, bool $lock = false): World
    {
        $this->access->assertConnected($author);
        $client = ExternalWorldGrant::clientId($author);
        $world = World::whereKey($worldId)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $client || ! $world || Gate::forUser($author)->denies('update', $world)) {
            throw new ExternalMaterialUnavailable;
        }
        $grant = $author->externalWorldGrants()->where('client_id', $client)->where('world_id', $worldId)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $grant) {
            throw ValidationException::withMessages(['access' => 'Grant this connected app edit access to the world in '.route('account.connections', ['world' => $worldId]).'.']);
        }

        return $world;
    }

    private function applyOperations(World $world, User $author, array $operations, array &$imagePaths): array
    {
        $changes = [];
        $resolved = [];
        foreach ($operations as $index => $operation) {
            try {
                $change = $this->applyOperation($world, $author, $operation, $resolved, $changes, $imagePaths);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(
                    fn (array $messages, string $field) => ['operations.'.$index.'.'.$field => $messages]
                )->all());
            }
            $changes[$change['key']] = $change;
            if (isset($operation['ref'])) {
                $resolved[$operation['ref']] = $change['key'];
            }
        }

        // Later operations can add calendar events that also affect the saved calendar snapshot.
        foreach ($changes as $key => &$change) {
            $change['after'] = $this->context->snapshot($this->context->target($world, $key, true), true);
        }

        return array_values($changes);
    }

    private function applyOperation(World $world, User $author, array $operation, array $resolved, array $changes, array &$imagePaths): array
    {
        $action = $operation['action'];
        $kind = $operation['kind'];
        $targetKey = $operation['target'] ?? null;
        $existing = $targetKey ? $this->lockedRecord($world, $targetKey) : null;
        if ($existing && (isset($changes[$targetKey]) || ! str_starts_with($targetKey, $kind.':'))) {
            ProposalTypes::invalid('Each target can be changed once per batch and must match the record kind.');
        }
        if ($existing && $existing->revision !== (int) $operation['revision']) {
            throw ValidationException::withMessages(['revision' => $targetKey.' changed. Its current revision is '.$existing->revision.'. Fetch the record before retrying.']);
        }
        if ($action === 'update' && $existing->trashed()) {
            ProposalTypes::invalid('Restore the record before editing it.');
        }
        if (isset($operation['ref']) && isset($resolved[$operation['ref']])) {
            ProposalTypes::invalid('Each batch ref must be unique.');
        }

        $before = $existing ? $this->context->snapshot($existing, true) : null;
        $record = match ($action) {
            'create', 'update' => $this->writeRecord($world, $author, $operation, $existing, $resolved, $imagePaths),
            'archive', 'restore' => $this->setArchived($existing, $author, $action === 'archive'),
        };

        return ['key' => $kind.':'.$record->id, 'kind' => $kind, 'action' => $action, 'ref' => $operation['ref'] ?? null, 'before' => $before];
    }

    private function writeRecord(World $world, User $author, array $operation, ?Model $existing, array $resolved, array &$imagePaths): Model
    {
        $kind = $operation['kind'];
        $fields = $this->fields->prepare($world, $kind, $operation['fields'], $existing, $resolved);
        if ($kind === 'map' && ! empty($operation['clear_image'])) {
            $fields['image_path'] = null;
        }
        if (isset($operation['image_base64'])) {
            $fields = array_replace($fields, $this->storeMapImage($operation['image_base64'], $imagePaths));
        }

        return $this->records->save($world, $author, $kind, $fields, $existing);
    }

    private function setArchived(Model $record, User $author, bool $archived): Model
    {
        $record->setArchived($archived, $author->id, $record->revision);

        return $record->refresh();
    }

    private function storeMapImage(string $base64, array &$imagePaths): array
    {
        $bytes = base64_decode($base64, true);
        $image = $bytes !== false && strlen($bytes) <= self::MAX_IMAGE_BYTES ? @getimagesizefromstring($bytes) : false;
        $extension = match ($image[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', default => null,
        };
        if (! $extension || min($image[0], $image[1]) < 100 || max($image[0], $image[1]) > 16000) {
            ProposalTypes::invalid('Supply a JPEG, PNG or WebP image up to 12 MiB and from 100 to 16000 pixels in each dimension.');
        }
        $path = 'studio-maps/'.Str::uuid().'.'.$extension;
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new RuntimeException('The map image could not be saved.');
        }
        $imagePaths[] = $path;

        return ['image_path' => $path, 'width_px' => $image[0], 'height_px' => $image[1]];
    }

    private function lockedRecord(World $world, string $key): Model
    {
        $record = $this->context->target($world, $key, true);

        return $record->newQuery()->withTrashed()->lockForUpdate()->findOrFail($record->id);
    }

    private function canonicalInput(array $input): array
    {
        if (! array_is_list($input)) {
            ksort($input);
        }

        return array_map(fn ($field) => is_array($field) ? $this->canonicalInput($field) : $field, $input);
    }

    private function summarise(array $change): array
    {
        $snapshot = $change['after'];

        return [
            'key' => $change['key'], 'ref' => $change['ref'], 'action' => $change['action'],
            'revision' => $snapshot['revision'], 'name' => $snapshot['name'] ?? $snapshot['title'] ?? $snapshot['label'],
        ];
    }

    private function receipt(World $world, WorldWriteBatch $batch): array
    {
        return [
            'batch_id' => $batch->id,
            'title' => $batch->title,
            'state' => $batch->reversed_at ? 'undone' : 'saved',
            'activity_url' => route('studio.world.activity', $world),
            'records' => array_map(fn (array $change) => [
                'id' => 'world:'.$world->id.'/'.$change['key'],
                'target' => $change['key'],
                'ref' => $change['ref'],
                'revision' => $change['revision'],
                'action' => $change['action'],
                'url' => $this->context->url($world, $change['key']),
            ], $batch->summary),
        ];
    }
}
