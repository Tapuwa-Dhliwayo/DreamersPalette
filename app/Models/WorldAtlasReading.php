<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorldAtlasReading extends Model
{
    public const ACTIVE = ['queued', 'reading', 'waiting', 'pausing'];

    protected $table = 'studio_world_atlas_readings';

    protected $fillable = ['world_id', 'status', 'worker_token', 'total', 'read', 'attempted_keys', 'failed_keys', 'retry_at'];

    protected function casts(): array
    {
        return [
            'world_id' => 'integer', 'total' => 'integer', 'read' => 'integer', 'attempted_keys' => 'array',
            'failed_keys' => 'array', 'retry_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
