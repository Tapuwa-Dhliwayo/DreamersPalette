import { useEffect, useMemo, useState } from "react"
import { overlaidLuminances, worstCaseContrast } from "@/utils/color"
import { getOverlayRgb, getThemeDefaults } from "@/utils/readerTheme"

// The reader frames the background at max-w-5xl x viewport height (about 1024x900)
// with object-cover, and puts text in a max-w-3xl column centred in it. We
// approximate that frame: the image is cover-fitted to SAMPLE_WIDTH x SAMPLE_HEIGHT
// and only the text column (12.5%-87.5% across) is sampled, in three bands:
// the nav row, the title/description band, and the poem/reading area below.
const SAMPLE_WIDTH = 96
const SAMPLE_HEIGHT = 84
const COLUMN_START = 0.125
const COLUMN_END = 0.875
const BANDS = {
    nav: [0, 0.12],
    header: [0.12, 0.42],
    body: [0.42, 1]
}

// Text lives in every band; the accent border (nav pills, back/next, share) only
// in the nav and title bands.
const CHECKS = [
    { key: "reading", label: "reading text", required: 4.5, bands: ["nav", "header", "body"] },
    { key: "description", label: "description", required: 4.5, bands: ["header", "body"] },
    { key: "navigation", label: "navigation", required: 3, bands: ["nav", "header"] }
]

const OVERLAY_MAX = 0.75
const OVERLAY_STEP = 0.05

const sampleCache = new Map()

function flatBands(rgb) {
    return Object.fromEntries(Object.keys(BANDS).map((band) => [band, Uint8Array.from(rgb)]))
}

// Mid-grey is the old editor's guess for an unreadable image; #262626 is the
// reader's dark atmosphere when a collection has no image at all.
const ESTIMATED_BANDS = flatBands([128, 128, 128])
const NO_IMAGE_BANDS = flatBands([38, 38, 38])

function readBands(image) {
    const canvas = document.createElement("canvas")
    canvas.width = SAMPLE_WIDTH
    canvas.height = SAMPLE_HEIGHT
    const context = canvas.getContext("2d", { willReadFrequently: true })
    const scale = Math.max(SAMPLE_WIDTH / image.naturalWidth, SAMPLE_HEIGHT / image.naturalHeight)
    const width = image.naturalWidth * scale
    const height = image.naturalHeight * scale
    context.drawImage(image, (SAMPLE_WIDTH - width) / 2, (SAMPLE_HEIGHT - height) / 2, width, height)

    const columnStart = Math.floor(SAMPLE_WIDTH * COLUMN_START)
    const columnEnd = Math.ceil(SAMPLE_WIDTH * COLUMN_END)
    const bands = {}
    for (const [band, [from, to]] of Object.entries(BANDS)) {
        const top = Math.floor(SAMPLE_HEIGHT * from)
        const bottom = Math.ceil(SAMPLE_HEIGHT * to)
        const { data } = context.getImageData(columnStart, top, columnEnd - columnStart, bottom - top)
        const rgb = new Uint8Array((data.length / 4) * 3)
        for (let source = 0, target = 0; source < data.length; source += 4) {
            rgb[target++] = data[source]
            rgb[target++] = data[source + 1]
            rgb[target++] = data[source + 2]
        }
        bands[band] = rgb
    }
    return bands
}

// Resolves to the sampled bands, or null when the image cannot be read
// (load failure, or a cross-origin image that taints the canvas).
function loadBands(url) {
    if (!sampleCache.has(url)) {
        sampleCache.set(url, new Promise((resolve) => {
            const image = new Image()
            image.crossOrigin = "anonymous"
            image.onload = () => {
                try {
                    resolve(readBands(image))
                } catch {
                    resolve(null)
                }
            }
            image.onerror = () => resolve(null)
            image.src = url
        }))
    }
    return sampleCache.get(url)
}

function useBackgroundBands(url) {
    const [loaded, setLoaded] = useState({ url: null, bands: null })

    useEffect(() => {
        if (!url) return
        let cancelled = false
        loadBands(url).then((bands) => {
            if (!cancelled) setLoaded({ url, bands })
        })
        return () => { cancelled = true }
    }, [url])

    if (!url) return { source: "none", bands: NO_IMAGE_BANDS }
    if (loaded.url !== url) return { source: "loading", bands: ESTIMATED_BANDS }
    if (!loaded.bands) return { source: "estimate", bands: ESTIMATED_BANDS }
    return { source: "image", bands: loaded.bands }
}

