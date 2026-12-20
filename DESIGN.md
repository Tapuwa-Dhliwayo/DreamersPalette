---
name: Dreamer’s Palette
description: The Author’s Study brings writing, maps and reference material together in a calm literary workspace.
colors:
  atmospheric-charcoal: '#171717'
  quiet-white: '#ffffff'
  studio-canvas: '#fafafa'
  soft-surface: '#f5f5f5'
  subtle-divider: '#e5e5e5'
  control-border: '#d4d4d4'
  body-ink: '#525252'
  reader-light: '#f5f5f5'
  default-accent: '#cbd5e1'
  success: '#15803d'
  danger: '#dc2626'
  ink-navy: '#101827'
  reader-dark-muted: '#262626'
  lighthouse-ground: '#10161e'
  lighthouse-text: '#fcf7ec'
  map-ground: '#050b11'
  map-tool: '#c5d4df'
typography:
  headline:
    fontFamily: ui-serif, Georgia, serif
    fontSize: 32px
    fontWeight: 500
    lineHeight: 1.25
    letterSpacing: -0.025em
  prose:
    fontFamily: ui-serif, Georgia, serif
    fontSize: 19px
    fontWeight: 400
    lineHeight: 1.85
  body:
    fontFamily: ui-sans-serif, system-ui, sans-serif
    fontSize: 14px
    fontWeight: 400
    lineHeight: 1.5
  label:
    fontFamily: ui-sans-serif, system-ui, sans-serif
    fontSize: 14px
    fontWeight: 500
    lineHeight: 1.5
rounded:
  control: 12px
  surface: 16px
  pill: 9999px
  tool: 8px
  rail: 10px
spacing:
  xs: 4px
  sm: 8px
  md: 16px
  lg: 24px
  xl: 32px
components:
  button-primary:
    backgroundColor: '{colors.atmospheric-charcoal}'
    textColor: '{colors.quiet-white}'
    typography: '{typography.label}'
    rounded: '{rounded.control}'
    padding: 8px 16px
  button-subtle:
    backgroundColor: '{colors.soft-surface}'
    textColor: '{colors.atmospheric-charcoal}'
    typography: '{typography.label}'
    rounded: '{rounded.control}'
    padding: 8px 16px
  button-ghost:
    backgroundColor: '#00000000'
    textColor: '{colors.atmospheric-charcoal}'
    typography: '{typography.label}'
    rounded: '{rounded.control}'
    padding: 8px 16px
  card:
    backgroundColor: '{colors.quiet-white}'
    textColor: '{colors.atmospheric-charcoal}'
    rounded: '{rounded.surface}'
    padding: 8px 32px
  input:
    backgroundColor: '{colors.quiet-white}'
    textColor: '{colors.atmospheric-charcoal}'
    typography: '{typography.label}'
    rounded: '{rounded.control}'
    padding: 8px 16px
  badge:
    backgroundColor: '{colors.soft-surface}'
    rounded: '{rounded.pill}'
    padding: 4px 8px
  atlas-tool:
    width: 56px
    rounded: '{rounded.tool}'
    textColor: '{colors.map-tool}'
    padding: 7px 0 5px
  atlas-tool-active:
    textColor: '{colors.quiet-white}'
    backgroundColor: rgba(203, 213, 225, 0.16)
---

# Design System: Dreamer’s Palette

## Overview

**Creative North Star: "The Author’s Study"**

A writer can leave a chapter open, check the relationship between two places and return to the same line. The manuscript, map and reference material each need a clear place in that routine. Use the strongest type for the work itself and keep nearby controls compact and familiar.

The writing surface stays still and opaque. Floating tools lift just enough to separate them from a map. When an author previews a collection, its imagery and accent can fill the frame while the words stay easy to read.

**Key Characteristics:**

- Serif titles and generous spacing for prose
- Flat work surfaces with lightly raised floating tools
- Compact controls with visible selection and keyboard focus
- Collection imagery with contrast checked against real text

## Colors

### Primary

**Atmospheric Charcoal** carries titles and primary actions. **Quiet White** gives manuscripts and previews a steady background. **Ink Neutrals** distinguish body copy, controls, dividers and the surrounding canvas. The shared definitions live in `resources/css/author-tokens.css`. Studio aliases and the canvas live in `resources/css/studio.css`.

### Secondary

The studio uses ink navy for focus and slate for selection. The atlas reverses the contrast, with light text and a slate selection on navy tools over the map. See `resources/js/atlas/atlas.css` and `resources/js/atlas/shell.css`. The public Lighthouse page uses its own dark ground and warm text in `resources/js/lighthouse.css`.

### Neutral

**The Reading Contrast Rule.** Use the same text and muted-text pair in the editor preview, readability check and public reader. Check both against the actual image and overlay.

