<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Historical geography · Dreamer’s Palette</title>
    @vite('resources/js/atlas-editor.jsx')
</head>
<body class="past-unresolved">
    <main>
        <h1>{{ $record['name'] }}</h1>
        <p>This account does not establish enough geography to draw a separate historical view.</p>
        <blockquote>{{ $record['quote'] }}</blockquote>
        <p>{{ $record['record'] }}</p>
        <a href="{{ $present }}">Return to the present map</a>
    </main>
</body>
</html>
