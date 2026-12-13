import { useCallback, useEffect, useRef, useState } from "react";
import { Link, useParams } from "react-router-dom";

import { PUBLIC_ROUTES } from "@/app/routes";
import ReaderFeed from "@/components/reader/ReaderFeed";
import ReadingFolio from "@/components/reader/ReadingFolio";
import { getPublishedChapter, getPublishedChaptersByBook } from "@/services/bookService";

const preferenceKey = "dp-chapter-appearance";
const defaultAppearance = { size: 21, night: false };
const minSize = 15;
const maxSize = 31;

function readAppearance() {
    try {
        const saved = JSON.parse(sessionStorage.getItem(preferenceKey));
        if (Number.isFinite(saved?.size) && typeof saved.night === "boolean") {
            return { size: Math.max(minSize, Math.min(maxSize, saved.size)), night: saved.night };
        }
    } catch {
        // Browsers can disable session storage.
    }
    return defaultAppearance;
}

function ChapterProgress({ folio }) {
    const meter = useRef(null);
    useEffect(() => {
        function updateProgress() {
            const page = document.scrollingElement;
            const distance = page.scrollHeight - page.clientHeight;
            meter.current.value = distance > 0 ? Math.min(1, Math.max(0, page.scrollTop / distance)) : 1;
        }

        updateProgress();
        const observer = new ResizeObserver(updateProgress);
        observer.observe(folio.current);
        window.addEventListener("scroll", updateProgress, { passive: true });
        window.addEventListener("resize", updateProgress);
        return () => {
            observer.disconnect();
            window.removeEventListener("scroll", updateProgress);
            window.removeEventListener("resize", updateProgress);
        };
    }, [folio]);
    return <progress ref={meter} max={1} value={0} aria-label="Chapter reading progress" />;
}

function ChapterReading({ chapter, chapters }) {
    const [appearance, setAppearance] = useState(readAppearance);
    const folio = useRef(null);
    const book = chapter.books;
    const bookSlug = encodeURIComponent(book.slug);
    const index = chapters.findIndex((entry) => entry.chapter_number === chapter.chapter_number);

    function chapterLink(entry) {
        return entry ? { to: PUBLIC_ROUTES.CHAPTER(bookSlug, entry.chapter_number), title: entry.title } : null;
    }

    function setReadingAppearance(updated) {
        setAppearance(updated);
        try {
            sessionStorage.setItem(preferenceKey, JSON.stringify(updated));
        } catch {
            // The open chapter can still keep its current appearance.
        }
    }

    return (
        <>
            <ReadingFolio
                ref={folio}
                heading={chapter.title}
                position={`Chapter ${chapter.reading_position ?? chapter.chapter_number}`}
                content={chapter.content_md}
                parent={{ title: book.title, to: PUBLIC_ROUTES.BOOK_DETAIL(bookSlug) }}
                previous={index > 0 ? chapterLink(chapters[index - 1]) : null}
                next={index >= 0 ? chapterLink(chapters[index + 1]) : null}
                shelf={PUBLIC_ROUTES.BOOKS}
                night={appearance.night}
                style={{ "--size": `${appearance.size}px` }}
                tools={(
                    <>
                        <details>
                            <summary>Chapters</summary>
                            <div className="toc">
                                {chapters.map((entry) => (
                                    <Link
                                        key={entry.id}
                                        to={chapterLink(entry).to}
                                        aria-current={entry.chapter_number === chapter.chapter_number ? "page" : undefined}
                                        onClick={(event) => { event.currentTarget.closest("details").open = false; }}
                                    >
                                        {entry.title}
                                    </Link>
                                ))}
                            </div>
                        </details>
                        <button
                            type="button"
                            aria-label="Decrease text size"
                            disabled={appearance.size <= minSize}
                            onClick={() => setReadingAppearance({ ...appearance, size: Math.max(minSize, appearance.size - 2) })}
                        >
                            A−
                        </button>
                        <button
                            type="button"
                            aria-label="Increase text size"
                            disabled={appearance.size >= maxSize}
                            onClick={() => setReadingAppearance({ ...appearance, size: Math.min(maxSize, appearance.size + 2) })}
                        >
                            A+
                        </button>
                        <button type="button" onClick={() => setReadingAppearance({ ...appearance, night: !appearance.night })}>
                            {appearance.night ? "Paper" : "Night"}
                        </button>
                    </>
                )}
            />
            <ChapterProgress folio={folio} />
        </>
    );
}

export default function ChapterPage() {
    const { slug, number } = useParams();
    const load = useCallback(async () => {
        const [chapter, chapters] = await Promise.all([
            getPublishedChapter(slug, parseInt(number, 10)),
            getPublishedChaptersByBook(slug),
        ]);
        return { chapter, chapters };
    }, [slug, number]);

    return <ReaderFeed load={load}>{(reading) => <ChapterReading {...reading} />}</ReaderFeed>;
}
