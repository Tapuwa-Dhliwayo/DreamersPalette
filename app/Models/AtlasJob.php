<?php

namespace App\Models;

use App\Enums\AtlasJobKind;
use App\Enums\AtlasJobStatus;
use Illuminate\Database\Eloquent\Model;

/** Engine work for one map, run by a detached worker that holds a lease while it works. */
class AtlasJob extends Model
{
    protected $table = 'studio_atlas_jobs';

    protected $fillable = ['world_id', 'world_map_id', 'proposal_id', 'kind', 'status', 'input', 'result', 'stage', 'progress', 'error', 'created_by'];

    protected function casts(): array
    {
        return [
            'kind' => AtlasJobKind::class, 'status' => AtlasJobStatus::class, 'input' => 'array', 'result' => 'array',
            'proposal_id' => 'integer', 'progress' => 'integer', 'attempts' => 'integer', 'lease_until' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return ! $this->status->isFinished();
    }
}
