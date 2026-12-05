# Atlas compiler: review and continuation brief

Prepared: 2026/12/05. For: Codex, to review the committed Atlas compiler work and carry on.
Read first: `AGENTS.md` (especially "When the current structure cannot do the task, stop and say
so"), `docs/WORLD_ATLAS.md` ("Maps built from the world's records" and "World definition format").

## Why this work exists

The live Vaelora atlas (world 2, map 1, generated at `963156e`) drew the Avaroth–Thessara
supercontinent as one ordinary continent with two labels: no land bridge, no size difference, a
southwest position. All main continents had identical dimensions, the Sea of Crowns was about 5% of
its intended area, six sky places shared one anchor, and 35 record issues were reported.

Checking the stored readings (local database refreshed from Anubis on 2026/12/05, 784 readings)
showed the extraction had delivered the needed facts: both parts `inside` the parent, a
`land_bridge` between them, `larger_than`, directions, and `size large` for the sea. The compiler
discarded them:

- `isGroup()` required the parent's kind to be `supercontinent` and a child of land kind; the model
  typed the parent `continent` and both parts `region`, so the composite path could never run.
- Every unsized continent got radius 200.
- An inland sea's radius was 0.3 × its immediate parent's, which was already 0.3 × the continent's.
- Sky/underground places took their target's centre.
- Places in open water had no host; containers on different levels were reported as contradictions.
- Canon checks were built from what got drawn, so a missing feature also lost its check.

Constraint from Tapuwa (2026/12/04, still in force): the AI may only extract stated facts
(`deepseek/deepseek-v4.1-flash-1017`, budget fixed; do not propose stronger paid models). Layout
is the deterministic compiler's job. Rules must be generic: no world, place or entry id in code,
never hand-authored per-world data. No automated tests (AGENTS.md); verify by compiling and running
the engine.

## What was done (commit on branch `review/atlas-compiler-phases`)

Files: `app/Services/Worldbuilding/AtlasCompiler.php`, `resources/js/atlas/engine/validator.js`,
`resources/js/atlas/engine/worldFormat.js`, `docs/WORLD_ATLAS.md`.

Phase 1, compiler only:
1. Composites come from structure: a land place whose children are tied by a `land_bridge` or
   `larger_than` (or that declares itself a supercontinent and has children with `direction_in` on it)
   is drawn as those parts. `direction_from` alone does not make a group; it split ordinary continents.
2. Content-weighted sizes (Tapuwa's decision): an unsized continent-like unit gets
   `200 × sqrt(n / mean)` clamped to 120–340, where n is the places recorded on it; marked proposed in
   its note. Stated sizes and `larger_than` win.
3. A group is laid out as one unit; its parts share its area (62/38 with `larger_than`) and sit on
   their stated sides with a narrow gap; the bridge width scales with the smaller part.
4. "On / centred on the equator" in a landmass's own declaration pins it to the middle latitude.
5. Interior sizes come from size facts relative to the host landmass; overlapping labels are offset.
6. Places over the same target on another level are spread across its footprint.
7. Only accepted places take part in containment conflicts; containers on different levels do not
   conflict (the same-level one is the container, the other the over/under target).

Phase 3, checks and placement:
1. Placement precedence: `direction_from` a placed place (also across levels) > `direction_in` the
   container > stable proposed spot. Points use the other place's resolved point; a settlement that
   falls in an inland sea moves to the shore on its stated side. Tapuwa's rule: a capital stated at its
   kingdom's centre sits at the centre of the kingdom's area and may touch a coastline.
2. A region/territory in open water that holds settlements or islands is a top-level archipelago
   unit, so the layout reserves water for it.
3. Required checks are derived from the facts (`joined`, `larger`, `located`, `inlandSea`, `above`,
   `settlementRelative`). When the feature is not drawn, a new engine check type `undrawn` fails
   with the reason. `above` can now measure settlements and labelled places (`within`). `located`
   windows tightened to `[0, 0.4]` / `[0.6, 1]`; a centre direction always uses 0.25–0.75.
4. A sky/underground place with an above/below target sits under/over that target even with a
   same-level container.

## Evidence

Run from the repository root (scratch scripts are not in git; recreate them if needed):

- Compile: `AtlasCompiler::compile(World::find(2), 'vaelora-6153')` via tinker, writing the definition
  and report to JSON.
- Engine: `storage/app/private/atlas-benchmark-20261204/vcanon.cjs <definition.json>` (private, not
  in git) loads the repository engine in Node and runs every canon check on 5 seeds × 2 (with and
  without coast/terrain regeneration).

| World 2 | Live (`963156e`) | After Phase 1 | After Phase 3 |
| --- | --- | --- | --- |
| Drawn / not drawn | 134 / 10 | 134 / 11 | 138 / 7 |
| Proposed positions | 12 | 10 | 7 |
| Issues | 35 | 33 | 33 |
| Checks | 69 | 73 | 85 (21 `above`, 4 `undrawn`) |
| Engine failures over 10 builds | 78 | 42 | 42: 40 from the 4 `undrawn` checks (10 builds each), 2 from one relation |

Every real check passes on all 10 builds except `rel-e442-e441-west` (2 of 10). The compile is
deterministic. `composer verify` passed. Only world 2 has readings, so **no second world has
exercised these rules**; that is the largest gap in the evidence. Nothing was checked in the real
editor, and the local map record has not been rebuilt.

## Review focus

1. Generality: does any rule only make sense for this world? Look for thresholds tuned to it.
2. `AtlasCompiler.php` grew to about 2,170 lines. Apply AGENTS.md: split by responsibility where a
   function or the class is materially too large. Candidates: layout (units, groups, sizing),
   interior placement, level placement, check derivation. A cohesive split into collaborators under
   `app/Services/Worldbuilding/Atlas/` is reasonable; do not create layers for their own sake.
3. Placement precedence and the deferral loop in `addInterior` / the two-pass
   `addLayerLandmasses(final)`: termination and order dependence.
4. `undrawn` honesty: a drawn place must never be reported as "cannot draw"; a missing place must
   always fail its check.
5. `above` with `within` in `validator.js`: the radius allowance (target r × 1.2, min 40, plus half the
   subject's land radius) absorbs generator movement. Confirm it cannot pass a clearly wrong position.

## Known remaining failures and gaps

- `rel-e442-e441-west` (an underground town west of a surface town) fails on 2 of 10 seeds: the
  engine's land snap on a small underground island moves it to the same x.
- `rel-e453-e452-west`: two ports on an archipelago nation; the engine picks the islands, so their
  relative position is not controllable. Needs island assignment by stated direction.
- The Inverted Sea is undrawn: water on the sky/underground level is not supported.
- Breachwatch is undrawn: its container (Nemeris) was not read as a place.
- No polar-band output: Vordrath is an island, not a polar band.
- Avaroth renders mostly desert because stated terrains get equal weight.
- The relationship text "central portion of the supercontinent" contradicts the entry text "larger
  eastern part" in the same frame. That is Tapuwa's canon wording, not the compiler's to resolve.

## Carry on: Phase 2 (extraction contract v6), then Phase 4

Phase 2 changes `resources/atlas/extraction/` and `GeographyExtraction.php`. It re-reads all records
because the contract fingerprint changes. Get Tapuwa's go-ahead before running a re-read on live; the
cost and time are his call.

- `latitude` facts (polar north … equatorial … polar south) as a world frame distinct from
  `direction_in` a container.
- A `network` place kind (Deepways, Drowned Roads): sites in several hosts are members, not
  conflicting containment.
- A `found_in` habitat fact so species and lore can name places without becoming places.
- A clearer rule for typing a composite landmass as `supercontinent`.

Phase 4: show failing required checks before a generated draft is saved; show which stage dropped
each fact (reading, contradiction, compiler capability); invalidate dependent readings when names or
aliases change.

Local data: the local database is an Anubis snapshot from 2026/12/05
(`storage/app/private/anubis-refresh-20261205T195428Z/`, private). Never write to Anubis.
