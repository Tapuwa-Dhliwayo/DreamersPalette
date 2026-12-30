# World atlas

> For the current compiler architecture, decisions, measurements and remaining limitations, see the [engineering design review](atlas/COMPILER_ENGINEERING.md). The notes below describe the earlier design and implementation history.

Updated: 2026/12/04.

The atlas is a browser-side map generator and editor (planet, planetary system, city, and a multi-realm kind driven entirely by a world definition; Asprino 9 is one packaged definition and `multi-realm` is a generic starter template). A world's maps can be a generated map instead of an image map. The editor draws terrain from a seed plus the author's edits; Laravel owns the record, permissions, revisions and history.

## Where the code lives

| Area | Location |
| --- | --- |
| Engine (classic IIFEs on `window.A9`), React shell, CSS | `resources/js/atlas/` |
| Editor entry (reads boot JSON, saves) | `resources/js/atlas-editor.jsx`, Vite input in `vite.config.js` |
| Templates and packaged definitions | `resources/atlas/templates/{planet,system,city,multi-realm}.json`, `resources/atlas/worlds/asprino-9/{world,rules,anchors}.json`, `resources/atlas/worlds/vaelora/{world,rules,anchors}.json` (a three-realm world with orbital moons), `resources/atlas/worlds/vaelora-system/{world,rules}.json` (a planetary system with named bodies) |
| Editor page and save endpoint | `AtlasMapController`, `SaveAtlasMapRequest`, `resources/views/atlas/editor.blade.php` |
| Record behaviour | `WorldMap` (`createAtlas`, `importAtlas`, `isAtlas`, `saveAtlas`), `MapKind`, `AtlasTemplate` |
| Maps screen | `Livewire\Studio\Worlds\Maps`, `Forms\Worlds\AtlasMapForm`, `livewire/studio/worlds/maps.blade.php` |
| Import command | `php artisan studio:import-atlas {world} {definition} {--state=} {--title=}`; it reads multi-realm and system definitions (a folder with `world.json`, and `rules.json` and `anchors.json` when present) |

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

For location authoring, `world_schema` returns `atlas_authoring` with examples for land, settlements, water, sky, and underground geography. Write confirmed details in the existing location notes or relationship records. A location write receipt lists the saved location and changed fields, flags empty notes, and links to the Atlas report. The receipt covers the record write. The Atlas reading and map placement are separate steps.

## Known limits

- There is no read-only viewer: historical versions show the PNG only, and "Open atlas" always opens the current revision.
- Pins and the journey are not shown inside the atlas editor.
- A multi-realm world has at most three surface realms. The shared medium, the bridge and the journey explainer assume the journey runs between two of them.
- The city generator keeps its own district vocabulary (market, citadel, temple, docks, gardens); it is a different kind and is not part of the world definition format.

## Maps built from the world's records

A world's atlas is generated from its own records, not from hand-written definitions. Three
stages, each with one owner:

1. **Reading** (`app/Services/Worldbuilding/GeographyExtraction.php`). Every entry and
   relationship is sent, one record per request, to one pinned model through OpenRouter with the
   versioned contract in `resources/atlas/extraction/` (`schema-v5.json`, `prompt-v5.md`). The
   model only copies stated facts out of prose. Each record is read three times; a fact is kept
   only when two readings agree, and only when its quote appears word for word in the record and
   every id matches its entry's name. The result is stored per record in
   `studio_world_geography_records` with a fingerprint of the record text, contract, model and
   provider, so unchanged records are never sent again and opening or rebuilding a map never
   calls a model. A failed reading keeps the last accepted one. A record that named a place with
   no entry is read again once that entry exists. Requests deny data collection and require
   zero-retention endpoints, with no fallback to another model or provider (`config/atlas.php`).