`resources/js/utils/readerTheme.js` sets the default overlay opacity to 0.65. Light text pairs with control-border for secondary text. Dark text pairs with reader-dark-muted. The two shadow treatments in `resources/js/index.css` help letters stand out against detailed imagery. Author-selected accents belong to the collection.

## Typography

**The Manuscript Rule.** Reserve the literary serif for titles and sustained reading. Use the system sans serif for tools, status and reference lists.

### Hierarchy

- **Headline** uses a 32px serif at weight 500 with a 40px line box. An editable chapter title gets a looser 1.4 line height.
- **Prose** uses a 19px serif at 1.85 line height. Preserve line breaks and use 1.25em between paragraphs. The Markdown input uses 1.9 line height and drops to 16px in the split layout.
- **Body** uses a 14px system face at 1.5 line height. The book bar gives the manuscript name a 17px serif.
- **Labels** use 14px medium text on shared React controls. Atlas review rows use 13px with 12px supporting text.

## Layout

Use 32px studio page insets, falling to 20px at 760px and below. The writing document centres within 960px. Above 1,000px, split editing uses two equal columns with a 28px gap. At narrower widths the preview follows the draft.

Publishing workspaces use a 760px standard width or 1,040px wide layout. At 1,000px and below, leave 16px on each side. The writing field limits text to 75ch. See `resources/css/publishing.css`.

The atlas fills the viewport. At 900px and below the vertical tool rail moves to the bottom, with space for the device safe area. The separate review page keeps two equal map columns with a 10px gap until they stack at 700px. See `resources/css/studio/worlds.css`.

## Elevation & Depth

**The Working Surface Rule.** Keep documents flat. Use a small shadow to distinguish floating tools from the content under them.

### Shadow Vocabulary

Atlas tools use `0 4px 8px rgba(0,0,0,0.28)`. Keyboard focus on the map uses two solid rings extending 2px and 4px. The studio uses a 2px outline offset by 4px on standard controls. Publishing controls use a 3px offset.

### Publishing atmosphere

The author workspace can show the surrounding image through its outer frame. Keep the writing pane and rendered preview opaque. Reduced transparency restores solid framing. Focus mode centres the publishing card on white. The 260ms entrance in `resources/css/dashboard-motion.css` runs only when motion is allowed.

## Shapes

Shared author controls use 12px corners. The publishing card uses 16px. Reserve pills for short status labels. Atlas rail groups use 10px corners around 8px buttons. Use a 1px divider between neighbouring groups on the mobile rail.

## Components

### Buttons and fields

The shared React controls in `resources/js/components/ui` keep a 44px minimum height. Medium buttons and text inputs use 8px vertical and 16px horizontal padding. Primary actions use a dark fill that lightens on hover, subtle actions use a neutral fill and ghost actions reveal their fill on hover. A pressed button uses neutral feedback. Disabled buttons halve opacity and ignore pointer input. Inputs show a focus ring. Pair errors with the field and describe the correction in text.

### Status, cards and navigation

A badge uses 4px by 8px padding and a short status word. The shared React card has a thin divider, a small shadow and 8px by 32px padding. Use compact divided rows for repeated works, with search, sorting and publication state nearby. Selected tabs use a 2px underline. Inactive labels darken on hover.

### Manuscript and reader

Keep the title, chapter access and save state within reach while writing. Write, Preview and Split let the author check the same passage in context. A theme preview combines the actual background, overlay, accent and representative text. Flag unreadable combinations before publication.

### Atlas and revision review

Map tools use a 56px column on desktop and a minimum width of 46px on mobile. Hover brightens the label. A selected tool adds a slate fill and full outline. Disabled tools use 35% opacity. In historical views show the revision and read-only state.

Keep before and after images at the same scale. A dashed ring identifies proposed land. Pair each change with a checkbox and its place name. Explain blockers beside the affected place and separate existing issues from consequences of the proposal.

## Do's and Don'ts

### Do:

- **Do** keep the writing visible when tools open and make the current save state easy to find.
- **Do** check the actual collection background in both text modes.
- **Do** keep focus, selection and disabled states distinguishable by keyboard.
- **Do** preserve poetry line breaks, stanza spacing and narrow reading measures.
- **Do** show a contextual loading state and give empty lists a clear next action.
- **Do** honour reduced motion and reduced transparency.

### Don't:

- **Don't** make the studio resemble a social feed or give AI generation more prominence than the work.
- **Don't** use display lettering for controls or turn every library row into a raised card.
- **Don't** use decorative side stripes, gradient text repeating stripes, decorative sketches or ornamental glass effects.
- **Don't** exceed 16px corners on ordinary controls and cards. Reserve 24px for complete feature shells.
- **Don't** pair a decorative 1px border with a shadow blur above 8px on a resting component.
- **Don't** interrupt editing with a modal when an inline control preserves context.
- **Don't** communicate publication, errors or map changes by colour alone.
