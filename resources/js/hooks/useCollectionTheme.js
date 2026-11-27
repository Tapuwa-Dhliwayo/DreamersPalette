import { useActiveCollection } from "./useActiveCollection"
import { DEFAULT_OVERLAY_OPACITY, getOverlayColor, getThemeDefaults } from "@/utils/readerTheme"

export function useCollectionTheme() {
    const collection = useActiveCollection()

    const backgroundUrl = collection?.theme_background_url || null
    const textMode = collection?.theme_text_mode || "light"
    const accentColor = collection?.accent_color || null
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
        textMode
    }
}
