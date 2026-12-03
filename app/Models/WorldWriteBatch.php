<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorldWriteBatch extends Model
{
    protected $table = 'studio_world_write_batches';

    protected $fillable = ['world_id', 'user_id', 'client_id', 'client_name', 'request_id', 'request_hash', 'title', 'summary', 'changes', 'reversed_at'];

    protected function casts(): array
    {
        return ['summary' => 'array', 'changes' => 'array', 'reversed_at' => 'datetime'];
    }
}
