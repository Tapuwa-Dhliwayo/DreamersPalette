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
    @isset($discovery)
    <title>{{ $discovery['heading'] }}{{ request()->is('/') ? '' : " | Dreamer's Palette" }}</title>
    <link rel="canonical" href="{{ url()->current() }}" />
    <meta name="description" content="{{ $discovery['description'] }}" />
    <meta property="og:title" content="{{ $discovery['heading'] }}" />
    <meta property="og:description" content="{{ $discovery['description'] }}" />
    <meta property="og:url" content="{{ url()->current() }}" />
    <script type="application/ld+json">{!! \Illuminate\Support\Js::encode([
        '@context' => 'https://schema.org',
        '@type' => $discovery['type'],
        'name' => $discovery['heading'],
        'url' => url()->current(),
    ]) !!}</script>
    @else
    <title>Dreamer's Palette</title>
    @endisset
    @if ($dashboard)
    <link rel="preload" as="image" href="/assets/global_atmosphere.webp" fetchpriority="high" />
    @endif
    @viteReactRefresh
    @vite('resources/js/main.jsx')
  </head>
  <body>
    <x-incident-notice />
    <div id="root">
      @isset($discovery)
      <main style="max-width:44rem;margin:auto;padding:2rem;line-height:1.7">
        <nav><a href="{{ url('/') }}">Dreamer’s Palette</a> · <a href="{{ url('/collections') }}">Collections</a> · <a href="{{ url('/books') }}">Books</a></nav>
        <h1>{{ $discovery['heading'] }}</h1>
        @if ($discovery['text'])
          <article style="white-space:pre-wrap">{{ $discovery['text'] }}</article>
        @elseif ($discovery['summary'])
          <p>{{ $discovery['summary'] }}</p>
        @endif
        @foreach ($discovery['links'] as $href => $label)
          <p><a href="{{ $href }}">{{ $label }}</a></p>
        @endforeach
      </main>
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
