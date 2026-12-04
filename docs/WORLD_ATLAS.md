# World atlas

Updated: 2026/12/04.

The atlas is a browser-side map generator and editor (planet, planetary system, city, and a multi-realm kind driven entirely by a world definition; Asprino 9 is one packaged definition and `multi-realm` is a generic starter template). A world's maps can be a generated map instead of an image map. The editor draws terrain from a seed plus the author's edits; Laravel owns the record, permissions, revisions and history.

## Where the code lives

| Area | Location |
| --- | --- |
| Engine (classic IIFEs on `window.A9`), React shell, CSS | `resources/js/atlas/` |
| Editor entry (reads boot JSON, saves) | `resources/js/atlas-editor.jsx`, Vite input in `vite.config.js` |
| Templates and packaged definitions | `resources/atlas/templates/{planet,system,city,multi-realm}.json`, `resources/atlas/worlds/asprino-9/{world,rules,anchors}.json` |
| Editor page and save endpoint | `AtlasMapController`, `SaveAtlasMapRequest`, `resources/views/atlas/editor.blade.php` |
| Record behaviour | `WorldMap` (`createAtlas`, `importAtlas`, `isAtlas`, `saveAtlas`), `MapKind`, `AtlasTemplate` |
| Maps screen | `Livewire\Studio\Worlds\Maps`, `Forms\Worlds\AtlasMapForm`, `livewire/studio/worlds/maps.blade.php` |
| Import command | `php artisan studio:import-atlas {world} {definition} {--state=} {--title=}` |

The engine was copied from the standalone atlas project and reformatted to this repository's style. Its browser world catalogue, localStorage store, autosave and world menu were removed; the host owns create, switch and archive. The grid worker is built from `new URL("./gridWorker.js", import.meta.url)` and lands in `public/build/assets`.

## Host contract

```js
mountAtlas(root, { definition, state, revision, save, backUrl, needsFirstSave });
```

- `definition`: the map's generator definition (`atlas_definition`). The engine installs `definition.rules` and `definition.anchors` when present.
- `state`: the V2 state, or `null` for a map awaiting its first save.
- `revision`: the map's current revision. `save` must resolve `{ revision }` incremented by one.
- `save({ revision, state, preview })`: `preview` is a PNG `Blob` of the current view, rendered at save time. The editor keeps its draft when `save` rejects; conflicts offer a JSON export.
- `backUrl`: adds a "Back to maps" control to the top bar.
- `needsFirstSave`: forces the next save even when the state is unchanged. The page sets it while the map has no image yet.

The page posts multipart form data to `studio.world.map.atlas.save`: `revision`, `state` (JSON string) and `preview` (PNG), with `X-CSRF-TOKEN`. PHP loses empty-object versus empty-list, so `atlas-editor.jsx` restores `{}` for `gen`, `params`, `locks`, `anchorsOverride`, `layers`, `edits` (and each region inside the first three) and for `definition.features`.

## Storage and versioning

`studio_world_maps` gains `kind` (`image` default, `atlas`), `atlas_definition`, `atlas_state` and `atlas_engine` (migration `2026_12_04_000001_add_atlas_maps`). All four are in `$fillable`, so `captureVersion()` snapshots them into `MapVersion`; old snapshots without `kind` are image maps. `atlas_engine` records the engine release (`WorldMap::ATLAS_ENGINE`) that drew the state.

A save stores the PNG on the `local` disk under `studio-maps`, sets `image_path`, `width_px` and `height_px` from it, and calls `revise()` with `captureVersion()` in one transaction (world row locked, then the map row, as on the Maps screen). Earlier PNGs are never deleted because older versions point at them. A stale revision raises the usual `errors.conflict` (422). The image route and the Maps board show the PNG with pins and the journey overlaid.

## Permissions

Both routes use `can:worlds.update` and the `update` policy on the world. The map is found through `$world->maps()`; archived or non-atlas maps are 404 on the editor page, and the save endpoint rechecks archive state and kind on the locked row. The editor page is sent `Cache-Control: private, no-store`.

## Validation limits

`SaveAtlasMapRequest` checks shape only: `revision` integer >= 1; `preview` PNG up to 8 MB; `state` a string up to 2 MB decoding to an object with `version` 2, only the top-level keys `version, seed, gen, params, locks, edits, anchorsOverride, celestial, sim, layers, view`, at most 2000 strokes per view, at most 5000 points per stroke, every coordinate and radius a finite number. The engine re-checks the full schema when the map opens.

