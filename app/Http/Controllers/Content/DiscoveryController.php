<?php

namespace App\Http\Controllers\Content;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\Chapter;
use App\Models\Poem;
use App\Models\PoetryCollection;
use Illuminate\Support\Str;

class DiscoveryController extends Controller
{
    private const SECTIONS = [
        'collections' => PoetryCollection::class,
        'books' => Book::class,
        'poems' => Poem::class,
    ];

    public function sitemap()
    {
        $urls = [url('/'), url('/collections'), url('/books')];

        foreach (self::SECTIONS as $section => $model) {
            foreach ($model::publiclyVisible()->orderBy('slug')->pluck('slug') as $slug) {
                $urls[] = url($section.'/'.$slug);
            }
        }

        $chapters = Chapter::publiclyVisible()->with('book:id,slug')->orderBy('book_id')->orderBy('chapter_number');
        foreach ($chapters->get(['book_id', 'chapter_number']) as $chapter) {
            if ($chapter->book) {
                $urls[] = url('books/'.$chapter->book->slug.'/chapter/'.$chapter->chapter_number);
            }
        }

        return response()->view('sitemap', compact('urls'))->header('Content-Type', 'application/xml');
    }

    public function index(?string $section = null)
    {
        $links = [];
        foreach ($section ? [$section] : ['collections', 'books'] as $key) {
            $model = self::SECTIONS[$key];
            foreach ($model::publiclyVisible()->orderBy('title')->get(['title', 'slug']) as $item) {
                $links[url($key.'/'.$item->slug)] = $item->title;
            }
        }

        $heading = $section ? ucfirst($section) : "Dreamer's Palette";

        return $this->page($heading, 'Browse published poetry collections and books on Dreamer’s Palette.', $links, 'CollectionPage');
    }

    public function show(string $section, string $slug)
    {
        $model = self::SECTIONS[$section];
        $work = $model::publiclyVisible()->where('slug', $slug)->firstOrFail();
        $links = [];

        if ($work instanceof PoetryCollection) {
            foreach (Poem::publiclyVisible()->where('collection_id', $work->id)->orderBy('title')->get(['slug', 'title']) as $poem) {
                $links[url('poems/'.$poem->slug)] = $poem->title;
            }

            return $this->page($work->title, $work->description, $links, 'CollectionPage');
        }

        if ($work instanceof Book) {
            foreach (Chapter::publiclyVisible()->where('book_id', $work->id)->orderBy('chapter_number')->get(['chapter_number', 'title']) as $chapter) {
                $links[url('books/'.$slug.'/chapter/'.$chapter->chapter_number)] = $chapter->title;
            }

            return $this->page($work->title, $work->synopsis, $links, 'Book');
        }

        return $this->page($work->title, $work->excerpt, [
            url('collections/'.$work->collection->slug) => $work->collection->title,
        ], 'CreativeWork', $work->content_md);
    }

    public function chapter(string $slug, int $number)
    {
        $book = Book::publiclyVisible()->where('slug', $slug)->firstOrFail();
        $chapter = Chapter::publiclyVisible()->where('book_id', $book->id)->where('chapter_number', $number)->firstOrFail();

        return $this->page($chapter->title, null, [url('books/'.$slug) => $book->title], 'Chapter', $chapter->content_md);
    }

    private function page(string $heading, ?string $summary, array $links, string $type, ?string $text = null)
    {
        $description = Str::limit(Str::squish(strip_tags($summary ?: $heading)), 180);

        return response()->view('app', [
            'discovery' => compact('heading', 'description', 'links', 'type', 'text', 'summary'),
        ])->header('Cache-Control', 'private, no-store');
    }
}
