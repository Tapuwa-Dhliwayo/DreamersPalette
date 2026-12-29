@php
    $dashboard = request()->is('dashboard', 'dashboard/*') && auth()->check();
    $navigation = $dashboard ? \App\Support\AppNavigation::for(auth()->user()) : null;
    $path = '/'.trim(request()->path(), '/');
    $isActive = fn (array $item): bool => match ($item['key']) {
        'home' => $path === '/dashboard',
        'poems' => str_starts_with($path, '/dashboard/poems') || str_starts_with($path, '/dashboard/collections'),
        default => false,
    };
@endphp
<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <link rel="icon" type="image/svg+xml" href="/favicon.svg" />
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png" />
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png" />
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png" />
    <link rel="manifest" href="/site.webmanifest" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
    <meta name="theme-color" content="#171717" />
    @isset($reader)
        @include('reader.head', $reader)
    @else
        <title>Dreamer's Palette</title>
    @endisset
    @if ($dashboard)
    <link rel="preload" as="image" href="/assets/global_atmosphere.webp" fetchpriority="high" />
    @endif
    @unless (request()->routeIs('reader.author'))
        @viteReactRefresh
        @vite('resources/js/main.jsx')
    @endunless
  </head>
  <body>
    <x-incident-notice />
    <div id="root">
      @isset($reader)
          @include('reader.first-view', $reader)
      @endisset
      @if ($dashboard)
      {{-- Painted by the server so the frame is on screen before React boots; React replaces it. --}}
      <div class="publishing-app app-frame" style="--app-atmosphere: url('/assets/global_atmosphere.webp')">
        <div class="app-shell">
          <header class="app-header">
            <a href="/dashboard" class="app-brand">Dreamer’s Palette</a>
            <nav class="app-nav" aria-label="Application">
              @foreach ($navigation['items'] as $item)
                <a href="{{ $item['href'] }}" @if ($isActive($item)) aria-current="page" @endif>{{ $item['label'] }}</a>
              @endforeach
            </nav>
          </header>
          <main class="publishing-main flex min-h-0 flex-1 flex-col overflow-hidden p-4 md:p-7"></main>
        </div>
      </div>
      @endif
    </div>
    @if ($dashboard)
    {{-- Dashboard routes send no-cache headers, so the signed-in session is safe to embed here. --}}
    <script>window.__DP_SESSION__ = {{ Js::from((new \App\Http\Resources\SessionUserResource(auth()->user()->load('profile')))->resolve(request())) }};</script>
    @endif
  </body>
</html>