2. **Compiling** (`app/Services/Worldbuilding/AtlasCompiler.php`). Deterministic; no model call.
   Records that disagree about a place cancel out and are reported. Stated directions, sizes,
   containment, coasts, land bridges, levels (sky, underground) and entrances become anchors,
   biome areas, settlements, labels and canon checks. Where the records say nothing about a
   position, the compiler picks a stable spot from the place's own id and marks the place
   proposed. A landmass's own accepted quote can state its direction directly, even when the
   reading omitted a separate direction fact. Explicit ocean positions or a named coastal region
   in the author’s text give open-water labels a search region. Places the compiler cannot
   represent are listed with a reason. A continent whose child regions are tied by a land
   bridge or a size comparison (or whose own quote declares a supercontinent and whose
   children state a direction in it) is drawn as those parts, laid out as one unit with the
   parts side by side. Land with no stated size is sized by how much the records place on it;
   a stated size or "larger than" always wins. Land declared to lie on the equator sits on the
   map's middle line. Interior sizes are shares of the landmass they lie on. Places on the same
   level over the same land are spread across it. A settlement the records put against an inland sea (beside it, or on
   one of its shores) stands just past that sea's edge, on the side the records state. When the
   side is only in a quote ("occupies the southern shoreline"), it is read from the quote; with no
   side, the settlement stands on the shore facing where it would otherwise lie. Two settlements on
   one shore are moved apart along it. A place stated to be inside a settlement is drawn as its
   landmark even when its own reading did not list it as a place. A settlement stated from another place lies on
   that side of the other place's drawn point (not of its container), apart from other
   settlements and out of any inland sea; a coastal one stated this way sits near the coast on the
   side it states and does not coast-snap. A region in open water that holds settlements or
   islands is an island group laid out with the land, so room is reserved for it and it lies where
   its water does. Containers on different levels do not contradict each other. Checks come from
   the stated facts as well as from what was drawn: a land bridge, size comparison, direction in
   the world, inland sea, level or settlement direction that the map could not draw becomes an
   `undrawn` check, which always fails and says why.
3. **Generating** (the engine). Terrain, coasts and climate are procedural; the canon checks run
   on the generated geometry. Bridge endpoints extend into both landmasses so they can survive
   coastline changes. Inland seas have a continuous shore, and their check follows the actual
   water connection to the map edge. Ocean labels look for clear water within their stated
   region on each generated map.

The Atlas page shows reading progress and the geography report, and builds or rebuilds maps.
**Read world records** starts a background process. The page refreshes only its progress section
while the worker reads. Leaving the page does not affect the worker. Pausing lets the current
record finish, and resuming reads the remaining records. The worker sends the three passes for one
record at a time. If the provider rate-limits a pass, any record without enough agreed readings
stays pending. The next attempt waits for the provider's `Retry-After` time, or three minutes if
no valid time is given. Pausing and resuming preserves that wait. The Laravel scheduler restarts
queued, interrupted, or due readings through `studio:atlas-read --recover`.
Rebuilding keeps the saved state, so moved places, locks and paint still
apply to places whose entries remain. A map built from the world stores the geography fingerprint
it was compiled from in `studio_world_maps.atlas_source`. The fingerprint covers the accepted
reading output and direct ocean-location evidence, so either can make a map stale. The separate
`2026_12_05_000002_add_atlas_source_to_world_maps` migration adds the
column to installations that already ran the original Atlas migration.

Model choice: the 2026/12/04 benchmark (`storage/app/private/atlas-benchmark-20261204/`, not in
git) measured consistency across identical requests on two synthetic worlds, one held out. No
free endpoint met the privacy rule. `deepseek/deepseek-v4.1-flash-1017` on Sail Research was the
most consistent eligible model: about 18 of 21 records identical across ten voted runs, recall
92 to 100%, and on the held-out world one or two unsupported facts in three of ten runs. Per-record
storage is what makes the map repeatable; the model's variation only matters when a record is
re-read after it changes.

