import OptimizedCollectionImage from "@/components/ui/OptimizedCollectionImage"
import Button from "@/components/ui/Button"
import { DEFAULT_OVERLAY_OPACITY, getOverlayColor, getThemeDefaults } from "@/utils/readerTheme"

const samplePoems = [
    {
        title: "After the Rain",
        excerpt: "A quiet line of light returns to the room."
    },
    {
        title: "Nocturne",
        excerpt: "The city lowers its voice and lets the stars speak."
    }
]

function resolveTheme(collection) {
    const backgroundUrl = collection?.theme_background_url || null
    const textMode = collection?.theme_text_mode || "light"
    const accentColor = collection?.accent_color || "#d4d4d8"
    const opacity = collection?.theme_overlay_opacity ?? DEFAULT_OVERLAY_OPACITY
    const { text: defaultTextColor, muted: defaultMutedColor } = getThemeDefaults(textMode)
    const textColor = collection?.theme_text_color || defaultTextColor
    const headingColor = collection?.theme_heading_color || defaultTextColor
    const mutedColor = collection?.theme_muted_color || defaultMutedColor

    const overlayColor = backgroundUrl ? getOverlayColor(textMode, opacity) : null

    return {
        accentColor,
        backgroundUrl,
        headingColor,
        mutedColor,
        overlayColor,
        textColor,
        textMode,
        shadowClass: backgroundUrl
            ? textMode === "light" ? "reader-text-shadow-light" : "reader-text-shadow-dark"
            : ""
    }
}

function ReadabilityVerdict({ readability, onApplySuggestion }) {
    if (readability.source === "loading") {
        return <p className="text-xs text-neutral-500" role="status">Checking readability…</p>
    }

    return (
        <div className="space-y-2" role="status">
            {readability.isReadable ? (
                <p className="text-xs font-medium text-green-700">Readable</p>
            ) : (
                <p className="text-xs font-medium text-amber-800">
                    Hard to read in {readability.failingLabels.length} {readability.failingLabels.length === 1 ? "place" : "places"}: {readability.failingLabels.join(", ")}
                </p>
            )}
            {readability.source === "estimate" && (
                <p className="text-xs text-neutral-500">Estimated: the background image could not be read.</p>
            )}
            {readability.suggestions.length > 0 && (
                <div className="flex flex-wrap gap-2">
                    {readability.suggestions.map((suggestion) => (
                        <Button
                            key={suggestion.label}
                            type="button"
                            size="sm"
                            variant="subtle"
                            onClick={() => onApplySuggestion(suggestion.changes)}
                        >
                            {suggestion.label}
                        </Button>
                    ))}
                </div>
            )}
        </div>
    )
}

export default function CollectionThemePreview({ collection, readability, onApplySuggestion }) {
    const theme = resolveTheme(collection)
    const title = collection?.title?.trim() || "Untitled Collection"
    const description = collection?.description?.trim() || "A short description of this poetic world appears here."

    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <h4 className="text-sm font-medium text-neutral-900">
                        Live collection preview
                    </h4>
                </div>
                <div className="flex shrink-0 items-center gap-1.5 text-xs text-neutral-600">
                    <span
                        className="h-4 w-4 rounded-full border border-neutral-200"
                        style={{ backgroundColor: theme.accentColor }}
                        aria-hidden="true"
                    />
                    Accent
                </div>
            </div>

            {readability && <ReadabilityVerdict readability={readability} onApplySuggestion={onApplySuggestion} />}

            <div
                className="relative aspect-[4/5] min-h-[420px] w-full min-w-0 overflow-hidden rounded-2xl border border-neutral-200 bg-neutral-950 shadow-inner"
                style={{
                    "--accent-color": theme.accentColor,
                    "--reader-heading": theme.headingColor,
                    "--reader-muted": theme.mutedColor,
                    "--reader-text": theme.textColor
                }}
            >
                <div
                    className="absolute inset-0 bg-cover bg-center bg-no-repeat opacity-60"
                    style={{ backgroundImage: "url('/assets/global_atmosphere.png')" }}
                />

                <div className="absolute inset-0 bg-linear-to-b from-neutral-950/70 to-neutral-900/60" />

                {theme.backgroundUrl && (
                    <OptimizedCollectionImage
                        src={theme.backgroundUrl}
                        alt=""
                        className="absolute inset-0 h-full w-full object-cover transition-opacity duration-300"
                    />
                )}

                {theme.backgroundUrl && theme.overlayColor && (
                    <div
                        className="absolute inset-0 transition-colors duration-300"
                        style={{ backgroundColor: theme.overlayColor }}
                    />
                )}

                <div
                    className={`relative z-10 flex h-full flex-col px-6 py-7 ${theme.shadowClass}`}
                    style={{ color: "var(--reader-text)" }}
                >
                    <div className="mb-8 flex items-center justify-between text-xs">
                        <span className="font-medium opacity-80">Dreamers Palette</span>
                        <span className="opacity-60">Collection</span>
                    </div>

                    <div className="flex min-h-0 flex-1 flex-col justify-center overflow-hidden text-center">
                        <p className="font-serif text-3xl tracking-tight accent-underline" style={{ color: "var(--reader-heading)" }}>
                            {title}
                        </p>
                        <p className="mx-auto mt-5 line-clamp-6 max-w-xs text-sm leading-relaxed" style={{ color: "var(--reader-muted)" }}>
                            {description}
                        </p>
                    </div>

                    <div className="border-t border-white/15 pt-5">
                        <div className="space-y-4">
                            {samplePoems.map((poem) => (
                                <div key={poem.title} className="space-y-1">
                                    <h2 className="font-serif text-lg leading-snug" style={{ color: "var(--reader-heading)" }}>
                                        {poem.title}
                                    </h2>
                                    <p className="line-clamp-1 text-xs leading-relaxed" style={{ color: "var(--reader-muted)" }}>
                                        {poem.excerpt}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    )
}
