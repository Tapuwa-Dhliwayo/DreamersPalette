<?php

namespace App\Services\Worldbuilding;

use App\Models\ExternalWorldCapability;
use App\Models\ExternalWorldGrant;
use App\Models\MagicDecision;
use App\Models\MagicVariationMode;
use App\Models\Manuscript;
use App\Models\NamingConvention;
use App\Models\User;
use App\Models\World;
use App\Models\WorldEntryType;
use App\Models\WorldWriteBatch;
use App\Services\Exchange\AccountAccess;
use App\Services\Exchange\ExternalMaterialUnavailable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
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
        private WorldBookWrites $books,
    ) {}

    public function specification(User $author, ?int $worldId): array
    {
        $this->access->assertConnected($author);
        if ($worldId === null) {
            return [
                'can_create_world' => $this->canCreateWorld($author),
                'create_world' => ['world_id' => null, 'operations' => [['kind' => 'world', 'action' => 'create', 'fields' => ['name' => 'World name', 'description' => 'Optional world description']]]],
                'access_url' => route('account.connections'),
            ];
        }
        $world = $this->authorisedWorld($author, $worldId, includeArchived: true);
        $entryTypes = WorldEntryType::orderBy('id')->get(['id', 'key', 'name']);

        return [
            'world' => ['id' => 'world:'.$world->id, 'target' => 'world:'.$world->id, 'name' => $world->name, 'description' => $world->description, 'revision' => $world->revision, 'archived' => $world->trashed(), 'url' => $this->worldUrl($world)],
            'operations' => ['create', 'update', 'archive', 'restore'],
            'batch' => 'Operations run in order and save together. Use a new UUID for each batch; reuse it only to retry the same input. Create operations can define a ref, such as elf, and later reference fields can use @elf. Updates, archives and restores use a target like entry:12 and the revision from fetch. Update fields are a patch; supplied arrays replace their contents except nested children, which merge unless children_mode is replace.',
            'record_kinds' => collect(WorldWriteFields::kinds())->mapWithKeys(fn (string $kind) => [
                $kind => [
                    'actions' => match ($kind) {
                        'book' => ['update'], 'world' => ['update', 'archive', 'restore'], default => ['create', 'update', 'archive', 'restore']
                    },
                    'required_on_create' => array_values(array_unique(array_filter([
                        ProposalTypes::definitions()[$kind]['title'] ?? null,
                        ...WorldWriteFields::required($kind),
                    ]))),
                    'fields' => WorldWriteFields::rules($kind),
                    'example_fields' => ProposalTypes::examples()[$kind] ?? [],
                ],
            ])->all(),
            'entry_types' => $entryTypes->toArray(),
            'atlas_authoring' => [
                'applies_to' => ['kind' => 'entry', 'type_id' => $entryTypes->firstWhere('key', 'location')?->id],
                'write_in' => 'Put confirmed geography in the location entry’s notes_md or a clearly worded relationship. On updates, preserve existing canon and use names from the world catalogue.',
                'describe' => [
                    'continent_or_region' => 'Name the world or parent land, a stated latitude or direction, and relative size where known. Name any land bridge, coastline or barrier that defines its shape.',
                    'settlement' => 'Name the containing region or kingdom and a nearby named reference. Specify which side, shore or route the settlement is on if established.',
                    'island_or_water' => 'Name the surrounding water or enclosing land, which shores it lies between or off, and whether islands are separate or connected.',
                    'sky_or_underground' => 'Name the surface place it lies above or below. Distinguish the formation itself from an entrance or a route, and say whether it is a chain, cluster or body of water if established.',
                ],
                'example' => 'The Free Ports lie in Wanderer’s Deep between Varnesh and Thessara. Stormrest lies west of Freehaven. The ports stand on separate islands across a navigable channel.',
                'open_details' => 'An omitted direction, size or shape can stay open. Ask one focused question if the choice matters to the author’s requested placement. Save a suggestion as canon only with the author’s approval.',
                'after_saving' => 'Summarise the specific geography saved and any material placement detail the author left open. The Atlas reads the saved world records separately. Review its report before saying how the location was placed.',
                'atlas_url' => $this->atlasUrl($world),
            ],
            'magic_decisions' => MagicDecision::orderBy('id')->get(['id', 'key', 'name'])->toArray(),
            'child_states' => ['Use in a parent update for arcs, alignment charts and magic systems.', ['collection' => 'beats | placements | rules | cases', 'id' => 'child id', 'revision' => 'child revision', 'action' => 'archive | restore']],
            'calendar_date' => ['Use on an event with calendar_id. Send null to remove the date.', ['year' => 1, 'month' => 1, 'day' => 1]],
            'can_edit_personal_naming' => ExternalWorldCapability::allows($author, ExternalWorldCapability::EDIT_PERSONAL_NAMING),
            'naming_scope' => 'Create world conventions by default. Set personal=true only to create a personal convention, with separate personal naming access.',
            'books' => $world->trashed() ? [] : $this->books->available($world, $author),
            'book_actions' => 'Use kind book, action update and target book:ID. Supply fields.action from the book rules. Share the book in External access first. See fetch(world:ID/book:ID) for references and rule adjustments. Use mode_id 0 to remove an adjustment.',
            'magic_variation_modes' => MagicVariationMode::orderBy('id')->get(['id', 'key', 'name'])->toArray(),
            'map_images' => 'On a map create or update, pass image_base64 as an operation property. Supply raw base64 for a JPEG, PNG or WebP image up to 12 MiB, from 100 to 16000 pixels in each dimension. Pass clear_image=true to remove the current image.',
        ];
    }

    public function apply(User $author, array $input): array
    {
        if (empty($input['world_id'])) {
            return $this->createWorld($author, $input);
        }

        $imagePaths = [];
        try {
            return DB::transaction(function () use ($author, $input, &$imagePaths): array {
                $world = $this->authorisedWorld($author, (int) $input['world_id'], lock: true, includeArchived: true);
                $client = ExternalWorldGrant::clientId($author);
                $hash = hash('sha256', json_encode($this->canonicalInput($input), JSON_THROW_ON_ERROR));
                $prior = $world->writeBatches()->where('client_id', $client)->where('request_id', $input['request_id'])->first();
                if ($prior) {
                    if (! hash_equals($prior->request_hash, $hash)) {
                        ProposalTypes::invalid('This request_id already belongs to a different batch. Use a new UUID for a new change.');
                    }

                    return $this->receipt($world, $prior);
                }

                if ($world->trashed() && (count($input['operations']) !== 1 || $input['operations'][0]['kind'] !== 'world' || $input['operations'][0]['action'] !== 'restore')) {
                    ProposalTypes::invalid('Restore this world before changing its records.');
                }
                $changes = $this->applyOperations($world, $author, $input['operations'], $imagePaths);

                return $this->receipt($world->refresh(), $this->recordBatch($world, $author, $input, $hash, $changes));
            });
        } catch (Throwable $exception) {
            if ($imagePaths !== []) {
                Storage::disk('local')->delete($imagePaths);
            }

            throw $exception;
        }
    }

    public function undoFromClient(User $author, int $worldId, int $batchId): array
    {
        return DB::transaction(function () use ($author, $worldId, $batchId): array {
            $world = $this->authorisedWorld($author, $worldId, lock: true, includeArchived: true);
            $batch = $world->writeBatches()->where('client_id', ExternalWorldGrant::clientId($author))->findOrFail($batchId);
            $this->undoBatch($world, $author, $batch, shared: true);

            return $this->receipt($world->refresh(), $batch->refresh());
        });
    }

    public function undo(World $world, User $author, int $batchId): void
    {
        DB::transaction(function () use ($world, $author, $batchId): void {
            $world = World::withTrashed()->lockForUpdate()->findOrFail($world->id);
            Gate::forUser($author)->authorize($world->trashed() ? 'restore' : 'update', $world);
            $batch = $world->writeBatches()->findOrFail($batchId);
            $this->undoBatch($world, $author, $batch);
        });
    }

    private function undoBatch(World $world, User $author, WorldWriteBatch $batch, bool $shared = false): void
    {
        if ($batch->reversed_at) {
            return;
        }
        if ($world->trashed() && ! collect($batch->changes)->contains(fn (array $change) => $change['kind'] === 'world' && $change['action'] === 'archive')) {
            ProposalTypes::invalid('Restore the world before undoing changes to its contents.');
        }

        $targets = [];
        foreach ($batch->changes as $change) {
            $record = $this->record($world, $author, $change['key'], lock: true, shared: $shared);
            if ($this->snapshot($world, $record) != $change['after']) {
                ProposalTypes::invalid('A record or one of its linked details has changed since this batch. The newer work was kept.');
            }
            if ($change['before'] === null && ! $record->trashed()) {
                $this->records->requireNoNewLinks($world, $change['key'], $batch->changes);
            }
            if ($record instanceof Manuscript && ! $change['before']['world_id']) {
                $this->requireNoNewBookLinks($world, $record, $batch);
            }
            $targets[$change['key']] = $record;
        }

        foreach (array_reverse($batch->changes) as $change) {
            $record = $targets[$change['key']]->refresh();
            match (true) {
                $record instanceof Manuscript => $this->books->undo($world, $author, $record, $change['before']),
                default => $this->records->restore($change['kind'], $record, $change['before'], $author),
            };
        }
        $batch->update(['reversed_at' => now()]);
    }

    private function requireNoNewBookLinks(World $world, Manuscript $book, WorldWriteBatch $batch): void
    {
        $keys = array_column($batch->changes, 'key');
        foreach (['arc' => $world->arcs(), 'knowledge' => $world->knowledge()] as $kind => $records) {
            $ids = collect($keys)->filter(fn ($key) => str_starts_with($key, $kind.':'))->map(fn ($key) => (int) explode(':', $key)[1])->all();
            if ($records->where('manuscript_id', $book->id)->whereNotIn('id', $ids)->exists()) {
                ProposalTypes::invalid('New arcs or reveals link to this book. Remove those links before undoing the attachment.');
            }
        }
    }

    private function createWorld(User $author, array $input): array
    {
        $operation = $input['operations'][0];
        if (count($input['operations']) !== 1 || $operation['kind'] !== 'world' || $operation['action'] !== 'create') {
            ProposalTypes::invalid('To create a world, send a single world create operation without world_id.');
        }

        return DB::transaction(function () use ($author, $input, $operation): array {
            $this->access->assertConnected($author);
            $client = ExternalWorldGrant::clientId($author);
            if (! $client || Gate::forUser($author)->denies('create', World::class)) {
                throw new ExternalMaterialUnavailable;
            }
            $creationGrant = $author->externalWorldCapabilities()->where('client_id', $client)->where('capability', ExternalWorldCapability::CREATE_WORLD)->lockForUpdate()->first();
            if (! $creationGrant) {
                ProposalTypes::invalid('Allow this app to create worlds in '.route('account.connections').'.');
            }
            $hash = hash('sha256', json_encode($this->canonicalInput($input), JSON_THROW_ON_ERROR));
            $prior = WorldWriteBatch::where('user_id', $author->id)->where('client_id', $client)->where('request_id', $input['request_id'])->first();
            if ($prior) {
                if (! hash_equals($prior->request_hash, $hash)) {
                    ProposalTypes::invalid('This request_id already belongs to a different batch. Use a new UUID for a new change.');
                }
                $world = $this->authorisedWorld($author, $prior->world_id, includeArchived: true);

                return $this->receipt($world, $prior);
            }

            $world = World::createFor($author, WorldWriteFields::simple('world', $operation['fields'], creating: true));
            $author->externalWorldGrants()->firstOrCreate(['client_id' => $client, 'world_id' => $world->id]);
            $change = [
                'key' => 'world:'.$world->id, 'kind' => 'world', 'action' => 'create',
                'ref' => $operation['ref'] ?? null, 'before' => null, 'after' => $this->snapshot($world, $world),
            ];

            return $this->receipt($world, $this->recordBatch($world, $author, $input, $hash, [$change]));
        });
    }

    private function canCreateWorld(User $author): bool
    {
        return Gate::forUser($author)->allows('create', World::class)
            && ExternalWorldCapability::allows($author, ExternalWorldCapability::CREATE_WORLD);
    }

    private function recordBatch(World $world, User $author, array $input, string $hash, array $changes): WorldWriteBatch
    {
        $client = ExternalWorldGrant::clientId($author);

        return $world->writeBatches()->create([
            'user_id' => $author->id, 'client_id' => $client, 'client_name' => Passport::client()->findOrFail($client)->name,
            'request_id' => $input['request_id'], 'request_hash' => $hash, 'title' => $input['title'],
            'summary' => array_map($this->summarise(...), $changes), 'changes' => $changes,
        ]);
    }

    private function authorisedWorld(User $author, int $worldId, bool $lock = false, bool $includeArchived = false): World
    {
        $this->access->assertConnected($author);
        $client = ExternalWorldGrant::clientId($author);
        $world = World::whereKey($worldId)->when($includeArchived, fn ($query) => $query->withTrashed())->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $client || ! $world || Gate::forUser($author)->denies($world->trashed() ? 'restore' : 'update', $world)) {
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
        if (count($operations) > 1 && collect($operations)->contains(fn (array $operation) => $operation['kind'] === 'world' && in_array($operation['action'], ['archive', 'restore'], true))) {
            ProposalTypes::invalid('Archive or restore the world in a separate batch.');
        }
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
            $change['after'] = $this->snapshot($world, $this->record($world, $author, $key));
        }

        return array_values($changes);
    }

    private function applyOperation(World $world, User $author, array $operation, array $resolved, array $changes, array &$imagePaths): array
    {
        $action = $operation['action'];
        $kind = $operation['kind'];
        $targetKey = $operation['target'] ?? null;
        if (($kind === 'world' && $action === 'create') || ($kind === 'book' && $action !== 'update')) {
            ProposalTypes::invalid('Use a standalone operation for a world archive or restore. Books support only update here.');
        }
        $existing = $targetKey ? $this->record($world, $author, $targetKey, lock: true) : null;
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

        $before = $existing ? $this->snapshot($world, $existing) : null;
        $record = match ($action) {
            'create', 'update' => $this->writeRecord($world, $author, $operation, $existing, $resolved, $imagePaths),
            'archive', 'restore' => $this->setArchived($existing, $author, $action === 'archive'),
        };

        return ['key' => $kind.':'.$record->id, 'kind' => $kind, 'action' => $action, 'ref' => $operation['ref'] ?? null, 'before' => $before];
    }

    private function writeRecord(World $world, User $author, array $operation, ?Model $existing, array $resolved, array &$imagePaths): Model
    {
        $kind = $operation['kind'];
        if ($existing instanceof Manuscript) {
            $fields = $operation['fields'];
            $target = $fields['target_key'] ?? null;
            if (is_string($target) && str_starts_with($target, '@')) {
                $fields['target_key'] = $resolved[substr($target, 1)] ?? null;
            }

            return $this->books->save($world, $author, $existing, $fields);
        }
        if (in_array($kind, ['world', 'naming'], true)) {
            return $this->saveDetails($world, $author, $kind, $operation['fields'], $existing);
        }
        $fields = $this->fields->prepare($world, $kind, $operation['fields'], $existing, $resolved);
        if ($kind === 'map' && ! empty($operation['clear_image'])) {
            if ($existing?->isAtlas()) {
                ProposalTypes::invalid('A generated map is drawn by the atlas editor, so its image cannot be cleared here.');
            }
            $fields['image_path'] = null;
        }
        if ($kind === 'map' && $existing?->isAtlas() && (isset($operation['image_base64']) || array_intersect_key($fields, ['width_px' => 1, 'height_px' => 1]))) {
            ProposalTypes::invalid('A generated map is drawn by the atlas editor, so its image and pixel size cannot be changed here.');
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

    private function saveDetails(World $world, User $author, string $kind, array $input, ?Model $record): Model
    {
        $fields = WorldWriteFields::simple($kind, $input, creating: $record === null);
        if ($record) {
            if (array_key_exists('personal', $fields)) {
                ProposalTypes::invalid('Naming scope is selected when the convention is created.');
            }
            $record->revise($fields, $record->revision);

            return $record->refresh();
        }
        $personal = (bool) ($fields['personal'] ?? false);
        if ($personal && ! $this->canEditPersonalNaming($author, lock: true)) {
            ProposalTypes::invalid('Allow this app to edit personal naming in '.route('account.connections').'.');
        }
        $convention = new NamingConvention(Arr::except($fields, ['personal']));
        $convention->user_id = $author->id;
        $convention->world_id = $personal ? null : $world->id;
        $convention->save();

        return $convention->refresh();
    }

    private function record(World $world, User $author, string $key, bool $lock = false, bool $shared = true): Model
    {
        if (str_starts_with($key, 'book:')) {
            return $this->books->target($world, $author, (int) substr($key, 5), $lock, $shared);
        }
        if (str_starts_with($key, 'naming:')) {
            $convention = NamingConvention::withTrashed()->where('user_id', $author->id)
                ->where(fn ($query) => $query->where('world_id', $world->id)->orWhereNull('world_id'))
                ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail((int) substr($key, 7));
            if ($convention->world_id === null && $shared && ! $this->canEditPersonalNaming($author, $lock)) {
                throw new ExternalMaterialUnavailable;
            }

            return $convention;
        }
        $record = $this->context->target($world, $key, true);

        return $lock ? $record->newQuery()->withTrashed()->lockForUpdate()->findOrFail($record->id) : $record;
    }

    private function canEditPersonalNaming(User $author, bool $lock = false): bool
    {
        $client = ExternalWorldGrant::clientId($author);

        return $client && $author->externalWorldCapabilities()->where('client_id', $client)
            ->where('capability', ExternalWorldCapability::EDIT_PERSONAL_NAMING)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first() !== null;
    }

    private function snapshot(World $world, Model $record): array
    {
        return $record instanceof Manuscript
            ? $this->books->snapshot($world, $record)
            : $this->context->snapshot($record, true);
    }

    private function worldUrl(World $world): string
    {
        return $world->trashed() ? route('studio.worlds', ['show' => 'archived']) : route('studio.world', $world);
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
        $atlas = $batch->reversed_at ? [] : $this->atlasReceipt($world, $batch->changes);

        return [
            'batch_id' => $batch->id,
            'title' => $batch->title,
            'state' => $batch->reversed_at ? 'undone' : 'saved',
            'activity_url' => route('studio.world.activity', $world),
            'world_url' => $this->worldUrl($world),
            'records' => array_map(fn (array $change) => [
                'id' => 'world:'.$world->id.'/'.$change['key'],
                'target' => $change['key'],
                'ref' => $change['ref'],
                'revision' => $change['revision'],
                'action' => $change['action'],
                'url' => $world->trashed() ? $this->worldUrl($world) : $this->context->url($world, $change['key']),
            ], $batch->summary),
        ] + $atlas;
    }

    private function atlasReceipt(World $world, array $changes): array
    {
        $entries = collect($changes)->where('kind', 'entry')->whereIn('action', ['create', 'update']);
        if ($entries->isEmpty()) {
            return [];
        }
        $locationType = WorldEntryType::where('key', 'location')->value('id');
        if ($locationType === null) {
            return [];
        }
        $locations = $entries->filter(fn (array $change): bool => (int) ($change['after']['type_id'] ?? 0) === (int) $locationType)
            ->map(function (array $change): array {
                $before = $change['before'] ?? [];
                $after = $change['after'];
                $fields = array_values(array_filter(['name', 'type_id', 'aliases', 'notes_md'], fn (string $field): bool => ($after[$field] ?? null) !== ($before[$field] ?? null)));
                $hasNotes = trim($after['notes_md'] ?? '') !== '';

                return [
                    'target' => $change['key'],
                    'name' => $after['name'],
                    'changed_fields' => $fields,
                    'has_location_notes' => $hasNotes,
                    'suggestion' => $hasNotes ? null : 'The entry has no location notes. If its placement is established, record it in the notes or a relationship to a named place.',
                ];
            })->values()->all();
        if ($locations === []) {
            return [];
        }

        return ['atlas_authoring' => [
            'status' => 'placement_not_checked',
            'locations' => $locations,
            'atlas_url' => $this->atlasUrl($world),
            'next_step' => 'Use the Atlas geography report to review what was read, then build or rebuild the map to see placement.',
        ]];
    }

    private function atlasUrl(World $world): string
    {
        return route('studio.world.maps', ['world' => $world, 'kind' => 'atlas']);
    }
}
