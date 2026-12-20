<?php

namespace App\Models;

use App\Enums\AtlasLayoutStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Another drawing of the whole world, kept beside the established atlas until the author chooses or discards it. */
class AtlasLayout extends Model
{
    protected $table = 'studio_atlas_layouts';

    protected $fillable = ['world_id', 'world_map_id', 'seed', 'reading_set_id', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['status' => AtlasLayoutStatus::class, 'realms' => 'array', 'chosen_revision' => 'integer'];
    }

    public function map(): BelongsTo
    {
        return $this->belongsTo(WorldMap::class, 'world_map_id');
    }

    public function readingSet(): BelongsTo
    {
        return $this->belongsTo(AtlasReadingSet::class, 'reading_set_id');
    }

    public function scopeKept(Builder $query): void
    {
        $query->whereIn('status', array_filter(AtlasLayoutStatus::cases(), fn (AtlasLayoutStatus $status) => $status->isKept()));
    }

    public function isReady(): bool
    {
        return $this->status === AtlasLayoutStatus::Ready && $this->manifest !== null;
    }

    public function discard(): void
    {
        $this->forceFill(['status' => AtlasLayoutStatus::Discarded])->save();
    }
}
