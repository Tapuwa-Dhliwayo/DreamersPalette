import { useCallback, useRef, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";

import { PUBLIC_ROUTES } from "@/app/routes";
import ReaderFeed from "@/components/reader/ReaderFeed";
import ReadingFolio from "@/components/reader/ReadingFolio";
import OptimizedCollectionImage from "@/components/ui/OptimizedCollectionImage";
import { getPublishedPoemBySlug, getPublishedPoemsByCollection } from "@/services/contentService";
import { sharePoem } from "@/services/poemShareService";
import { DEFAULT_OVERLAY_OPACITY, getOverlayColor, resolveReaderTheme } from "@/utils/readerTheme";

function poemLink(poem) {
    return poem ? { to: PUBLIC_ROUTES.POEM(encodeURIComponent(poem.slug)), title: poem.title } : null;
}

function PoemReading({ poem, collection, poems }) {
    const navigate = useNavigate();
    const touch = useRef(null);
    const [sharing, setSharing] = useState(false);
    const [shareNotice, setShareNotice] = useState(null);
    const theme = resolveReaderTheme(collection);
    const index = poems.findIndex((entry) => entry.slug === poem.slug);
    const previous = index > 0 ? poemLink(poems[index - 1]) : null;
    const next = index >= 0 ? poemLink(poems[index + 1]) : null;

    function startSwipe(event) {
        const finger = event.touches[0];
        touch.current = event.touches.length === 1 &&
            finger.clientX > 28 && finger.clientX < window.innerWidth - 28 &&
            !event.target.closest("a, button, input, textarea, summary") ? finger : null;
    }

    function finishSwipe(event) {
        const start = touch.current;
        const end = event.changedTouches[0];
        touch.current = null;
        if (!start || !end || !window.getSelection()?.isCollapsed) return;
        const distance = end.clientX - start.clientX;
        if (Math.abs(distance) < 72 || Math.abs(end.clientY - start.clientY) > 36) return;
        const target = distance < 0 ? next : previous;
        if (target) navigate(target.to);
    }

    async function handleShare() {
        setSharing(true);
        setShareNotice(null);
        try {
            const result = await sharePoem(poem, new URL(poemLink(poem).to, window.location.origin).href);
            switch (result.outcome) {
                case "cancelled":
                    break;
                case "downloaded":
                    setShareNotice({
                        message: result.linkCopied
                            ? "Image downloaded and poem link copied."
                            : "Image downloaded. Copy the page address to share the poem link.",
                    });
                    break;
                default:
                    setShareNotice({ message: "Poem ready to share." });
            }
        } catch {
            setShareNotice({
                error: true,
                message: "The image could not be prepared. You can still copy this page’s address.",
            });
        } finally {
            setSharing(false);
        }
    }

    return (
        <ReadingFolio
            isPoem
            heading={poem.title}
            position={index >= 0 ? `Poem ${index + 1} of ${poems.length}` : null}
            content={poem.content_md}
            parent={{ title: collection.title, to: PUBLIC_ROUTES.COLLECTION_DETAIL(encodeURIComponent(collection.slug)) }}
            previous={previous}
            next={next}
            shelf={PUBLIC_ROUTES.COLLECTIONS}
            style={{
                "--ink": theme.textColor,
                "--heading": theme.headingColor,
                "--accent": theme.accentColor || theme.headingColor,
                "--veil": theme.overlayColor ?? getOverlayColor(theme.textMode, DEFAULT_OVERLAY_OPACITY),
                "--paper": "#10161e",
            }}
            scenery={<OptimizedCollectionImage alt="" priority src={theme.backgroundUrl || collection.cover_image_url || "/assets/global_atmosphere.webp"} />}
            tools={(
                <>
                    <button type="button" onClick={handleShare} disabled={sharing}>
                        {sharing ? "Preparing image…" : "Share poem ↗"}
                    </button>
                    {shareNotice && <span role={shareNotice.error ? "alert" : "status"}>{shareNotice.message}</span>}
                </>
            )}
            onTouchStart={startSwipe}
            onTouchEnd={finishSwipe}
            onTouchCancel={() => { touch.current = null; }}
        />
    );
}

export default function PoemPage() {
    const { slug } = useParams();
    const load = useCallback(async () => {
        const poem = await getPublishedPoemBySlug(slug);
        const collection = poem.poetry_collections;
        const poems = await getPublishedPoemsByCollection(collection.slug);
        return { poem, collection, poems };
    }, [slug]);

    return <ReaderFeed load={load}>{(reading) => <PoemReading {...reading} />}</ReaderFeed>;
}
