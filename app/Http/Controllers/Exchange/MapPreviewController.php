<?php

namespace App\Http\Controllers\Exchange;

use App\Http\Controllers\Controller;
use App\Http\Requests\Exchange\MapPreviewRequest;
use App\Services\Exchange\AccountAccess;
use App\Services\Exchange\ExternalMaterialUnavailable;
use App\Services\Exchange\MapRevisionChanged;
use Illuminate\Http\JsonResponse;

/**
 * A connected app's copy of a map's saved image, for the exact revision it already read. It is an
 * HTTP route rather than an MCP tool so image bytes never enter a model's context.
 */
class MapPreviewController extends Controller
{
    public function __invoke(MapPreviewRequest $request, AccountAccess $access, int $world, int $map): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        try {
            $chunk = $access->mapPreview($request->user('api'), $world, $map, $request->integer('revision'), $request->integer('offset'));
        } catch (ExternalMaterialUnavailable $unavailable) {
            return response()->json(['message' => $unavailable->getMessage()], 404, $headers);
        } catch (MapRevisionChanged $changed) {
            return response()->json(['message' => $changed->getMessage(), 'revision' => $changed->current], 409, $headers);
        }

        return response()->json($chunk, 200, $headers);
    }
}