## What MCP sees

`atlas_definition` and `atlas_state` are `$hidden`, so `attributesToArray()` reads (MCP, `WorldContext` snapshots) omit them; `kind` and `atlas_engine` are visible. Proposal and direct-write field lists come from `ProposalTypes` rules and do not include `kind` or `atlas_*`. `clear_image`, `image_base64` and `width_px`/`height_px` changes on an atlas map are refused with a clear message. MCP-created maps are image maps. `World::captureDraftContext` keeps the atlas fields in the finished-draft copy.

## Known limits

- There is no read-only viewer: historical versions show the PNG only, and "Open atlas" always opens the current revision.
- Pins and the journey are not shown inside the atlas editor.
- A multi-realm world has at most three surface realms. The shared medium, the bridge and the journey explainer assume the journey runs between two of them.
- The city generator keeps its own district vocabulary (market, citadel, temple, docks, gardens); it is a different kind and is not part of the world definition format.

## World definition format

A multi-realm world (`"kind": "multi-realm"`) is three JSON files in `resources/atlas/worlds/<id>/`, combined into one definition: `world.json` (the world), `rules.json` (its entities, sky events and canon checks) and `anchors.json` (its landmasses and placed features). `studio:import-atlas` reads the folder, and a template is the same three files in one `resources/atlas/templates/multi-realm.json` under `rules` and `anchors` keys. Nothing in the engine names a world: everything below is data, and an unknown role, behaviour, layout, check type, zone, climate condition or placement is an error that names the bad value, never silently ignored. The loader (`A9.format.problems`) rejects a definition whose `format` is not `3`.

A saved map keeps its own copy of the definition, so editing a packaged file changes new maps only.

### world.json