The default provider is DeepInfra's FP8 endpoint for the same DeepSeek model. Sail Research's
shared capacity repeatedly rate-limited the live read. DeepInfra completed all 24 requests for
eight synthetic records at the Atlas worker's normal concurrency, and all eight passed their
canon checks. The endpoint is on OpenRouter's zero-retention list and routing stays pinned.
The new provider changes the reading fingerprint, so the worker re-reads records while the
previous accepted results remain available to the map.

Not drawn yet: named rivers, roads and sea routes, other planes, and planetary systems from
records.

### City maps from records

In **New generated map**, the City template asks what to draw from: a random city, or one
settlement the records have read (`AtlasCompiler::city`). A city drawn from a settlement takes its
name unless given a title. It uses the same readings and contradiction rules as the world map. The
settlement's kind sets the size: a capital is the largest, with ten districts. The water beside it
sets the coast: "on the southern shore of the sea" or "the sea lies north of it" puts the sea to the
north. When a reading records only that the settlement is coastal or touches the water, the side is
taken from its quote ("occupies the southern shoreline"); with no side anywhere, the map has no
shore and says why. A place stated to be inside the settlement is drawn even when its own reading did
not list it as a place. Every place the records put inside the settlement is drawn as a named place in a ward on its
stated side. A place with no stated side gets a spot fixed by its entry. The generator lays every
city out with its sea to the south and mirrors the finished city when the coast is to the north. An
east or west shore is not drawn yet; the Atlas page says so when that map is selected. Rebuilding a city map
recompiles the same settlement and keeps its seed.

When a city map is saved, the editor also sends its layout: the sea, river, wall, gates, roads,
streets, districts, buildings and named places, in map units. The layout is stored beside the
map's PNG as `<image>.layout.json`, so each saved image keeps its own. The connector's `fetch` of
a map includes it as `record.layout`, as compact JSON, so a connected app such as a game table can
draw the same streets.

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
| `sky` | The orbital sky, an alternative to `calendar`: `{yearDays, hoursPerDay?, seasonQuarterDays?, months: [{name, days}], weekdays?, suns: [{id, label, note?, entryId?}], moons: [{id, label, colour, periodDays, retrograde?, inclined?, note?, entryId?}], note?}`. Every realm sees the same sky, no sun or moon moves between realms, and no omen or event is attached to anything. A moon's phase is a function of the day alone: `(day - 1) mod periodDays` of its synodic period, all moons new on day 1 of the year. A world has either `sky` or `calendar`, never both; `sky` adds a read-only Sky panel with a day-of-year slider (the chosen day is not saved). |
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

`relief` shapes terrain. `ridges` is a list of hand-placed ranges `{path [[x, y], ...], width, height, scale}`; keep a ridge well inside the anchor ellipse, since the coast it meets depends on the seed. `ranges` is a list of groups `{count, steps, stepLen, start {type: "inside"|"band", within | x, y}, minInside, width, height, scale}` (mountain ranges walked inland). `plateaus` is a list of `{within, minInside, radius, height, terrace}`. `basin {at, jitterX, radius, shield {from, to, width, height, scale, spur}, damp}` is a basin shielded by a horseshoe of mountains with a divide north of it. `volcanoBelts {belts: [{at, heading}], steps, stepLen, width, height, scale, cones, bigChance, activeChance, craterChance}`. A continent takes `inlandSeas: [{id, at [x, y], rx, ry, shore?}]`: elliptical seas carved out of its land, with a shore roughened by `shore` (default 0.12) and moved by regeneration. A seam continent also takes `ring {radius, width, height, scale, sink}`, a ring of ridges around its hollow.

