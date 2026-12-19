<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A deterministic picture of one realm of a map revision, rendered from a stored foundation.
 * `approximate` marks a revision replayed with a newer engine than the one that drew it.
 */
class MapVersionPreview extends Model
{
    protected $table = 'studio_map_version_previews';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'approximate' => 'boolean', 'created_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Map previews are retained.'));
    }
}