| Key | Meaning |
| --- | --- |
| `format` | Always `3`. |
| `id`, `name`, `kind` | `kind` is `"multi-realm"`. `story` and `rulesSource` are free text. |
| `realms` | One to three surface realms: `{id, label, name, tone, editable, wrap?, title?, subtitle?, terrainPalette, riverThreshold?}`. `tone` is `gold`, `violet`, `teal` or `ember` and sets the water, ink, labels and tint of the realm, one tone per realm. `wrap: "y"` makes the realm's map continue across its top and bottom edges. `terrainPalette` lists the biomes the terrain tool paints. `riverThreshold` is the catchment a river needs (default 150). Realm ids must not be `seed`, `built`, `islands`, `aerials`, `depth`, `depthRender`, `medium`, `features`, `timing`, `zones`, `kind` or `realms`. |
| `between` | The shared medium: water that is open in every realm. `{id, label, name, title, subtitle}`. Optional; without it a world has no medium view, currents, vortices or bridge. |
| `overlap` | Labels for the view that draws every realm in one frame (shown when there are two or more realms). |
| `views`, `editableViews`, `terrainPalette` | Derived from the realms, the overlap and the medium. A world may list them itself to override. |
| `features` | `seamWrap {realms, label}` (a realm's seam toggle and inset), `journeys` (the gate, bridge, nexus and barrier explainer on the medium view), `unstableIslands`, `canonChecks`, `seasons {realm, landmass, biomes, layer?}` (the biomes of one landmass the cold season covers). |
| `calendar` | `{months, suns: [{id, label, character: "summer"|"winter"}], moons, scheduleIsIllustrative}`. A `summer` sun warms and lights a realm; a `winter` sun cools it; a realm with neither is dim. |
| `events` | Buttons in the events panel: `{id, action: "aurora"|"tear"|"alternate", label, icon, island?}`. `tear` opens a tear in a Nexus zone; `alternate` shifts the alternating island. |
| `layerGroups`, `layersOff`, `seedWords` | Layer toggles `[id, label]` grouped for the panel (the ids the engine reads are `labels`, `grid`, `rivers`, `season`, `trade`, `military`, `pirate`, `currents`, `rhumb`, `ports`, `infra`, `gates`, `aerial`, `history`, `nexus`, `bridges`, `drift`, `unstable`), layers that start hidden, and words for random seeds. |

### anchors.json

`landmasses` is one ordered list. The order is the draw order on a realm's grid (an earlier landmass wins overlaps) and the landmass index. Every landmass has `id`, `realm` and `role`; `required: true` marks it as one a canon check expects to exist; `fallback: true` makes it the landmass a cell takes when none claims it; `core: [{at, r}]` protects land that edits and other landmasses may not remove.

Roles:

| Role | What it builds |
| --- | --- |
| `supercontinent`, `continent` | Lobes, promontories and gulfs from `anchor {x, y, rx, ry, bounds}` and a `shape`. |
| `island` | One capsule island at `anchor {x, y, r}`. `region` names the landmass whose regeneration counters it shares. |
| `fragments` | A disk at `anchor {x, y, r}` shattered into tilted slabs: `fragments {pieces, spacing, rimWobble, scatter, scatterJitter, rotation, inset, debris, strata}`. `origin {aerial, entity, layer}` draws the ghost of an aerial group's former landmass and a fall line to it. |
| `polar-band` | A band along an edge of the map: `edge: "north"|"south"`, `anchor {depth}`, `polar {warp, wobble, amp, scale, estuaries}`, `elevation {base, variation, scale, oct, fade, mesas?}`. |
| `seam-continent` | One continent crossing a wrapped realm's seam: `anchor {x, halfSpanX, depth}`. |
| `archipelago-nation`, `frontier-family` | Island groups that drift inside a zone. |
| `phase-isles` | Island groups that jump between open-water sites. |
| `alternating-island` | One island with exactly two `positions` it alternates between. |
| `landmark` | One fixed island at `at`. |
| `aerial` | Isles that fly a closed `route` above a realm: `{count, size, archetype, route, jitter, climate}`. |

`shape` is `{preset, ...overrides}`; presets are `supercontinent`, `continent`, `island` and `seam`, and any preset field can be overridden (`coastScale` and `warpScale` set the feature size of the coast).

`relief` shapes terrain. `ranges` is a list of groups `{count, steps, stepLen, start {type: "inside"|"band", within | x, y}, minInside, width, height, scale}` (mountain ranges walked inland). `plateaus` is a list of `{within, minInside, radius, height, terrace}`. `basin {at, jitterX, radius, shield {from, to, width, height, scale, spur}, damp}` is a basin shielded by a horseshoe of mountains with a divide north of it. `volcanoBelts {belts: [{at, heading}], steps, stepLen, width, height, scale, cones, bigChance, activeChance, craterChance}`. A seam continent also takes `ring {radius, width, height, scale, sink}`, a ring of ridges around its hollow.

`climate` decides the biome of each point. `rules` is an ordered list `{biome, when?}`: the first rule whose `when` holds wins, and the last rule has no `when`. A `when` is a set of conditions that must all hold: `elev`, `shore`, `moist`, `arid`, `volcanic`, `active` and `centre` take `{gt, lt}`; `noise` takes `{kind: "fbm"|"ridged"|"n2", scale, oct, off, gt, lt, shift}` or a list of them; `zone` takes one of `terrace`, `basin`, `divide-north`, `divide-south`, `crater`, `hollow` (it needs the relief that defines it). `arid {bearing, reach}`, `wet {reach, near}` and `moisture {base, noise, wet, arid, tune}` define the fields `moist` and `arid` read. Biome names are the engine's palette. `params {moisture: true}` offers a moisture slider for the region.

Island groups take `members: [{archetype, count, size, layout, ...}]`. Archetypes: `high`, `high-main`, `cone`, `ria`, `atoll`, `spire`, `shoal`, `chalk`, `obsidian`, `tower`; give a list of two to pick one of them. `size` is a number, `[min, max]`, `{base, bulge}` on an arc or `{base, swing}` on a chain. `layout.type` is `point {at}`, `scatter {at, spread, minGap}`, `arc {at, radius, from, to, jitter}`, `chain {points}` or `open-water {area {x, y}, clearance}`. A member may set `family`, `tag`, `behaviour`, `drift [min, max]`, `climate`, `reserve [[x, y, r]]` (keeps other islands out), `zone {pad, colour, style: "solid"|"dotted"|"faint"}` and `glyph {kind, layer, minS, label}`. A group may set `reserve`, `zone`, `behaviour`, `hub: true` (route end for trade) and `rhumb {lines, rings, reach, layer}` (portolan lines). Behaviours: `drift` (bounded wander), `phase` (jumps between open-water sites), `alternate` (two fixed positions), `frozen` (stays, with a stillness halo) and `fixed`.

Placed features, on the landmass that owns them: `ports` `[{id, count, spacing, where: "coast"|"basin-south"|"anchor", side, radius, dx, dy, label, noun}]`; `outposts {id, count, edge: "north", entity, glyph, layer, label, caption, minS}`; `markers [{id, entity, glyph, label, at {type: "basin"|"biome-peak", ...}, layer, minS, caption}]`; `centre {entity, glyph, label, caption}` for a seam continent; `labels` and `glyph`.

A label is `{id, text, at, class, size, pri, spacing, minS, sub {text, dy, size, pri}}`. `class` is space-separated tokens (`continent`, `island`, `nation`, `region`, `feature`, `strong`, `sea`, `hot`, `red`, `gold`, `sky`, and `tone`, which takes the realm's tone). `at.type`: `edge`, `centroid`, `upper`, `centre`, `anchor`, `anchor-x`, `point`, `zone`, `island`, `positions`, `aerial`, `islands-north`, `islands-south`, `biome-peak` and `relief {feature: "terrace"|"basin"|"range"|"belt", index?, t?}`. A label whose place does not exist in a build is left out.

World-level lists: `gates [{id, realm, name, near [x, y], snap {type: "coast", landmass} | {type: "group", group}}]`; `nexus [{realm, x, y, r}]` (zones where tears open); `routes [{kind: "trade"|"military"|"pirate", realm, label, from, to}]` where an end is `{type: "port", id}`, `{type: "port", rule, index}`, `{type: "port", rule, rank {by: "x"|"y", dir, n}}`, `{type: "hub", group}` or `{type: "nexus", realm, index}`; `bridge {entity, title, layer, caption, manifestations}`; `journey {from, to, gate, bridge, nexus, barrier}` (each `{rule, steps}`; `{gate}` and `{topo}` fill in); `celestialDefaults {suns: {sunId: [realmId or "dormant" per month]}, moons: [{presence, illum}]}`.

### rules.json

`SOURCE`, `CANONICAL_SEED` (the seed a fresh map and "reset to canonical" use; omit to use the map's own), `aliases` (older spelling to current id, accepted on import), `realms` (a `name` per realm and medium id, for the inspector), `entities` keyed by landmass, marker or medium id with `name`, `type`, `status` (`canon`, `proposed`, `illustrative`), `rules` (citations), `facts` and `aliases`. An entity with `search: {at: "centre"}` is a search result at the middle of the medium.

`celestial` holds `illuminations`, `phrases {none, one, all, some, crowded, crowdedFrom}` (how a count of moons reads; `{words}` is the count in words) and `events`, each `{name, rules, text, when, effect?, agitates?}`. `when.type` is `allMoonsIn` or `noMoonsIn` (every or no moon in a realm), `pairTogether`, `phasing {min}` (started by the Crossing button) or `manual`. `effect` is `vignette` or `mediumGlow`; `agitates` stirs the medium's currents.

`canonChecks` is the list of live checks, each `{id, type, label, rule, ...}`. Types and their parameters: `oceanDominates {min: {realm: share}}`; `present {summary}` (every `required` landmass exists); `larger {subject, than, factor}`; `zoneBiomes {landmass, divide [lo, hi], present, expect [{side, biomes, minShare, label}]}`; `hasBiomes {landmass, needsPort, groups [{biomes, minShare, label}]}`; `polar {bands [{landmass, biomes, minShare, label}], note}`; `between {subject, a, b, along [lo, hi], perp}`; `routeCrosses {aerial, landmass, min, interior}`; `onlyContinent {realm, landmass, edges, minArea, seam}`; `centredOn {landmass}`; `positions {island, count}`; `separate {ids}`; `movement {frozen}`; `sunLonger {sun}`; `calendar {months, moons}`; `bridgeInEveryRealm`. A failing check is shown to the author; it never changes the map.

### Saved state

`celestial` is `{month, suns: {sunId: [realmId or "dormant" per month]}, moons: [{presence, illum}], twin, crossings}` and `sim.alternation` counts alternating-island shifts. Maps saved with the earlier schedule (`celestial.<sunId>` arrays coded `O`, `C`, `D`; `sim.nightmareFlip`) are converted when they open. `edits` is keyed by the realm ids in `editableViews`.