`climate` decides the biome of each point. `rules` is an ordered list `{biome, when?}`: the first rule whose `when` holds wins, and the last rule has no `when`. A `when` is a set of conditions that must all hold: `elev`, `shore`, `moist`, `arid`, `volcanic`, `active` and `centre` take `{gt, lt}`; `noise` takes `{kind: "fbm"|"ridged"|"n2", scale, oct, off, gt, lt, shift}` or a list of them; `zone` takes one of `terrace`, `basin`, `divide-north`, `divide-south`, `crater`, `hollow` (it needs the relief that defines it); `area` takes `{at: [x, y], rx, ry, wobble?}` or a list of them, an elliptical stretch of the map in map units (2048 by 1280) with an edge roughened by `wobble` (default 24), which is how a named region such as a grassland or a desert is placed on a continent. `arid {bearing, reach}`, `wet {reach, near}` and `moisture {base, noise, wet, arid, tune}` define the fields `moist` and `arid` read. Biome names are the engine's palette. `params {moisture: true}` offers a moisture slider for the region.

Island groups take `members: [{archetype, count, size, layout, ...}]`. Archetypes: `high`, `high-main`, `cone`, `ria`, `atoll`, `spire`, `shoal`, `chalk`, `obsidian`, `tower`; give a list of two to pick one of them. `size` is a number, `[min, max]`, `{base, bulge}` on an arc or `{base, swing}` on a chain. `layout.type` is `point {at}`, `scatter {at, spread, minGap}`, `arc {at, radius, from, to, jitter}`, `chain {points}` or `open-water {area {x, y}, clearance}`. A member may set `family`, `tag`, `behaviour`, `drift [min, max]`, `climate`, `reserve [[x, y, r]]` (keeps other islands out), `zone {pad, colour, style: "solid"|"dotted"|"faint"}` and `glyph {kind, layer, minS, label}`. A group may set `reserve`, `zone`, `behaviour`, `hub: true` (route end for trade) and `rhumb {lines, rings, reach, layer}` (portolan lines). Behaviours: `drift` (bounded wander), `phase` (jumps between open-water sites), `alternate` (two fixed positions), `frozen` (stays, with a stillness halo) and `fixed`.

Placed features, on the landmass that owns them: `ports` `[{id, count, spacing, where: "coast"|"basin-south"|"anchor", side, radius, dx, dy, label, noun}]`; `outposts {id, count, edge: "north", entity, glyph, layer, label, caption, minS}`; `markers [{id, entity, glyph, label, at {type: "basin"|"biome-peak", ...}, layer, minS, caption}]`; `centre {entity, glyph, label, caption}` for a seam continent; `labels` and `glyph`.

`settlements` lists the places people live on a landmass or island group, `[{id, kind, at, entity?, snap?, minS?, pri?, landmarks?}]`. `kind` is one of `capital`, `city`, `town`, `port`, `fortress`, `sanctuary`, `sky-city`, `underground-city`, `tribal`, `ruin`; it picks the glyph and the zoom from which the place shows (a capital always shows; a city from 1.1 times the fitted zoom, other kinds from 1.4 to 1.6; `minS` overrides). `at` is `[x, y]`, `{group, index?, dx?, dy?}` (on an island of a group) or `{aerial, isle?}` (riding an aerial isle). On a landmass that draws land, a point in the sea or on another landmass is moved to the nearest coast of this one (`snap: "land"`, the default for points; `"coast"` always moves to the coast; `"none"` leaves it), so regenerating a coast never strands it. `entity` defaults to `id`, the rules entity that names it. `landmarks` lists rules entities kept inside the settlement: they are labels only from zoom 3, searchable by name, and listed in the settlement's inspector.

