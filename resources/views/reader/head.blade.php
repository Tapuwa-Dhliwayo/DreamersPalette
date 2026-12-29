<title>{{ $title }}{{ $canonical === $origin ? '' : " | Dreamer's Palette" }}</title>
<link rel="canonical" href="{{ $canonical }}">
<meta name="description" content="{{ Str::limit(strip_tags($summary), 180) }}">
<meta property="og:title" content="{{ $title }}">
<meta property="og:description" content="{{ Str::limit(strip_tags($summary), 180) }}">
<meta property="og:url" content="{{ $canonical }}">
<meta property="og:image" content="{{ $origin }}assets/global_atmosphere.webp">
<script type="application/ld+json">{!! Js::encode(array_filter([
    '@context' => 'https://schema.org',
    '@type' => $type,
    'name' => $title,
    'url' => $canonical,
    'datePublished' => $date,
    'author' => $author ? ['@type' => 'Person', 'name' => $author['name'], 'url' => $origin.'authors/'.$author['slug']] : null,
    'mainEntity' => $type === 'ProfilePage' ? ['@type' => 'Person', 'name' => $title] : null,
])) !!}</script>
<style>
    body:has(.reader-first) { margin: 0; background: #10161e; }
    .reader-first { min-height: 100vh; box-sizing: border-box; padding: 6vh max(6vw, (100vw - 46rem)/2); color: #fcf7ec; font: 1.125rem/1.7 Georgia, serif; overflow-wrap: anywhere; }
    .reader-first h1 { font: 400 clamp(2rem,6vw,4rem)/1.1 Georgia,serif; margin: 1em 0 .5em; }
    .reader-first a { color: #f7c989; text-decoration: underline; text-underline-offset: .2em; }
    .reader-first li { margin: .65em 0; }
    .reader-first footer { margin-top: 3rem; font-size: .9rem; }
</style>
