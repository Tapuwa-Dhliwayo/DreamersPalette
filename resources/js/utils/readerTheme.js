// Single source for the reader's theme defaults, shared by the live reader,
// the editor preview and the readability checker so they cannot drift apart.

export const DEFAULT_OVERLAY_OPACITY = 0.65
export const DEFAULT_ACCENT_COLOR = "#cbd5e1"

export function getThemeDefaults(textMode) {
    switch (textMode) {
        case "light":
            // #a3a3a3 measured 2.4:1 on a bright image (UCT Dropout); #d4d4d4 only improves on dark ones.
            return { text: "#f5f5f5", muted: "#d4d4d4" }
        case "dark":
            // #737373 measured 1.4-2.3:1 on the light overlay and #404040 still fell to 3.2:1
            // over busy images; #262626 keeps a slight step below the text colour and passes.
            return { text: "#171717", muted: "#262626" }
        default:
            throw new Error(`Unknown theme text mode: ${textMode}`)
    }
}

export function getOverlayRgb(textMode) {
    switch (textMode) {
        case "light":
            return "#000000"
        case "dark":
            return "#ffffff"
        default:
            throw new Error(`Unknown theme text mode: ${textMode}`)
    }
}

export function getOverlayColor(textMode, opacity) {
    const channel = getOverlayRgb(textMode) === "#000000" ? "0,0,0" : "255,255,255"
    return `rgba(${channel},${opacity})`
}

export function resolveReaderTheme(collection) {
    const backgroundUrl = collection?.theme_background_url || null
    const textMode = collection?.theme_text_mode || "light"
    const opacity = collection?.theme_overlay_opacity ?? DEFAULT_OVERLAY_OPACITY
    const { text, muted } = getThemeDefaults(textMode)

    return {
        accentColor: collection?.accent_color || null,
        backgroundUrl,
        headingColor: collection?.theme_heading_color || text,
        mutedColor: collection?.theme_muted_color || muted,
        overlayColor: backgroundUrl ? getOverlayColor(textMode, opacity) : null,
        textColor: collection?.theme_text_color || text,
        textMode,
        shadowClass: backgroundUrl ? `reader-text-shadow-${textMode}` : ""
    }
}
