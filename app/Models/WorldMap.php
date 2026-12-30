<?php

namespace App\Models;

use App\Enums\AtlasLayoutStatus;
use App\Enums\AtlasProposalStatus;
use App\Enums\AtlasTemplate;
use App\Enums\MapKind;
use App\Enums\MapVersionKind;
use App\Models\Concerns\ArchivesStudioRecords;
use App\Models\Concerns\RevisesWorldRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class WorldMap extends Model
{
    use ArchivesStudioRecords, RevisesWorldRecord;

    protected $table = 'studio_world_maps';

    /** Pins the generator build that drew the saved state, so a later engine release can be told apart. */
    public const ATLAS_ENGINE = 'atlas-2';

    protected $fillable = ['kind', 'title', 'image_path', 'width_px', 'height_px', 'width_units', 'unit', 'pins', 'journey', 'notes_md', 'atlas_definition', 'atlas_state', 'atlas_engine', 'atlas_source'];

    // Kept out of toArray() so MCP reads and world-context snapshots do not carry the generator state.
    protected $hidden = ['atlas_definition', 'atlas_state'];

    protected function casts(): array
    {
        return ['kind' => MapKind::class, 'atlas_definition' => 'array', 'atlas_state' => 'array', 'pins' => 'array', 'journey' => 'array', 'width_units' => 'float', 'width_px' => 'integer', 'height_px' => 'integer', 'revision' => 'integer'];
    }

    public static function createAtlas(World $world, string $title, AtlasTemplate $template, ?string $seed, int $authorId): self
    {
        $map = $world->maps()->create([
            'kind' => MapKind::Atlas, 'title' => $title, 'pins' => [], 'journey' => [],
            'atlas_definition' => $template->definition($title, $seed), 'atlas_engine' => self::ATLAS_ENGINE,
        ]);
        $map->captureVersion($authorId, MapVersionKind::Build);

        return $map;
    }

    /** For a definition built elsewhere, such as an imported world, with an optional saved state and no image yet. */
    public static function importAtlas(World $world, string $title, array $definition, ?array $state, int $authorId): self
    {
        $map = $world->maps()->create([
            'kind' => MapKind::Atlas, 'title' => $title, 'pins' => [], 'journey' => [],
            'atlas_definition' => $definition, 'atlas_state' => $state, 'atlas_engine' => self::ATLAS_ENGINE,
        ]);
        $map->captureVersion($authorId, MapVersionKind::Build);

        return $map;
    }

    /** A map compiled from the world's own records; `$source` is the geography fingerprint it was built from. */
    public static function buildFromWorld(World $world, string $title, array $definition, string $source, int $authorId, ?AtlasReadingSet $readingSet = null): self
    {
        $map = $world->maps()->create([
            'kind' => MapKind::Atlas, 'title' => $title, 'pins' => [], 'journey' => [],
            'atlas_definition' => $definition, 'atlas_source' => $source, 'atlas_engine' => self::ATLAS_ENGINE,
        ]);
        $map->captureVersion($authorId, MapVersionKind::Build, $readingSet);

        return $map;
    }

    /** A retained version owns the generator inputs. Cache its packed land mask once. */
    public function surfaceBaseline(int $revision): array
    {
        $version = $this->versions()->where('revision', $revision)->firstOrFail();
        $snapshot = $version->snapshot;
        $definition = $snapshot['atlas_definition'] ?? [];
        $land = collect($definition['anchors']['landmasses'] ?? [])->where('realm', 'surface')->keyBy('id');
        if ($land->isEmpty() || ($definition['kind'] ?? null) !== 'multi-realm') {
            throw ValidationException::withMessages(['conflict' => 'Choose a revision with a generated surface.']);
        }

        $disk = Storage::disk('local');
        $signature = hash('sha256', json_encode([$definition, $snapshot['atlas_state']], JSON_THROW_ON_ERROR));
        $path = "atlas-baselines/{$this->id}/{$version->id}-{$signature}.bin";
        $mask = $disk->get($path);
        if ($mask === null) {
            $mask = $this->surfaceMask($definition, $snapshot['atlas_state']);
            if (strlen($mask) !== 81920 || ! $disk->put($path, $mask)) {
                throw new RuntimeException('Could not preserve the approved atlas surface.');
            }
        }

        return ['revision' => $revision, 'land' => $land->all(), 'state' => $snapshot['atlas_state'],
            'seed' => $definition['seed'], 'mask' => base64_encode($mask), 'hash' => hash('sha256', $mask)];
    }

    private function surfaceMask(array $definition, ?array $state): string
    {
        $process = new Process([config('studio.node_binary'), resource_path('atlas/surface.mjs')], base_path());
        $process->setInput(json_encode(['atlas_definition' => $definition, 'atlas_state' => $state], JSON_THROW_ON_ERROR))->mustRun();

        return $process->getOutput();
    }

    public function editorDefinition(): array
    {
        $definition = $this->atlas_definition;
        $approval = $definition['rules']['baseline'] ?? null;
        if ($approval !== null) {
            try {
                $baseline = $this->surfaceBaseline($approval['revision']);
                if ($baseline['hash'] === $approval['hash']) {
                    $definition['rules']['baseline']['mask'] = $baseline['mask'];
                }
            } catch (\Exception $exception) {
                report($exception);
            }
        }

        return $definition;
    }

    /**
     * Replaces the definition with one compiled from the world as it is now. The saved state is kept:
     * places keep their ids, so an author's moved anchors, locks and paint still apply to them.
     * The image is cleared so the editor draws and saves the new map when it next opens.
     */
    public function rebuildFromWorld(array $definition, string $source, int $expectedRevision, int $authorId, ?array $baseline = null, ?AtlasReadingSet $readingSet = null): void
    {
        if (! $this->isBuiltFromWorld()) {
            throw new RuntimeException('Only a map built from the world can be rebuilt from it.');
        }
        $state = $this->atlas_state;
        if ($state && isset($definition['rules']['topology'])) {
            $charts = collect($definition['realms'])->keyBy('id');
            $editable = $charts->where('editable', true)->keys()->all();
            $removed = array_diff(array_keys($state['edits'] ?? []), $editable);
            foreach ($removed as $chart) {
                if (! empty($state['edits'][$chart])) {
                    throw ValidationException::withMessages(['conflict' => 'An edited layer is missing from the new geography. Draw a separate layout to keep the existing edits.']);
                }
                unset($state['edits'][$chart]);
            }
            foreach ($editable as $chart) {
                $state['edits'][$chart] ??= [];
            }
            if (! $charts->has($state['view']['realm'] ?? '')) {
                $state['view'] = ['realm' => $charts->keys()->first(), 'roll' => false];
            }
        }
        if ($baseline !== null) {
            $approval = $this->atlas_definition['rules']['baseline'] ?? null;
            if (($approval['revision'] ?? null) === $baseline['revision'] && $approval['hash'] !== $baseline['hash']) {
                throw ValidationException::withMessages(['conflict' => 'The approved surface could not be verified. The current revision was kept.']);
            }
            $state ??= $baseline['state'];
            if (hash('sha256', $this->surfaceMask($definition, $state)) !== $baseline['hash']) {
                throw ValidationException::withMessages(['conflict' => 'This update would change approved land or water. Choose the current revision to retain later surface edits. The current revision was kept.']);
            }
        }
        $this->revise(['atlas_definition' => $definition, 'atlas_engine' => self::ATLAS_ENGINE, 'atlas_state' => $state, 'atlas_source' => $source, 'image_path' => null], $expectedRevision, fn ($saved) => $saved->captureVersion($authorId, MapVersionKind::Build, $readingSet));
    }

    public function isBuiltFromWorld(): bool
    {
        return $this->isAtlas() && $this->atlas_source !== null;
    }

    /** Every compiled projection can be frozen, including charts with no dry land. */
    public function canBeEstablished(): bool
    {
        return $this->isBuiltFromWorld() && ($this->atlas_definition['kind'] ?? null) === 'multi-realm'
            && ($this->hasProjections() || collect($this->atlas_definition['anchors']['landmasses'] ?? [])->contains('realm', 'surface'));
    }

    public function hasProjections(): bool
    {
        return isset($this->atlas_definition['rules']['topology']);
    }

    public function isAtlas(): bool
    {
        return $this->kind === MapKind::Atlas;
    }

    /**
     * Stores the editor's PNG as the map image and revises the state with it; returns the new revision.
     * A city map also sends the layout it drew, kept beside the PNG so each image has its own.
     */
    public function saveAtlas(array|string $state, int $expectedRevision, UploadedFile $preview, int $authorId, ?string $layout = null): int
    {
        if (! $this->isAtlas()) {
            throw new RuntimeException('Only an atlas map holds generator state.');
        }
        $path = $preview->store('studio-maps', 'local');
        if (! $path) {
            throw new RuntimeException('The map image could not be saved.');
        }
        try {
            if ($layout !== null && ! Storage::disk('local')->put(self::layoutPath($path), $layout)) {
                throw new RuntimeException('The map layout could not be saved.');
            }
            [$width, $height] = getimagesize(Storage::disk('local')->path($path));
            $this->revise([
                'atlas_state' => is_string($state) ? json_decode($state, true, 512, JSON_THROW_ON_ERROR) : $state,
                'atlas_engine' => self::ATLAS_ENGINE, 'image_path' => $path, 'width_px' => $width, 'height_px' => $height,
            ], $expectedRevision, fn ($saved) => $saved->captureVersion($authorId, MapVersionKind::Edit));
        } catch (Throwable $exception) {
            // Earlier images are never removed: older versions still point at them.
            Storage::disk('local')->delete([$path, self::layoutPath($path)]);
            throw $exception;
        }

        return $this->refresh()->revision;
    }

    /** What the current image shows, as the editor described it, or null when it sent none. */
    public function layout(): ?array
    {
        $path = $this->image_path ? self::layoutPath($this->image_path) : null;
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return json_decode(Storage::disk('local')->get($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function layoutPath(string $imagePath): string
    {
        return Str::beforeLast($imagePath, '.').'.layout.json';
    }

    public function world(): BelongsTo
    {
        return $this->belongsTo(World::class);
    }

    public function currentVersion(): ?MapVersion
    {
        return $this->versions()->where('revision', $this->revision)->first();
    }

    public function versions(): HasMany
    {
        return $this->hasMany(MapVersion::class)->orderByDesc('revision');
    }

    /**
     * Returns an atlas to what a retained revision drew, as a new revision. Later revisions stay
     * in history. Titles, pins and notes are the author's current writing and are kept.
     */
    public function restoreVersion(MapVersion $version, int $expectedRevision, int $authorId): void
    {
        if (! $this->isAtlas() || $version->world_map_id !== $this->id || ($version->snapshot['kind'] ?? null) !== MapKind::Atlas->value) {
            throw new RuntimeException('Only a revision of this atlas can be restored.');
        }
        $fields = collect(['atlas_definition', 'atlas_state', 'atlas_source', 'atlas_engine', 'image_path', 'width_px', 'height_px'])
            ->mapWithKeys(fn (string $field): array => [$field => $version->snapshot[$field] ?? null])->all();
        // A frozen revision restores to the same frozen foundation; a legacy one stays legacy.
        $this->revise($fields, $expectedRevision, fn ($saved) => $saved->captureVersion($authorId, MapVersionKind::Restore, restoredRevision: $version->revision, manifest: $version->manifest));
    }

    /**
     * Makes an accepted proposal the atlas: the candidate foundation's own definition and state,
     * with the foundation's surface render as the map's picture. The proposal is decided in the
     * same transaction, so a map change and an undecided proposal cannot disagree.
     */
    public function acceptProposal(AtlasProposal $proposal, array $manifest, string $imagePath, int $authorId): void
    {
        if (! $proposal->canBeAccepted($this)) {
            throw ValidationException::withMessages(['conflict' => 'The map changed after these places were checked. Check for new geography again.']);
        }
        $this->revise($this->foundationFields($manifest, $proposal->source, $imagePath), $proposal->parent_revision, function ($saved) use ($proposal, $authorId): void {
            $saved->captureVersion($authorId, MapVersionKind::Addition, $proposal->readingSet, manifest: $proposal->candidate_manifest, proposalId: $proposal->id);
            $proposal->decide(AtlasProposalStatus::Accepted, $authorId);
        });
    }

    /**
     * Makes a revision drawn before foundations existed the established atlas: its geography as
     * today's engine draws it, frozen, so new records are placed around it. The revision may be
     * the current one or an earlier one; either way the result is a new revision.
     */
    public function establishVersion(MapVersion $version, string $manifestHash, array $manifest, string $imagePath, int $expectedRevision, int $authorId): void
    {
        if ($version->world_map_id !== $this->id || $version->manifest !== null) {
            throw new RuntimeException('Only a revision of this atlas without its own foundation can be established.');
        }
        $this->revise($this->foundationFields($manifest, $version->snapshot['atlas_source'] ?? null, $imagePath), $expectedRevision, fn ($saved) => $saved->captureVersion(
            $authorId, MapVersionKind::Establish, $version->readingSet, restoredRevision: $version->revision, manifest: $manifestHash,
        ));
    }

    /** Replaces the established atlas with a layout drawn beside it. The replaced map stays in history. */
    public function chooseLayout(AtlasLayout $layout, array $manifest, string $imagePath, int $expectedRevision, int $authorId): void
    {
        if ($layout->world_map_id !== $this->id || ! $layout->isReady()) {
            throw ValidationException::withMessages(['conflict' => 'This layout is no longer available.']);
        }
        $this->revise($this->foundationFields($manifest, $layout->source, $imagePath), $expectedRevision, function ($saved) use ($layout, $authorId): void {
            $saved->captureVersion($authorId, MapVersionKind::Layout, $layout->readingSet, manifest: $layout->manifest);
            $layout->forceFill(['status' => AtlasLayoutStatus::Chosen, 'chosen_revision' => $saved->revision])->save();
        });
    }

    /** The atlas fields of a frozen foundation, with its surface render as the map's picture. */
    private function foundationFields(array $manifest, ?string $source, string $imagePath): array
    {
        [$width, $height] = getimagesize(Storage::disk('local')->path($imagePath));

        return [
            'atlas_definition' => $manifest['definition'], 'atlas_state' => $manifest['state'], 'atlas_source' => $source,
            'atlas_engine' => self::ATLAS_ENGINE, 'image_path' => $imagePath, 'width_px' => $width, 'height_px' => $height,
        ];
    }

    /** The frozen foundation the current revision is drawn from, if it has one. */
    public function currentManifest(): ?string
    {
        return $this->currentVersion()?->manifest;
    }

    public function captureVersion(int $author, ?MapVersionKind $kind = null, ?AtlasReadingSet $readingSet = null, ?int $restoredRevision = null, ?string $manifest = null, ?int $proposalId = null): void
    {
        $this->refresh();
        $this->versions()->create([
            'revision' => $this->revision, 'kind' => $kind, 'reading_set_id' => $readingSet?->id, 'restored_revision' => $restoredRevision,
            'manifest' => $manifest, 'proposal_id' => $proposalId,
            'snapshot' => $this->only($this->getFillable()), 'created_by' => $author, 'created_at' => now(),
        ]);
    }

    protected function afterArchiveChange(int $authorId): void
    {
        $this->captureVersion($authorId, MapVersionKind::Archive);
    }

    public function journeyLegs(): array
    {
        $pins = collect($this->pins)->keyBy('key');
        $legs = [];
        foreach (array_slice($this->journey, 1, null, true) as $index => $key) {
            $from = $pins->get($this->journey[$index - 1]);
            $to = $pins->get($key);
            if (! $from || ! $to) {
                continue;
            }
            $distance = $this->width_units ? hypot(($to['x'] - $from['x']) / 100, ($to['y'] - $from['y']) / 100 * $this->height_px / $this->width_px) * $this->width_units : null;
            $legs[] = ['from' => $from['name'], 'to' => $to['name'], 'distance' => $distance];
        }

        return $legs;
    }
}
