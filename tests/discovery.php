<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__).'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'APP_DEBUG' => 'false', 'LOG_CHANNEL' => 'stderr'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require dirname(__DIR__).'/bootstrap/app.php';
if ($app->configurationIsCached()) {
    throw new RuntimeException('Run without a configuration cache.');
}
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
config(['incidents.enabled' => false]);
set_exception_handler(function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});
Date::setTestNow('2026-12-29 12:00:00');
if (DB::connection()->getDatabaseName() !== ':memory:') {
    throw new RuntimeException('Expected in-memory fixtures.');
}
DB::connection()->getPdo()->sqliteCreateCollation('utf8mb4_bin', 'strcmp');
foreach (['poetry_collections', 'poems', 'books', 'chapters'] as $table) {
    (require glob(database_path('migrations/*_create_'.$table.'_table.php'))[0])->up();
}
Schema::table('chapters', fn ($table) => $table->integer('reading_position')->nullable());
$base = ['author_id' => 9, 'is_published' => true, 'id' => 1];
DB::table('poetry_collections')->insert($base + ['slug' => 'sample', 'title' => 'Public collection']);
DB::table('poems')->insert($base + ['slug' => 'test-&-check', 'title' => 'Test & check', 'collection_id' => 1, 'content_md' => 'FULL_BODY_SENTINEL', 'excerpt' => 'EXCERPT_SENTINEL', 'published_at' => '2026-12-28 00:00:00']);
DB::table('books')->insert($base + ['slug' => 'book', 'title' => 'Book fixture', 'ai_prompt' => 'SECRET_SENTINEL']);
DB::table('chapters')->insert($base + ['book_id' => 1, 'chapter_number' => 1, 'title' => 'Chapter fixture', 'content_md' => 'FULL_BODY_SENTINEL']);
function verifyDiscovery(bool $condition, string $case): void
{
    if (! $condition) {
        throw new RuntimeException($case);
    }
}
function publicRead(string $path, int $status = 200, bool $noindex = false): string
{
    global $kernel;
    $request = Request::create('https://other.test'.$path);
    $response = $kernel->handle($request);
    $html = $response->getContent();
    verifyDiscovery($response->getStatusCode() === $status, $path.' got '.$response->getStatusCode());
    if ($status === 200) {
        verifyDiscovery($response->headers->hasCacheControlDirective('no-store'), $path.' cache');
        verifyDiscovery(($response->headers->get('X-Robots-Tag') === 'noindex') === $noindex, $path.' indexing');
    }
    verifyDiscovery(! str_contains($html, 'SECRET_SENTINEL') && ! str_contains($html, 'FULL_BODY_SENTINEL'), $path.' leaked fields');

    return $html;
}
$origin = 'https://dreamerspalette.co.za';
$poem = '/poems/test-%26-check';
$map = publicRead('/sitemap.xml');
verifyDiscovery(! str_contains($map, 'other.test') && ! str_contains($map, 'authors/'), 'host or identity');
foreach (simplexml_load_string($map)->url as $entry) {
    $url = (string) $entry->loc;
    $html = publicRead(substr($url, strlen($origin)));
    verifyDiscovery(str_contains($html, '<h1>') && str_contains($html, 'rel="canonical" href="'.$url.'"'), $url);
}
verifyDiscovery(str_contains($map, $poem), 'encoded slug');
config(['reader.authors' => [9 => ['name' => 'Approved alias', 'slug' => 'approved']]]);
verifyDiscovery(str_contains(publicRead('/authors/approved'), 'Test &amp; check'), 'author directory');
$page = publicRead($poem);
foreach (['Approved alias', 'Public collection', '2026/12/28', 'EXCERPT_SENTINEL'] as $field) {
    verifyDiscovery(str_contains($page, $field), $field);
}
publicRead('/books/book/chapter/1', 200, true);
config(['reader.redirects.poems' => ['former' => 'test-&-check']]);
$redirect = $kernel->handle(Request::create('https://other.test/poems/former'));
verifyDiscovery($redirect->getStatusCode() === 301 && $redirect->headers->get('Location') === $origin.$poem, 'slug redirect');
publicRead('/missing', 404);
publicRead('/preview/collections/sample', 302);
publicRead('/dashboard', 302);
publicRead('/books/book/chapter/999', 404);
verifyDiscovery(str_contains(publicRead('/sitemap.xml'), '/authors/approved'), 'approved profile in map');
publicRead('/poems/missing', 404);
config(['reader.unlisted.poetry_collections' => [1]]);
verifyDiscovery(! str_contains(publicRead('/sitemap.xml'), $poem), 'unlisted parent');
publicRead($poem, 200, true);
verifyDiscovery(publicRead('/api/reader/poems', 200, true) === '[]', 'unlisted API');
config(['reader.unlisted' => []]);
DB::table('poems')->update(['published_at' => '2026-12-30 00:00:00']);
publicRead($poem, 404);
verifyDiscovery(! str_contains(publicRead('/sitemap.xml'), $poem), 'scheduled');
DB::table('poems')->update(['published_at' => null]);
publicRead($poem);
DB::table('poems')->update(['is_published' => false]);
publicRead($poem, 404);
verifyDiscovery(! str_contains(publicRead('/sitemap.xml'), $poem), 'withdrawn work');
DB::table('poems')->update(['is_published' => true]);
DB::table('poetry_collections')->update(['is_published' => false]);
publicRead($poem, 404);
publicRead('/collections/sample', 404);
publicRead('/poems/former', 404);
verifyDiscovery(! str_contains(publicRead('/sitemap.xml'), $poem), 'withdrawn parent');
DB::table('books')->update(['is_published' => false]);
publicRead('/books/book/chapter/1', 404);
publicRead('/authors/approved', 404);
echo "Public reader discovery checks passed.\n";