function resolveColors(form, textMode) {
    const defaults = getThemeDefaults(textMode)
    return {
        reading: form.theme_text_color || defaults.text,
        heading: form.theme_heading_color || defaults.text,
        description: form.theme_muted_color || defaults.muted,
        navigation: form.accent_color
    }
}

function luminancesFor(bands, bandNames, textMode, opacity, hasImage) {
    return overlaidLuminances(
        bandNames.map((band) => bands[band]),
        getOverlayRgb(textMode),
        hasImage ? opacity : 0
    )
}

function runChecks(bands, form, textMode, opacity, hasImage) {
    const colors = resolveColors(form, textMode)
    return CHECKS.map((check) => {
        const luminances = luminancesFor(bands, check.bands, textMode, opacity, hasImage)
        const ratios = check.key === "reading"
            ? [colors.reading, colors.heading].map((color) => worstCaseContrast(luminances, color))
            : [worstCaseContrast(luminances, colors[check.key])]
        const ratio = Math.min(...ratios)
        return { ...check, ratio, passes: ratio >= check.required }
    })
}

function findPassingOverlay(bands, form, hasImage) {
    for (let opacity = form.theme_overlay_opacity + OVERLAY_STEP; opacity <= OVERLAY_MAX + 1e-9; opacity += OVERLAY_STEP) {
        const rounded = Math.round(opacity * 100) / 100
        if (runChecks(bands, form, form.theme_text_mode, rounded, hasImage).every((check) => check.passes)) return rounded
    }
    return null
}

function buildSuggestions(bands, form, hasImage) {
    const suggestions = []
    const overlay = findPassingOverlay(bands, form, hasImage)
    if (overlay !== null) {
        suggestions.push({
            label: `Raise overlay to ${Math.round(overlay * 100)}%`,
            changes: { theme_overlay_opacity: overlay }
        })
    }

    const otherMode = form.theme_text_mode === "light" ? "dark" : "light"
    const switched = runChecks(bands, form, otherMode, form.theme_overlay_opacity, hasImage)
    if (switched.every((check) => check.passes)) {
        suggestions.push({
            label: `Switch to ${otherMode} text`,
            changes: { theme_text_mode: otherMode }
        })
    }
    return suggestions
}

/**
 * Measures the author's theme against the real background image, as the reader
 * will draw it. Pixels are sampled once per image URL; every other edit only
 * re-runs the cheap contrast maths over the cached samples.
 */
export function useThemeReadability(form) {
    const hasImage = Boolean(form.theme_background_url)
    const { source, bands } = useBackgroundBands(form.theme_background_url)
    const { theme_text_mode: textMode, theme_overlay_opacity: opacity } = form
    const { theme_text_color: textColor, theme_heading_color: headingColor, theme_muted_color: mutedColor, accent_color: accent } = form

    return useMemo(() => {
        const settings = { theme_text_mode: textMode, theme_overlay_opacity: opacity, theme_text_color: textColor, theme_heading_color: headingColor, theme_muted_color: mutedColor, accent_color: accent }
        const checks = runChecks(bands, settings, textMode, opacity, hasImage)
        const failing = checks.filter((check) => !check.passes)
        const luminances = {
            text: luminancesFor(bands, CHECKS[0].bands, textMode, opacity, hasImage),
            description: luminancesFor(bands, CHECKS[1].bands, textMode, opacity, hasImage),
            accent: luminancesFor(bands, CHECKS[2].bands, textMode, opacity, hasImage)
        }

        return {
            source,
            checks,
            isReadable: failing.length === 0,
            failingLabels: failing.map((check) => check.label),
            suggestions: failing.length === 0 || source === "loading" ? [] : buildSuggestions(bands, settings, hasImage),
            ratioFor: (kind, color) => worstCaseContrast(luminances[kind], color)
        }
    }, [bands, hasImage, source, textMode, opacity, textColor, headingColor, mutedColor, accent])
}