A label is `{id, text, at, class, size, pri, spacing, minS, entity?, sub {text, dy, size, pri}}`; `entity` makes clicking the label select that `rules.json` entity instead of the landmass that lists the label, so a sea or a named region can be a label on the continent beside it. `class` is space-separated tokens (`continent`, `island`, `nation`, `region`, `feature`, `strong`, `sea`, `hot`, `red`, `gold`, `sky`, and `tone`, which takes the realm's tone). `at.type`: `edge`, `centroid`, `upper`, `centre`, `anchor`, `anchor-x`, `point`, `zone`, `island`, `positions`, `aerial`, `islands-north`, `islands-south`, `biome-peak` and `relief {feature: "terrace"|"basin"|"range"|"belt", index?, t?}`. A label whose place does not exist in a build is left out.

World-level lists: `gates [{id, realm, name, near [x, y], snap {type: "coast", landmass} | {type: "group", group}}]`; `nexus [{realm, x, y, r}]` (zones where tears open); `routes [{kind: "trade"|"military"|"pirate", realm, label, from, to}]` where an end is `{type: "port", id}`, `{type: "port", rule, index}`, `{type: "port", rule, rank {by: "x"|"y", dir, n}}`, `{type: "hub", group}` or `{type: "nexus", realm, index}`; `bridge {entity, title, layer, caption, manifestations}`; `journey {from, to, gate, bridge, nexus, barrier}` (each `{rule, steps}`; `{gate}` and `{topo}` fill in); `celestialDefaults {suns: {sunId: [realmId or "dormant" per month]}, moons: [{presence, illum}]}`.

`entrances` (a top-level list in anchors.json) joins sites in different realms: `[{id, entity?, ends: [{realm via landmass, landmass, at, snap?, site?} | {settlement, site?}]}]`. Each end is a glyph in its own realm (so both realms and the Overlap view show it), `at` and `snap` work as for settlements, and `site` names the rules entity that end belongs to. The entrance's own inspector says what it joins, and every `site` lists the entrances that touch it under "Entrances". It is a link between two places on the map, not a model of depth or elevation: nothing is drawn about how far down or up it goes, and travel, journeys and the route planner do not use it. A route may carry `entity`, which makes it a search result and an inspectable name.

### rules.json

Each entity may carry `polity`, the key of the entity (a nation, sanctuary or kingdom) it is part of, shown as "Part of ..." with a link to that entity's entry, and `parent`, the key of the entity it is kept inside (a landmark inside a settlement): its inspector says "Within ..." and the parent's lists it. Each entity may carry `entryId`, the id of the encyclopedia entry it comes from (shown in the inspector so a later release can link the map to its entries), and `proposedNote`, shown as a proposed item when the world's text fixes less than the map draws. `SOURCE`, `CANONICAL_SEED` (the seed a fresh map and "reset to canonical" use; omit to use the map's own), `aliases` (older spelling to current id, accepted on import), `realms` (a `name` per realm and medium id, for the inspector), `entities` keyed by landmass, marker or medium id with `name`, `type`, `status` (`canon`, `proposed`, `illustrative`), `rules` (citations), `facts` and `aliases`. Search finds every entity the map prints a name for: landmasses, labels with an `entity`, settlements, landmarks, entrances, routes with an `entity`, and an entity with `search`, which is `{at: "centre"}` (the middle of the medium), `{realm, at: [x, y]}` or `{seat: settlementId}` (a nation, found at its seat). An entity nothing draws and `search` does not place cannot be found.

`celestial` holds `illuminations`, `phrases {none, one, all, some, crowded, crowdedFrom}` (how a count of moons reads; `{words}` is the count in words) and `events`, each `{name, rules, text, when, effect?, agitates?}`. `when.type` is `allMoonsIn` or `noMoonsIn` (every or no moon in a realm), `pairTogether`, `phasing {min}` (started by the Crossing button) or `manual`. `effect` is `vignette` or `mediumGlow`; `agitates` stirs the medium's currents.

