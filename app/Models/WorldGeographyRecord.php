<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the atlas extraction read from one world record: places, facts and issues, each with its quote. */
class WorldGeographyRecord extends Model
{
    public const READ = 'read';

    public const FAILED = 'failed';

    protected $table = 'studio_world_geography_records';

    protected $fillable = ['record_key', 'fingerprint', 'status', 'extraction', 'contract', 'model', 'passes', 'cost', 'error', 'read_at'];

    protected function casts(): array
    {
        return ['extraction' => 'array', 'passes' => 'integer', 'cost' => 'float', 'read_at' => 'immutable_datetime'];
    }

    public function world(): BelongsTo
    {
        return $this->belongsTo(World::class);
    }

    public function scopeRead(Builder $query): void
    {
        $query->where('status', self::READ);
    }

    public function isRead(): bool
    {
        return $this->status === self::READ;
    }
}
