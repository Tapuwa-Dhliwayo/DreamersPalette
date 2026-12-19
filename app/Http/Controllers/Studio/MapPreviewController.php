<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\MapVersionPreview;
use App\Models\World;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** Serves a revision's realm preview. Preview files are named by content, so they never change. */
class MapPreviewController extends Controller
{
    public function __invoke(World $world, int $map, int $preview)
    {
        Gate::authorize('view', $world);
        $record = $world->maps()->withTrashed()->findOrFail($map);
        $image = MapVersionPreview::whereKey($preview)->whereIn('map_version_id', $record->versions()->select('id'))->firstOrFail();
        abort_unless(Storage::disk('local')->exists($image->path), 404);

        return response()->file(Storage::disk('local')->path($image->path), [
            'Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }
}
