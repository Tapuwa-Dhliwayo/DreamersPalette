<?php

namespace App\Models;

use App\Enums\MapVersionKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class MapVersion extends Model
{
    protected $table = 'studio_map_versions';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'revision' => 'integer', 'kind' => MapVersionKind::class, 'reading_set_id' => 'integer', 'restored_revision' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    public function map(): BelongsTo
    {
        return $this->belongsTo(WorldMap::class, 'world_map_id')->withTrashed();
    }

    public function previews(): HasMany
    {
        return $this->hasMany(MapVersionPreview::class, 'map_version_id');
    }

    public function readingSet(): BelongsTo
    {
        return $this->belongsTo(AtlasReadingSet::class, 'reading_set_id');
    }

    /** What created this revision, as the history names it. */
    public function origin(): string
    {
        return match ($this->kind) {
            MapVersionKind::Build => 'Built from the records',
            MapVersionKind::Edit => 'Saved in the editor',
            MapVersionKind::Archive => 'Archive changed',
            MapVersionKind::Restore => 'Restored from revision '.$this->restored_revision,
            MapVersionKind::Addition => 'New places added',
            MapVersionKind::Establish => 'Established from revision '.$this->restored_revision,
            MapVersionKind::Layout => 'New layout chosen',
            null => 'Saved',
        };
    }

    /** Saved before revisions recorded what made them; anything rendered for it now is a replay. */
    public function isLegacy(): bool
    {
        return $this->kind === null;
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Map versions are retained.'));
        static::deleting(fn () => throw new LogicException('Map versions are retained.'));
    }
}
