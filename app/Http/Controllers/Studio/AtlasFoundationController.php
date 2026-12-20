<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\World;
use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasGeometry;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Delivers a frozen foundation of one of this map's revisions to the editor host, which
 * verifies every digest itself before the engine sees a byte. Both responses are named by
 * content, so a browser may keep them for good.
 */
class AtlasFoundationController extends Controller
{
    public function manifest(World $world, int $map, string $manifest, AtlasGeometry $geometry): Response
    {
        $this->authorizeFoundation($world, $map, $manifest);

        return response($geometry->manifestText($manifest), 200, [
            'Content-Type' => 'application/json', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }

    /**
     * Every blob the manifest refers to in one response: a 4-byte big-endian index length, the
     * JSON index {hash: [offset, length]}, then the stored gzip bytes back to back.
     */
    public function blobs(World $world, int $map, string $manifest, AtlasGeometry $geometry): StreamedResponse
    {
        $this->authorizeFoundation($world, $map, $manifest);
        $files = [];
        $index = [];
        $offset = 0;
        foreach ($geometry->blobsOf($manifest) as $hash) {
            $files[$hash] = $geometry->blobFile($hash);
            $length = filesize($files[$hash]);
            $index[$hash] = [$offset, $length];
            $offset += $length;
        }
        $header = json_encode($index, JSON_THROW_ON_ERROR);

        return response()->stream(function () use ($header, $files): void {
            echo pack('N', strlen($header)), $header;
            foreach ($files as $file) {
                readfile($file);
            }
        }, 200, [
            'Content-Type' => 'application/octet-stream', 'Content-Length' => (string) (4 + strlen($header) + $offset),
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }

    private function authorizeFoundation(World $world, int $map, string $manifest): void
    {
        Gate::authorize('view', $world);
        /** @var WorldMap $record */
        $record = $world->maps()->withTrashed()->findOrFail($map);
        abort_unless($record->versions()->where('manifest', $manifest)->exists(), 404);
    }
}
