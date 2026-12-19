<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An author's name for a map revision worth returning to. */
class MapMilestone extends Model
{
    protected $table = 'studio_map_milestones';

    protected $fillable = ['world_map_id', 'revision', 'name', 'created_by'];

    protected function casts(): array
    {
        return ['revision' => 'integer'];
    }
}
