<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PublicDiscovery
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $indexable = $request->routeIs('reader.*');

        if (! $indexable && ! $request->routeIs('sitemap')) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        if ($request->routeIs('sitemap', 'reader.*') || $request->is('api/reader/*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
