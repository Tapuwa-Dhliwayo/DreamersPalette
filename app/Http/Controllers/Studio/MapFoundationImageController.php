<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\AtlasLayout;
use App\Models\AtlasProposal;
use App\Models\World;
use App\Services\Worldbuilding\AtlasJobs;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** Serves a review-sized realm picture of a foundation this map uses or was offered. */
class MapFoundationImageController extends Controller
{
    public function __invoke(World $world, int $map, string $manifest, string $realm)
    {
        Gate::authorize('view', $world);
        $record = $world->maps()->withTrashed()->findOrFail($map);
        $belongs = $record->versions()->where('manifest', $manifest)->exists()
            || AtlasProposal::where('world_map_id', $record->id)
                ->where(fn ($query) => $query->where('base_manifest', $manifest)->orWhere('candidate_manifest', $manifest))->exists()
            || AtlasLayout::where('world_map_id', $record->id)->where('manifest', $manifest)->exists();
        abort_unless($belongs, 404);
        [$width, $height] = AtlasJobs::REVIEW;
        $path = "atlas-geometry/previews/{$manifest}-{$realm}-{$width}x{$height}.png";
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }
}