`canonChecks` is the list of live checks, each `{id, type, label, rule, ...}`. Types and their parameters: `oceanDominates {min: {realm: share}}`; `present {summary}` (every `required` landmass exists); `larger {subject, than, factor}`; `zoneBiomes {landmass, divide [lo, hi], present, expect [{side, biomes, minShare, label}]}`; `hasBiomes {landmass, needsPort, groups [{biomes, minShare, label}]}`; `polar {bands [{landmass, biomes, minShare, label}], note}`; `between {subject, a, b, along [lo, hi], perp}`; `routeCrosses {aerial, landmass, min, interior}`; `onlyContinent {realm, landmass, edges, minArea, seam}`; `centredOn {landmass}`; `positions {island, count}`; `separate {ids}`; `movement {frozen}`; `sunLonger {sun}`; `calendar {months, moons}`; `bridgeInEveryRealm`; `located {subject, x?: [lo, hi], y?: [lo, hi]}` (the landmass's centre of mass lies within these fractions of the map width and height); `relative {subject, of, direction: "west"|"east"|"north"|"south", margin?}` (the subject's centre lies that way of another landmass's by more than `margin` of the map width, default 0.06); `above {subject, landmass}` (an aerial route, an island group or another realm's landmass is centred within the map footprint of a landmass, which is how one realm lies over or under another; it says nothing about height); `inlandSea {landmass, index?}` (the landmass's inland sea is water at its centre and ringed by that landmass's land); `orbitalSky {months, monthMoon}` (the `sky` months fill the year, every month is as long as that moon's cycle, and every moon's cycle divides the year). `settlementOn {landmass, settlements: [ids], shore?: {sea?, within}}` (every listed settlement is in the landmass's realm and on its land, and with `shore` within `within` radii of that inland sea's centre); `apart {subject, of, min}` (the bounding boxes of two landmasses are more than `min` of the map width apart, so open water lies between them; a coarse test); `settlementRelative {subject, of, direction, margin?}` (one settlement lies that way of another by more than `margin` of the map width, default 0.01); `undrawn {detail}` (a relation the records state that the compiler could not draw: it always fails and `detail` says why). A failing check is shown to the author; it never changes the map.

### Host links

`mountAtlas` takes an optional `links` from the host: `{entryUrl, entries: {id: name}, relationships: [{id, label, period, mutual, source: {name, id}, target: {name, id}}]}`. `entryUrl` holds `__ID__` where an entry id goes. An inspector shows an entity's `entryId` as a link (opening in a new tab) only when `entries` has that id, and lists under "Connections" the relationships whose either side is that entry; a side whose `id` is null is plain text. DreamersPalette reads these fresh from the world on every open and never stores them in the map.

### Saved state

`celestial` is `{month, suns: {sunId: [realmId or "dormant" per month]}, moons: [{presence, illum}], twin, crossings}` and `sim.alternation` counts alternating-island shifts. Maps saved with the earlier schedule (`celestial.<sunId>` arrays coded `O`, `C`, `D`; `sim.nightmareFlip`) are converted when they open. `edits` is keyed by the realm ids in `editableViews`.

### System definitions

A `"kind": "system"` definition is `world.json` (the template's keys, with the map's `views`, `seed` and `system`) and an optional `rules.json` whose `entities` are keyed by body id and use the same `name`, `type`, `status`, `entryId`, `facts` and `proposedNote` as a multi-realm world. `system {planets, moons, belts, stars}` still generate everything from the seed. Two optional keys name what the world fixes:

- `star`: fields that replace the generated star (`id`, `name`, `label`, `colour`, `luminosity`, `mass`, `cls`, `entryId`). A `null` class says it is not fixed.
- `bodies`: planets in orbital order, which also sets the planet count. Each is `{id, name, label, entryId, type?, size?, colour?, rocky?, rings?, a?, periodYears?, habitable?, surface?, yearDays?, moons?}`. Whatever is left out is generated as before (`a` is the orbit in AU, `habitable` overrides the computed zone, `surface: false` hides the link to a generated planet map, `label` replaces the type's name). `moons` replaces the generated moons: `{name, colour, size, periodDays, retrograde, entryId}`, where `periodDays` is read against the body's `yearDays` and a retrograde moon runs the other way round. The order, the distances and the drawing scale are the author's or the seed's, never measurements; say so in `proposedNote`.
