<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }} · Atlas — Dreamer’s Palette</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    @vite('resources/js/atlas-editor.jsx')
</head>
<body>
    <div id="atlas-root"></div>
    <p id="atlas-status" class="atlas-problem" role="alert" hidden></p>
    <noscript><p class="atlas-problem">The atlas editor needs JavaScript.</p></noscript>
    <script type="application/json" id="atlas-boot">@json($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
</body>
</html>
