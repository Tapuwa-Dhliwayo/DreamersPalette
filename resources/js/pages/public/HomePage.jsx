import { useState } from "react";
import { Link } from "react-router-dom";
import { PUBLIC_ROUTES } from "@/app/routes";
import { useReaderFeed } from "@/hooks/useReaderFeed";
import { getRecentlyAddedPoems, getPublishedCollectionsPaginated } from "@/services/contentService";
import { getPublishedBooksPaginated } from "@/services/bookService";
import OptimizedCollectionImage from "@/components/ui/OptimizedCollectionImage";
import ReaderFeed from "@/components/reader/ReaderFeed";

const featured = () => getRecentlyAddedPoems(4);
const collections = () => getPublishedCollectionsPaginated(1, 2);
const novels = () => getPublishedBooksPaginated(1, 1);

function Exhibition({ poems }) {
    const [position, setPosition] = useState(0);
    const poem = poems[position];
    if (!poem) return <Link to={PUBLIC_ROUTES.COLLECTIONS}>Explore poetry collections →</Link>;
    const parent = poem.poetry_collections ?? poem.collection;
    const collection = Array.isArray(parent) ? parent[0] : parent;
    function move(step) {
        setPosition(current => (current + step + poems.length) % poems.length);
    }
    return (
        <section className="living feature" aria-label="Featured poetry">
            <OptimizedCollectionImage key={poem.slug} src={collection?.theme_background_url || "/assets/global_atmosphere.webp"} alt="" className="vista" priority />
            <small>Featured poem {collection && <> / {collection.title}</>}</small>
            <h1 aria-live="polite">{poem.title}</h1>
            <Link className="enter" to={PUBLIC_ROUTES.POEM(poem.slug)}>Read the poem →</Link>
            {poems.length > 1 && (
                <div className="arrows">
                    <button aria-label="Previous poem" onClick={() => move(-1)}>←</button>
                    <button aria-label="Next poem" onClick={() => move(1)}>→</button>
                </div>
            )}
        </section>
    );
}

function LibraryLink({ to, title, load }) {
    const { entries } = useReaderFeed(load);
    const work = entries?.data?.at(-1);
    return (
        <Link to={to}>
            <OptimizedCollectionImage src={work?.theme_background_url || work?.cover_image_url || "/assets/global_atmosphere.webp"} alt="" />
            <span>{title}</span><b aria-hidden="true">↗</b>
        </Link>
    );
}

export default function HomePage() {
    return (
        <>
            <ReaderFeed load={featured}>{poems => <Exhibition poems={poems} />}</ReaderFeed>
            <div className="doors">
                <LibraryLink to={PUBLIC_ROUTES.COLLECTIONS} title="Poetry collections" load={collections} />
                <LibraryLink to={PUBLIC_ROUTES.BOOKS} title="Novels" load={novels} />
            </div>
        </>
    );
}
