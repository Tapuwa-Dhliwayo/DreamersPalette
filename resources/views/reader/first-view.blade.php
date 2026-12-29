<main class="reader-first">
    <nav><a href="/">Dreamer’s Palette</a> · <a href="/collections">Poetry collections</a> · <a href="/books">Novels</a></nav>
    <h1>{{ $title }}</h1>
    @if ($author)
        <a href="/authors/{{ $author['slug'] }}">{{ $author['name'] }}</a>
    @endif
    @if ($date)
        <time datetime="{{ $date }}">{{ str_replace('-', '/', $date) }}</time>
    @endif
    <p style="white-space: pre-line">{{ $summary }}</p>
    <ul>
        @foreach ($links as $path => $label)
            <li><a href="/{{ $path }}">{{ $label }}</a></li>
        @endforeach
    </ul>
    <footer>Powered by <a href="https://alatedigital.com/">Alate Digital Systems</a></footer>
</main>
