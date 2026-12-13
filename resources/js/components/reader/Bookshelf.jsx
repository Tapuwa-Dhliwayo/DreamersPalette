import VolumeDescription from "./VolumeDescription";
import { useId, useLayoutEffect, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { PUBLIC_ROUTES } from "@/app/routes";
import OptimizedCollectionImage from "@/components/ui/OptimizedCollectionImage";

const ATMOSPHERE = "/assets/global_atmosphere.webp";
const shelfPositions = new Map();
let featuredNovelReturn = null;

function Cover({ volume }) {
    return (
        <OptimizedCollectionImage
            src={volume.cover_image_url || volume.theme_background_url || ATMOSPHERE}
            alt=""
            draggable={false}
        />
    );
}

function Vista({ volume }) {
    return (
        <OptimizedCollectionImage
            className="vista"
            src={volume.theme_background_url || volume.cover_image_url || ATMOSPHERE}
            alt=""
            priority
        />
    );
}

function FeaturedNovel({ book }) {
    const href = PUBLIC_ROUTES.BOOK_DETAIL(book.slug);
    const coverRef = useRef(null);
    const chaptersRef = useRef(null);

    useLayoutEffect(() => {
        if (featuredNovelReturn?.slug !== book.slug) return;

        const link = featuredNovelReturn.fromCover ? coverRef : chaptersRef;
        link.current?.focus({ preventScroll: true });
        featuredNovelReturn = null;
    }, [book.slug]);

    function rememberLink(event, fromCover) {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;

        featuredNovelReturn = { slug: book.slug, fromCover };
    }

    return (
        <section className="living">
            <Vista volume={book} />
            <div className="controls"><small>Featured novel</small></div>
            <div className="solo">
                <Link
                    to={href}
                    ref={coverRef}
                    className="binding"
                    aria-label={`Open ${book.title}`}
                    onClick={(event) => rememberLink(event, true)}
                >
                    <Cover volume={book} />
                    {!book.cover_image_url && <span>{book.title}</span>}
                </Link>
                <article>
                    <h1>{book.title}</h1>
                    {book.synopsis && <p><VolumeDescription>{book.synopsis}</VolumeDescription></p>}
                    <Link to={href} ref={chaptersRef} className="enter" onClick={(event) => rememberLink(event, false)}>
                        Explore chapters <span aria-hidden="true">→</span>
                    </Link>
                </article>
            </div>
        </section>
    );
}

function LivingShelf({ volumes, novels }) {
    const shelf = novels ? "novels" : "poetry";
    const saved = shelfPositions.get(shelf);
    const navigate = useNavigate();
    const railId = useId();
    const railRef = useRef(null);
    const drag = useRef(null);
    const suppressClick = useRef(false);
    const [selection, setSelection] = useState(() => ({
        current: Math.max(0, volumes.findIndex((volume) => volume.slug === saved?.slug)),
        previous: null,
    }));
    const [range, setRange] = useState({ first: 0, last: 0, atStart: true, atEnd: true });
    const selected = volumes[selection.current] ?? volumes[0];
    const previous = volumes[selection.previous];
    const synopsis = novels ? selected.synopsis : selected.description;

    function highlight(index) {
        setSelection((shown) => shown.current === index ? shown : { current: index, previous: shown.current });
    }

    useLayoutEffect(() => {
        const rail = railRef.current;
        const savedShelf = shelfPositions.get(shelf);

        if (savedShelf) {
            const reopenedVolume = volumes.findIndex((volume) => volume.slug === savedShelf.slug);
            rail.scrollLeft = savedShelf.left;
            if (savedShelf.restoreFocus) rail.children[reopenedVolume]?.focus({ preventScroll: true });
            shelfPositions.set(shelf, { ...savedShelf, restoreFocus: false });
        }

        function synchronize() {
            const bounds = rail.getBoundingClientRect();
            const visible = Array.from(rail.children).flatMap((cover, index) => {
                const artwork = cover.getBoundingClientRect();
                const center = artwork.left + artwork.width / 2;
                return center > bounds.left && center < bounds.right ? [index] : [];
            });

            if (visible.length === 0) return;

            const first = visible[0];
            const last = visible.at(-1);
            const atStart = rail.scrollLeft < 2;
            const atEnd = rail.scrollLeft + rail.clientWidth >= rail.scrollWidth - 2;
            setRange((shown) => shown.first === first && shown.last === last && shown.atStart === atStart && shown.atEnd === atEnd
                ? shown
                : { first, last, atStart, atEnd });
            setSelection((shown) => visible.includes(shown.current) ? shown : { current: first, previous: shown.current });
        }

        const observer = new ResizeObserver(synchronize);
        observer.observe(rail);
        rail.addEventListener("scroll", synchronize, { passive: true });
        synchronize();

        return () => {
            observer.disconnect();
            rail.removeEventListener("scroll", synchronize);
        };
    }, [shelf, volumes]);

    function openVolume(index) {
        const volume = volumes[index];
        shelfPositions.set(shelf, {
            slug: volume.slug,
            left: railRef.current.scrollLeft,
            restoreFocus: true,
        });
        navigate((novels ? PUBLIC_ROUTES.BOOK_DETAIL : PUBLIC_ROUTES.COLLECTION_DETAIL)(volume.slug));
    }

    function turnShelf(direction) {
        const rail = railRef.current;
        const still = matchMedia("(prefers-reduced-motion: reduce)").matches || Boolean(rail.closest("[data-focus]"));
        rail.scrollBy({ left: direction * rail.clientWidth * 0.9, behavior: still ? "instant" : "smooth" });
    }

    function beginDrag(event) {
        suppressClick.current = false;
        const rail = event.currentTarget;
        if (event.pointerType !== "mouse" || event.button !== 0 || rail.scrollWidth <= rail.clientWidth) return;

        const cover = event.target.closest("button") || rail;
        cover.setPointerCapture(event.pointerId);
        drag.current = { id: event.pointerId, startX: event.clientX, startLeft: rail.scrollLeft };
    }

    function dragRail(event) {
        const pointer = drag.current;
        if (pointer?.id !== event.pointerId) return;

        const distance = event.clientX - pointer.startX;
        if (!suppressClick.current && Math.abs(distance) < 6) return;

        suppressClick.current = true;
        event.currentTarget.classList.add("dragging");
        event.currentTarget.scrollLeft = pointer.startLeft - distance;
    }

    function finishDrag(event) {
        if (drag.current?.id !== event.pointerId) return;

        drag.current = null;
        event.currentTarget.classList.remove("dragging");
    }

    function preventDragClick(event) {
        if (!suppressClick.current || event.detail === 0) return;

        suppressClick.current = false;
        event.preventDefault();
        event.stopPropagation();
    }

    function moveFocus(event, index) {
        const destination = {
            ArrowLeft: Math.max(0, index - 1),
            ArrowRight: Math.min(volumes.length - 1, index + 1),
            Home: 0,
            End: volumes.length - 1,
        }[event.key];

        if (typeof destination !== "number") return;

        event.preventDefault();
        railRef.current.children[destination].focus();
    }

    return (
        <section className="living">
            {previous && <Vista key={previous.slug} volume={previous} />}
            <Vista key={selected.slug} volume={selected} />
            <div className="controls">
                <div>
                    <small>{novels ? "Novels" : "Poetry"} / {volumes.length} {volumes.length === 1 ? "volume" : "volumes"}</small>
                    <h1>The bookshelf</h1>
                </div>
                <div className="arrows" hidden={range.atStart && range.atEnd}>
                    <button type="button" aria-label="Previous books" aria-controls={railId} disabled={range.atStart} onClick={() => turnShelf(-1)}>←</button>
                    <button type="button" aria-label="More books" aria-controls={railId} disabled={range.atEnd} onClick={() => turnShelf(1)}>→</button>
                </div>
            </div>
            <div className="rack">
                <div
                    id={railId}
                    className="rail"
                    ref={railRef}
                    role="group"
                    aria-label={novels ? "Published novels" : "Published poetry collections"}
                    onPointerDown={beginDrag}
                    onPointerMove={dragRail}
                    onPointerUp={finishDrag}
                    onPointerCancel={finishDrag}
                    onLostPointerCapture={finishDrag}
                    onClickCapture={preventDragClick}
                >
                    {volumes.map((volume, index) => (
                        <button
                            key={volume.slug}
                            type="button"
                            className={volume.slug === selected.slug ? "active" : undefined}
                            onPointerEnter={(event) => {
                                if (event.pointerType === "mouse" && !drag.current) highlight(index);
                            }}
                            onFocus={() => highlight(index)}
                            onKeyDown={(event) => moveFocus(event, index)}
                            onClick={() => openVolume(index)}
                        >
                            <Cover volume={volume} />
                            <span>{volume.title}</span>
                        </button>
                    ))}
                </div>
            </div>
            <div className="caption">
                <span>{selected.title}</span>
                <span>{range.first + 1}–{range.last + 1} / {volumes.length}</span>
            </div>
            <p className="summary" aria-live="polite"><VolumeDescription>{synopsis?.trim()}</VolumeDescription></p>
        </section>
    );
}

export default function Bookshelf({ volumes, novels = false }) {
    if (volumes.length === 0) {
        return (
            <section className="living">
                <h1>{novels ? "Novels" : "Collections"}</h1>
                <p>{novels ? "No published novels yet." : "No published collections yet."}</p>
                {novels && <Link to={PUBLIC_ROUTES.COLLECTIONS} className="enter">Browse poetry <span aria-hidden="true">→</span></Link>}
            </section>
        );
    }

    if (novels && volumes.length === 1) return <FeaturedNovel book={volumes[0]} />;

    return <LivingShelf volumes={volumes} novels={novels} />;
}
