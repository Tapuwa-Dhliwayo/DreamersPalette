<?php

namespace App\Models;

use App\Enums\AtlasProposalStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** New geography placed around an established atlas, waiting for the author's decision. */
class AtlasProposal extends Model
{
    protected $table = 'studio_atlas_proposals';

    protected $fillable = ['world_id', 'world_map_id', 'parent_revision', 'base_manifest', 'reading_set_id', 'status', 'selected', 'created_by'];

    protected function casts(): array
    {
        return [
            'status' => AtlasProposalStatus::class, 'selected' => 'array', 'additions' => 'array', 'review' => 'array',
            'checks' => 'array', 'problem_features' => 'array', 'parent_revision' => 'integer', 'decided_at' => 'datetime',
        ];
    }

    public function map(): BelongsTo
    {
        return $this->belongsTo(WorldMap::class, 'world_map_id');
    }

    public function readingSet(): BelongsTo
    {
        return $this->belongsTo(AtlasReadingSet::class, 'reading_set_id');
    }

    public function blockers(): array
    {
        return $this->checks['blockers'] ?? [];
    }

    /** Ready, unblocked, and still drawn against the map as it stands now. */
    public function canBeAccepted(WorldMap $map): bool
    {
        return $this->status === AtlasProposalStatus::Ready && $this->blockers() === [] && $this->additions
            && $this->parent_revision === $map->revision && $this->candidate_manifest !== null;
    }

    public function decide(AtlasProposalStatus $status, int $authorId): void
    {
        $this->forceFill(['status' => $status, 'decided_by' => $authorId, 'decided_at' => now()])->save();
    }
}
