<?php

namespace App\Models;

use App\Enums\AtlasTemplate;
use App\Enums\MapKind;
use App\Models\Concerns\ArchivesStudioRecords;
use App\Models\Concerns\RevisesWorldRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class WorldMap extends Model
{
    use ArchivesStudioRecords, RevisesWorldRecord;

    protected $table = 'studio_world_maps';

    /** Pins the generator build that drew the saved state, so a later engine release can be told apart. */
    public const ATLAS_ENGINE = 'atlas-1';

    protected $fillable = ['kind', 'title', 'image_path', 'width_px', 'height_px', 'width_units', 'unit', 'pins', 'journey', 'notes_md', 'atlas_definition', 'atlas_state', 'atlas_engine'];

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
        $map->captureVersion($authorId);

        return $map;
    }

    /** For a definition built elsewhere, such as an imported world, with an optional saved state and no image yet. */
    public static function importAtlas(World $world, string $title, array $definition, ?array $state, int $authorId): self
    {
        $map = $world->maps()->create([
            'kind' => MapKind::Atlas, 'title' => $title, 'pins' => [], 'journey' => [],
            'atlas_definition' => $definition, 'atlas_state' => $state, 'atlas_engine' => self::ATLAS_ENGINE,
        ]);
        $map->captureVersion($authorId);

        return $map;
    }

    public function isAtlas(): bool
    {
        return $this->kind === MapKind::Atlas;
    }

    /** Stores the editor's PNG as the map image and revises the state with it; returns the new revision. */
    public function saveAtlas(array|string $state, int $expectedRevision, UploadedFile $preview, int $authorId): int
    {
        if (! $this->isAtlas()) {
            throw new RuntimeException('Only an atlas map holds generator state.');
        }
        $path = $preview->store('studio-maps', 'local');
        if (! $path) {
            throw new RuntimeException('The map image could not be saved.');
        }
        try {
            [$width, $height] = getimagesize(Storage::disk('local')->path($path));
            $this->revise([
                'atlas_state' => is_string($state) ? json_decode($state, true, 512, JSON_THROW_ON_ERROR) : $state,
                'atlas_engine' => self::ATLAS_ENGINE, 'image_path' => $path, 'width_px' => $width, 'height_px' => $height,
            ], $expectedRevision, fn ($saved) => $saved->captureVersion($authorId));
        } catch (Throwable $exception) {
            // Earlier images are never removed: older versions still point at them.
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return $this->refresh()->revision;
    }

    public function versions(): HasMany
    {
        return $this->hasMany(MapVersion::class)->orderByDesc('revision');
    }

    public function captureVersion(int $author): void
    {
        $this->refresh();
        $this->versions()->create(['revision' => $this->revision, 'snapshot' => $this->only($this->getFillable()), 'created_by' => $author, 'created_at' => now()]);
    }

    protected function afterArchiveChange(int $authorId): void
    {
        $this->captureVersion($authorId);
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
