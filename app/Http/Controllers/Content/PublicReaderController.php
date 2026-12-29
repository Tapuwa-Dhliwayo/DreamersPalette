<?php

namespace App\Http\Controllers\Content;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Poem;
use App\Models\PoetryCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class PublicReaderController extends Controller
{
    private const WORKS = ['collections' => PoetryCollection::class, 'books' => Book::class, 'poems' => Poem::class];

    private function works(string $resource, ?int $author = null): Collection
    {
        return self::WORKS[$resource]::discoverable()
            ->when($author !== null, fn ($query) => $query->where('author_id', $author))
            ->orderByDesc('created_at')->orderBy('id')->get(['title', 'slug', 'author_id']);
    }

    private function workLinks(string $resource, Collection $works): array
    {
        return $works->mapWithKeys(fn ($work) => [$resource.'/'.rawurlencode($work->slug) => $work->title])->all();
    }

    public function sitemap(): Response
    {
        $paths = ['', 'books', 'collections'];
        $authors = [];
        foreach (array_keys(self::WORKS) as $resource) {
            $works = $this->works($resource);
            array_push($paths, ...array_keys($this->workLinks($resource, $works)));
            foreach ($works as $work) {
                $authors[$work->author_id] = true;
            }
        }
        foreach (array_intersect_key(config('reader.authors'), $authors) as $author) {
            $paths[] = 'authors/'.$author['slug'];
        }
        $urls = array_map(fn ($path) => config('reader.website').'/'.$path, $paths);

        return response()->view('sitemap', compact('urls'))->header('Content-Type', 'application/xml');
    }

    public function home(): Response
    {
        $links = ['collections' => 'Poetry collections', 'books' => 'Novels'];
        $poems = Poem::discoverable()->latest('created_at')->orderBy('id')->limit(4)->get(['slug', 'title']);

        return $this->page('', "Dreamer's Palette", 'Explore published poems, collections and novels.', $links + $this->workLinks('poems', $poems));
    }

    public function catalogue(string $resource): Response
    {
        $title = match ($resource) {
            'books' => 'Novels',
            'collections' => 'Poetry collections',
        };

        return $this->page($resource, $title, "Browse published works on Dreamer's Palette.", $this->workLinks($resource, $this->works($resource)));
    }

    public function author(string $slug): Response
    {
        $authors = config('reader.authors');
        $id = array_search($slug, array_map(fn ($author) => $author['slug'], $authors), true);
        abort_if($id === false, 404);
        $links = [];
        foreach (array_keys(self::WORKS) as $resource) {
            $links += $this->workLinks($resource, $this->works($resource, $id));
        }
        abort_if(empty($links), 404);

        return $this->page('authors/'.$slug, $authors[$id]['name'], "Published works on Dreamer's Palette.", $links, 'ProfilePage');
    }

    public function work(string $resource, string $slug): Response|RedirectResponse
    {
        $model = self::WORKS[$resource];
        $columns = match ($resource) {
            'poems' => ['collection_id', 'excerpt', 'published_at'],
            'books' => ['synopsis'],
            'collections' => ['description'],
        };
        $work = $model::publiclyVisible()->where('slug', $slug)->first(['id', 'slug', 'title', 'author_id', ...$columns]);
        if (! $work) {
            $target = config('reader.redirects')[$resource][$slug] ?? null;
            abort_unless($target && ! $model::withTrashed()->where('slug', $slug)->exists()
                && $model::discoverable()->where('slug', $target)->exists(), 404);

            return redirect()->away(config('reader.website').'/'.$resource.'/'.rawurlencode($target), 301);
        }
        $listed = $model::discoverable()->whereKey($work)->exists();
        $links = match ($resource) {
            'collections' => $this->workLinks('poems', $work->poems()->discoverable()->orderBy('created_at')->get(['title', 'slug'])),
            'books' => $work->chapters()->discoverable()->orderByRaw('COALESCE(reading_position, chapter_number)')
                ->get(['title', 'chapter_number'])->mapWithKeys(fn ($chapter) => ['books/'.rawurlencode($work->slug).'/chapter/'.$chapter->chapter_number => $chapter->title])->all(),
            'poems' => ['collections/'.rawurlencode($work->collection->slug) => $work->collection->title],
        };
        $summary = match ($resource) {
            'poems' => $work->excerpt ?: $work->collection->title,
            'books' => $work->synopsis ?: 'Novel',
            'collections' => $work->description ?: 'Poetry collection',
        };

        return $this->page($resource.'/'.rawurlencode($work->slug), $work->title, $summary, $links,
            $resource === 'books' ? 'Book' : 'CreativeWork', $listed, $work->author_id, $work instanceof Poem ? $work->published_at?->toDateString() : null);
    }

    public function chapter(string $slug, int $number): Response
    {
        $book = Book::publiclyVisible()->where('slug', $slug)->firstOrFail(['id', 'slug', 'title']);
        $chapter = $book->chapters()->publiclyVisible()->where('chapter_number', $number)->firstOrFail(['title']);

        return $this->page('books/'.rawurlencode($slug).'/chapter/'.$number, $chapter->title, 'Chapter '.$number,
            ['books/'.rawurlencode($slug) => $book->title], 'Chapter', false);
    }

    private function page(string $path, string $title, string $summary, array $links, string $type = 'WebPage',
        bool $listed = true, ?int $authorId = null, ?string $date = null): Response
    {
        $origin = config('reader.website').'/';
        $canonical = $origin.$path;
        $author = config('reader.authors')[$authorId] ?? null;
        $page = compact('title', 'summary', 'links', 'canonical', 'origin', 'type', 'author', 'date');
        $response = response()->view('app', ['reader' => $page]);

        if (! $listed) {
            $response->header('X-Robots-Tag', 'noindex');
        }

        return $response;
    }
}
