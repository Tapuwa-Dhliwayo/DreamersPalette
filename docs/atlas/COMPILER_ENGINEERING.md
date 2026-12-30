# DreamersPalette atlas compiler

**Engineering design review · 2026/12/29 · Feature freeze**

The most important choice is where the application commits to a position. It first asks **which entity, in which space, on which layer, at which time**. Only then does it ask where to draw that entity. The answer to the first question can be a set. The answer to the second can change between charts.

The current recommendation is to keep this architecture and stop adding geographical behaviours until a new source exposes a concrete failure. A maintenance pass removed a depth limit, reduced repeated work and separated the chart stages. It retained the accepted layouts for both reference worlds and the five examples under replay. This freeze concerns the engineering baseline. It does not establish an author's map, change a revision, lock an editor or deploy anything.

## 1. Reading the system

For a first review, follow [compile](../../app/Services/Worldbuilding/AtlasCompiler.php), [resolve](../../app/Services/Worldbuilding/Atlas/WorldTopology.php), [projectLayer](../../app/Services/Worldbuilding/Atlas/ProjectsGeography.php), [solve](../../app/Services/Worldbuilding/Atlas/SpatialLayout.php) and [the browser validator](../../resources/js/atlas/engine/validator.js) in that order. Watch which collection each stage reads. The full graph, the current claims and the constraints on one chart deliberately contain different information.

```text
World entries + relationships                 existing immutable reading set
          │                                                   │
          ▼                                                   │
   select stale records → provider → validate → agreement     │
                                        │                     │
                                        ▼                     ▼
                              accepted readings or explicit replay
                                          │
                         load identities, facts and citations
                                          │
                               resolve world topology
                               ┌──────────┴────────────┐
                               ▼                       ▼
                     graph retained for review    active views
                                                       │
                               repeat per space and environmental layer
                                                       │
                      select local claims → solve positions and scale
                                                       │
                           construct terrain instructions and checks
                                                       │
                            format 3 definition + compilation report
                                                       │
                           browser terrain → snapping → measurements
                                                       │
                                  editor + versioned author changes
```

This diagram follows a new geographical draft. City generation, previously established surfaces and explicitly requested historical accounts have distinct entry points. Those distinctions matter when investigating a regression.

### What broke in the original design

The old extraction vocabulary grouped planes with cosmology. A fixed set of vertical display layers doubled as the available spatial frames. A feature needed a single usable container early in compilation. Several compatible descriptions could therefore appear contradictory. Once the compiler lost the frame, its children looked like locations missing a landmass. Later improvements to coastlines could never repair that lost evidence.

Other defects occurred after interpretation. A nominal radius could be reduced by fitting the whole chart. A group centre could be exactly midway between two continents while the rendered islands touched one shore. A settlement could appear in a report while being absent from the terrain attachment list. This is why the system has checks at more than one stage.

## 2. Decisions and consequences

| Decision | Reason for choosing it | Cost we accept |
| --- | --- | --- |
| Use a model for claims and deterministic code for placement | A coordinate has little meaning without a frame and a scale. A quoted relationship can be checked, replayed and reused. | The application must implement every spatial behaviour it can promise. |
| Store record-level readings and reconcile across the world | Editing one record should usually require rereading only the affected material. | A missing cross-record idea can survive agreement. Supplemental reviews and coverage reports are necessary. |
| Keep a world graph, then choose local hosts | Physical containment, jurisdiction, shared water and travel can overlap. Drawing a settlement still needs a usable piece of terrain. | A chart may show only part of the graph. Some overlaps have no faithful area representation. |
| Use a separate chart per space and layer | Independent worlds can reuse identical coordinates. Existing terrain code already understands a local plane. | There is no inherent metric between charts. More charts cost memory and generation time. |
| Solve approximate extents before generating terrain | Adjusting circles and anchors is relatively cheap. It also leaves room for seeded coastlines. | A valid arrangement of circles can produce an invalid coast. Measure the rendered geometry too. |
| Retain format 3 with additive metadata | Existing revisions, editor state, saved previews and the raster engine already use it. | The serialized word `realm` now has a narrower technical meaning than the author's word. Compatibility paths remain. |
| Keep previous solver points, manual edits and established terrain separate | A prior suggestion, a human correction and an adopted coastline carry different authority. | Updates need explicit compatibility checks and sometimes a separate layout. |

The design uses PHP arrays at boundaries already serialized as arrays. The topology resolver, layout solver, scale calibration and strata generation have distinct inputs and outputs. Compiler traits share mutable construction state. Extracting a trait makes a responsibility easier to read, but provides no independent lifetime or isolation. A future move to a chart-local object would be justified by recurring state leaks or a need to execute charts concurrently.

## 3. Reading and accepting evidence

[GeographyExtraction](../../app/Services/Worldbuilding/GeographyExtraction.php) builds a record for each entry and relationship. The record key includes its kind and ID. An entry supplies its name, type, aliases and normalized notes. A relationship carries both endpoint keys and names, its label and notes. The reader also builds a sorted name and alias index. Filtering only records with a place type would lose geographical evidence in relationships and other entries.

The [v7 instructions](../../resources/atlas/extraction/prompt-v7.md) and [response schema](../../resources/atlas/extraction/schema-v7.json) define the interpretation boundary. The application checks structure, referenced identities, supported values, required fields and citations against the supplied material. It normalizes comparable facts before counting agreement. A valid quotation proves that the words exist. It cannot prove that a model assigned the right subject, scope or meaning.

[Configuration](../../config/atlas.php) defaults to three passes and two agreeing passes through OpenRouter. The selected model and provider are configurable. Agreement between samples of one model can repeat the same mistake. A provider failure leaves work pending. [AtlasReading](../../app/Services/Worldbuilding/AtlasReading.php) coordinates that work separately from the compiler.

### When more model work happens

| Reading | Purpose |
| --- | --- |
| v7 | Identify places, spatial roles, scoped facts, confidence and time from the source. |
| [relief-v1](../../resources/atlas/extraction/relief-v1.md) | Review physical role, extent, groups and scale on selected place entries. |
| [coast-v2](../../resources/atlas/extraction/coast-v2.md) | Review supported shoreline and inlet attributes separately. |
| [reconciliation-v1](../../resources/atlas/extraction/reconciliation-v1.md) | Revisit selected claims with related evidence. This targeted provider review is separate from deterministic graph resolution. |
| [coverage-v1](../../resources/atlas/extraction/coverage-v1.md) | Check likely omissions including measurements, layers, movement and history. [AuditsCoverage](../../app/Services/Worldbuilding/Atlas/AuditsCoverage.php) can still flag a gap after review. |

At the default settings, budget three requests per selected primary or supplemental reading before retries. A fully cached replay needs zero. Counting entries alone will underestimate the first read. The name index also consumes tokens as the world grows. Many selection and quotation cues are English-specific. A world written in another language may pass schema validation and still have weaker coverage.

### Version boundaries

| Boundary | Frozen value | What it controls |
| --- | --- | --- |
| Primary extraction | v7 | Meaning of the accepted reading. A primary fingerprint includes contract, model, provider, reasoning options and record content. |
| Supplemental extraction | Independent identifiers above | Which targeted reviews must run again. |
| Map source | 19 | Hash of the format marker and ordered record keys, fingerprints and accepted extractions. |
| World definition | 3 | Shape of the definition the browser opens. |
| Saved editor state | 2 | Representation of changes applied over generated geography. |

A primary fingerprint does not contain the entire name index or prompt text. A previous unresolved reference can trigger a reread when its name becomes available. This is narrower than invalidating every reading after any alias change. A semantic prompt change requires deliberate versioning. The map source fingerprint excludes seed, prior positions and manual state. It cannot serve as a unique hash of rendered pixels.

The live path excludes pending, removed and incompatible records. Historical [reading sets](../../app/Models/AtlasReadingSet.php) allow deliberate replay of older evidence. Replay cannot recover a claim a reader never captured. A v6 result must never silently fill a pending v7 record.

## 4. What the intermediate representation means

[ReadsGeography](../../app/Services/Worldbuilding/Atlas/ReadsGeography.php) gathers and orders accepted evidence. [WorldTopology](../../app/Services/Worldbuilding/Atlas/WorldTopology.php) resolves it before layout. The graph travels with a projected definition under `rules.topology`.

| Structure | Meaning and invariant |
| --- | --- |
| `nodes[entryId]` | One canonical identity. Kind, nature, space role, layer, state and motion describe different properties. |
| `facts[]` | Evidence with subject, relationship, optional objects, value or amount, scope, source and quote. The graph can retain facts outside the active snapshot. |
| `spaces` | Independent coordinate frames. The conventional implicit frame uses key zero. |
| `parents` | Potential containment edges. A node may have several. |
| `memberships` and `membershipSources` | Resolved spaces per identity and the reason for each association. The reason is a summary. Inspect the underlying facts for all witnesses. |
| `links` | Connections between spaces for navigation. Connectivity alone does not imply common coordinates. |
| `views[space][layer][entry]` | Temporary membership sets controlling which charts to construct. |
| `realms[]` | Serialized charts. Each projected chart identifies its space and layer. |
| `rules.entities` | Manifestations keyed separately from the underlying `entryId`. |

### Trace one shared identity

Consider an identity **F** with evidence of membership in spaces **P** and **Q**. A direction is scoped to **P**. A second relation places a child **C** inside **F**. These symbols illustrate the data flow without adding records to a world.

1. The graph keeps one node for F and both membership witnesses. No coordinates have been chosen.
2. Direct membership resolves F to both spaces. Without a stronger local scope, C can inherit both through containment. A gateway link by itself would not justify this inheritance.
3. The compiler builds the appropriate views. The directional constraint participates in P. It gives no direction in Q. A manifestation in Q may require proposed placement.
4. Each chart gets its own layout. An editor move on one manifestation uses that chart's identifier. Inspection can still follow the canonical identity back to the same source.
5. The report counts F once. Counting chart objects would double-count it. An unresolved child needs its own explanation.

A nested space gets its own coordinate system. A water body can host a chart and appear in other frames when supported by evidence. A political territory can influence placement without generating a new coastline. A settlement can be a marker at world scale and the subject of a separate city map.

### Resolution order and defaults

The resolver distinguishes current evidence from historical and uncertain claims. It checks suspect classifications, reversed readings and relative phrases. It records parents, direct scopes, layer claims and crossings. `resolveMemberships` walks the containment graph with a current path and memoized results. Revisiting a node on the path identifies a cycle. Visiting a shared node through two completed paths is valid.

An independent space owns its frame. Direct space membership takes priority over inherited frames. In an ordinary world with no explicit spaces, eligible unparented identities can share the implicit frame. For unresolved identities the resolver repeatedly considers parents or local references, admitting a result only when the candidate set has one space. Marine associations and external manifestations are handled separately.

A layer is selected from local evidence, general evidence or the nearest applicable ancestors in that frame. **A resolved member without a layer still defaults to surface.** An entity without a resolved space does not qualify for this fallback. This convention makes ordinary worlds easy to use. It remains a design risk for a new world where the natural default is something else.

Chart IDs use `s<space>-<suffix>`. Surface, sky, underground and undersea keep their established suffixes. Other layers use the first 14 hexadecimal characters of a SHA-256 digest of the layer key. A manifestation uses `e<entry>-<chart>`. Appearance presets are independent of this rule. Adding a palette cannot change saved placement keys. Renaming a custom layer can. There is no fixed count of available spaces or layers, although the finite suffix has a theoretical collision risk and the renderer has practical resource limits.

## 5. From evidence to a chart

For an ordinary new v7 draft, [AtlasCompiler](../../app/Services/Worldbuilding/AtlasCompiler.php) takes the projected path even for a single continent. Adding a new trait such as movement should not switch the entire world to another solver. Older compatible readings and retained surfaces can use the original path. A baseline that would have to cross incompatible coordinate frames is rejected.

[ProjectsGeography](../../app/Services/Worldbuilding/Atlas/ProjectsGeography.php) processes the surface first **when present**. It can then reference a surface host from another layer in the same space. Surface coordinates are cleared between spaces. A world with only submerged or floating features can have no surface chart.

| Stage in `projectLayer` | What to inspect |
| --- | --- |
| `selectChartFacts` | Scope by subject, space and layer. Retain eligible surface references, named facing sides, alternatives and uncertain extent suggestions separately. |
| `resolvePolarExtents`, `selectSnapshot`, `chartSkyCorridors` | Apply supported interpretations of polar evidence, movement and local route stops. Keep alternatives out of simultaneous permanent placement. |
| `findContainers` | Choose a local host for the operations that require one. The canonical graph still has the other edges. |
| `solveChart`, `alignToSurface` | Compute local signatures, recover eligible prior points, solve and align supported vertical relations. |
| `projectLand`, `placeContinentalParts`, `placeProjectedInteriors`, `alignChartSites` | Convert points to connected land, islands, water, ranges, regions and attachments. A local shape override must not leak into the next chart. |
| Checks, roads, sea links, environment, `describeChart`, [Strata](../../app/Services/Worldbuilding/Atlas/Strata.php) | Emit testable claims, descriptive overlays, evidence, links and local relief. Restore canonical classifications. |

### Compatible statements and real conflicts

A direction **in** a space constrains a sector. A direction **from** an entity constrains a relative displacement. A position **between** two locations constrains a third point. Membership of an island group can coexist with all three. Discarding these as competing parents would lose information.

Compare opposite bearings only after checking subject, reference, space, layer, time and certainty. Opposite directions to the same reference in the same current context warrant investigation. Two different historical accounts may both be valid. A placement failure can also arise from crowding, a poor interpretation or a locked point. The solver cannot establish which passage of canon is wrong.

**One important approximation** is that the final unpinned `between` correction uses the arithmetic midpoint. Ordinary language can also mean any location along a corridor. If an author establishes unequal distances to both ends, inspect that interpretation before adjusting global spacing.

## 6. Layout and calibration

[SpatialLayout](../../app/Services/Worldbuilding/Atlas/SpatialLayout.php) solves a chart in a local frame and fits it to **2048 × 1280** units. These are logical units. A kilometre conversion exists only where measurements support one.

1. Sort identities. Mix the world seed with the chart ID. Use the local ID and mixed seed in opposite orders for angular and radial samples. The square root of a uniform radial sample avoids concentrating the initial points at the centre. The initial ellipse uses radii 630 and 320.
2. Start with a characteristic radius by kind. Examples are 300 for a supercontinent, 148 for a continent, 90 for an archipelago and 56 for an island. These priors are adjustable estimates. Counts, children, explicit sizes, relative relationships and calibration can change them.
3. Build ordering, containment, permitted overlap and size relations. Detect cycles, budget room for children and estimate land shares. Keep a sheltered island separate from its enclosing mainland.
4. Initialize directions and interiors. For a chart requiring relaxation the implementation uses ten directional passes and 160 bounded placement passes. Each placement pass clamps roots, separates siblings, applies local constraints, repeats absolute constraints, contains children and restores retained points. Final corrections include midpoint placement.
5. Check remaining errors, fit and report scale. A sole mainland can use more of a chart. Prior points restrict global refitting. The renderer may subsequently move a site to legal land or shore.

Sibling separation sorts horizontal intervals, keeps active candidates and tests nearby pairs. A typical group of size *n* costs approximately O(n log n + candidate pairs) per pass. A dense group can still approach quadratic work. The nominal separation factor is 1.08 times the sum of clearance radii where overlap is disallowed. This drafting preference says nothing about the physical width of an ocean. Ocean hosts, passages and sheltered coasts need different treatment.

Why use bounded iteration? It gives a stable amount of work and predictable ordering under competing local constraints. It does not prove optimality or even feasibility. An early stop, a different sorting rule or a different weighting can change accepted maps. A solver rewrite should demonstrate improved satisfaction on a specific failing world under the same inputs.

### Converting physical evidence

[PhysicalScale](../../app/Services/Worldbuilding/Atlas/PhysicalScale.php) works per chart. These are the key computations.

```text
diameter inferred from area A       = 2 × sqrt(A / π)
sample from diameter D and radius r = D / (2 × r)
sample from a direct distance d     = d / max(430, 1.3 × (r₁ + r₂))
anchored direct sample              = d / distance(previous points)
```

The constants give the initial direct-distance estimate room to separate endpoints. Established samples take precedence when available. The sorted sample at index floor(count / 2) supplies the conversion, which means the upper middle sample for an even count. The chart fit adjusts the reported conversion. Converting area to a disk cannot recover a long narrow shape.

For a numerical check, a diameter of 600 km and a draft radius of 150 units give 2 km per unit. If fitting halves every length on the chart, the final diameter is 150 units and the conversion becomes 4 km per unit. Reusing the initial conversion after fitting would halve every reported distance. This calculation assumes a uniform fit and no stronger calibration samples.

A route length can bound straight-line separation. It cannot establish that the route is straight. Travel durations can inform comparisons for a common origin and mode. There is no general assumption about travel speed. The browser checks supported direct distances after snapping with a 5% tolerance. Percentage claims also require a denominator. A share of a component of a joined continent can differ greatly from a share of the entire chart.

## 7. Physical rendering and verification

The PHP definition contains instructions and evidence. [worldFormat](../../resources/js/atlas/engine/worldFormat.js) and [generator.world](../../resources/js/atlas/engine/generator.world.js) connect those instructions to the JavaScript engine. [Grid workers](../../resources/js/atlas/engine/gridWorkers.js), [landmass generation](../../resources/js/atlas/engine/generator.landmass.js) and [climate](../../resources/js/atlas/engine/generator.climate.js) do the expensive physical work. The engine reuses existing raster and editor machinery.

- [ShapesIslands](../../app/Services/Worldbuilding/Atlas/ShapesIslands.php) owns island arrangements, population, clearance, orbits and alternative sites. An evidenced group can have many generated members without inventing individual canon records.
- Terrain, climate and geology have distinct meanings. Older `wet` and `arid` terrain values become climate claims. A `cavern` becomes a geological claim. A climate can influence several biomes. Unknown environmental evidence must remain reviewable even when there is no corresponding brush.
- [Chart areas](../../resources/js/atlas/engine/chartAreas.js), [passages](../../resources/js/atlas/engine/seaPassages.js) and [overlays](../../resources/js/atlas/engine/projectionOverlay.js) represent different aspects of the same geography. An overlay can communicate a region without asserting a surveyed boundary.
- A vertically joined polar edge is one supported projection convention. It cannot express arbitrary non-Euclidean surfaces. Counted inlet construction currently requires a supported joined coast and approach.
- [City generation](../../resources/js/atlas/engine/generator.city.js) uses a settlement and relevant local claims. District groups and landmark bearings can be meaningful. Buildings and streets are procedural. The current city coastline supports north and south.
- Historical views reconstruct one retained account with applicable context. Undated accounts are kept separate. A route, phasing position or apparent orbital path can illustrate movement without determining its exact timetable.

### How to diagnose a wrong map

| Symptom | First evidence to inspect | Question to answer |
| --- | --- | --- |
| A named place is missing | Source record, pending list, accepted quotation and coverage result | Did extraction recognize an identity and its relation? |
| An entire branch is missing | Graph memberships, cycles, source reason and unplaced dependency | Is an ancestor unresolved or in another time state? |
| A place appears in the wrong space | Direct scopes, inherited parents and crossings | Was travel mistaken for membership? |
| A continent looks too small | Initial kind, measurements, stated denominator, chart fit and final dry area | At which step did the scale change? |
| Islands touch a continent | Solver points, clearance radii and final channel samples | Does the generated coast intrude even when centres are correct? |
| A saved correction appears lost | Revision, chart ID, entity key, state and adopted foundation | Has the frame changed or has a saved adjustment become dormant? |
| A browser check fails on good points | Actual raster, snapped locations, route and validator inputs | Did the renderer move the feature or measure a different property? |

A coverage flag, an undrawn identity, a compiler warning and a failed browser check count different things. They cannot be combined into an accuracy percentage. A passed continuity check can coexist with a poor coastline. Visual review against the cited text remains necessary.

## 8. Reproducibility, edits and revisions

There are three independent sources of stability.

1. **Recompile from scratch.** Keep accepted readings and their order, world metadata used during loading, compiler version, seed and baseline fixed. The compiler makes no model call. Current world names, entry lookups and calendar information can matter. A reading set alone is not a complete historical snapshot of application state.
2. **Update a draft.** A matching seed and chart ID allow comparison of local signatures. The signature includes kind, nature, settlement type, motion, sorted unique outgoing claim fields, surface references and the chosen host chain. Matching sites can reuse the previous solver point. Incoming relationships and every possible quote interpretation are not exhaustively represented by that key. Inspect new conflicts around pinned sites.
3. **Retain author decisions.** [Editor state](../../resources/js/atlas/engine/stateSchema.js) holds placement corrections separately. A missing manifestation can leave a correction dormant. Removing an edited chart with coastline strokes can block an in-place update. [AtlasJobs](../../app/Services/Worldbuilding/AtlasJobs.php) and [AtlasGeometry](../../app/Services/Worldbuilding/AtlasGeometry.php) handle establishing, proposals and layouts. See the [foundation contract](FOUNDATION_CONTRACT.md).

A previous definition supplies preferred existing points. An established baseline carries retained physical terrain. Passing one in place of the other would confuse a suggestion with a preservation requirement. Use a separate draft when the coordinate systems are incompatible. Opening a saved format 3 definition does not require extraction. The installed renderer can evolve. Preserve a preview or verified foundation for exact archival comparison.

## 9. Maintenance pass and performance

The comparison here starts with the **already redesigned** compiler immediately before this cleanup. It does not measure the difference between v6 extraction and v7 extraction.

| Area | Change | Cost or remaining risk |
| --- | --- | --- |
| Reading and coverage | Index pending keys, reuse decoded readings and avoid duplicate gap discovery when there is no review. | Rechecking stale fingerprints and scanning names still take time. |
| Fact lookup | Build ordered indexes lazily by type, subject and subject plus type. Collect missing identity citations in one pass. | More PHP array entries. Replacing the active facts requires invalidating the index. |
| Topology | Isolate membership resolution. Replace five depth-limited walks with cycle-aware traversal. | A very deep host chain still consumes time and memory. |
| Chart projection | Split the long projection method into named stages. Group graph evidence once by subject. Remember the local surface index for sky landings. | Scope filtering still scans facts per chart. |
| Layout | Preselect repeated constraint subsets and cache stable bounds and counts outside inner loops. Preserve ordering and pass counts. | Dense local collision work still dominates difficult layouts. |
| Identity and geometry | Separate chart suffixes from styles. Move island geometry into its own trait. Clear per-run alternatives and extent hints. | Traits still depend on compiler-owned mutable state. |

For *F* facts and *M* manifestations, rescanning the whole graph for each manifestation could inspect roughly F × M records. Grouping evidence once costs O(F) plus the citations actually visited. The same idea changes repeated subject lookups into a keyed lookup and a scan of that subject's matching facts. This does not make the whole compiler linear. The resolver's repeated inference, chart filtering, ancestor walks and dense packing have different costs.

### Measured local results

| Reference | Median before | Median after | Change | Observed range after |
| --- | ---: | ---: | ---: | ---: |
| Asprino 9 | 130.25 ms | 107.77 ms | 17.3% less time | 102.90–116.90 ms |
| Vaelora | 505.47 ms | 275.83 ms | 45.4% less time | 265.74–306.89 ms |

Each run loaded the accepted set once and called `compile` nine times with the draft seed, discarding two warmups. The timed work includes source fingerprinting and compiler database lookups. It excludes provider latency, fetching the reading set, browser terrain, editor rendering and saving. The PHP process high-water readings stayed at 40 MiB after the first reference and 50 MiB after the second, before and after. These cumulative allocator figures cannot isolate the memory cost of an index.

These are local sequential measurements with seven timed samples each. They show a reduction on these inputs. They do not attribute percentages to individual edits, predict production latency or establish performance on hundreds of planets. No provider requests were made in this pass.

## 10. Evidence for the freeze

### Measured again during cleanup

| Comparison against the pre-cleanup implementation | Count |
| --- | ---: |
| Retained reading sets compiled with one comparison seed | 17 |
| Actual draft seeds including one city | 7 |
| Same-seed updates supplying previous geography | 6 |
| Historical account calls including unresolved outcomes | 12 |
| Coverage and current source fingerprint pairs | 7 |
| **Matching comparisons** | **49 of 49** |

The local harness compared SHA-256 hashes of serialized results with ordering and zero fractions preserved. Full compiler returns included definition, report and source. The set of comparisons overlaps intentionally. It covers multiple operations on the same worlds. Identical results can reproduce an old mistake.

The additional depth regression demonstrates a deliberate change outside those baselines. With 25 nested regions between a settlement and its continent, the previous compiler omitted the settlement from the landmass anchors while reporting no undrawn identity. The corrected compiler emitted the settlement attachment. The regression checks that attachment directly.

[The atlas checks](../../tests/atlas.php) passed **150 checks** with the 17 retained sets. The synthetic portion runs with an in-memory database. On a restored local database pass the actual retained set IDs to `php tests/atlas.php` to exercise those replays as well. `composer verify` passed PHP references, syntax, formatting, lint, routes, Blade compilation and the frontend build.

### Earlier visual and provider evidence

The preceding exercise used local author-data copies and five deliberately varied example worlds. This cleanup preserved the inputs to the unchanged renderer. Browser observations below come from that earlier exercise. No new visual comparison or provider run was performed for the cleanup.

| Reference | Identities | Drawn | Other outcomes | Compiler issues | Browser checks |
| --- | ---: | ---: | --- | ---: | ---: |
| Asprino 9 | 52 | 46 | 6 undrawn | 82 | 62 of 62 |
| Vaelora | 157 | 147 | 10 contextual | 281 | 291 of 291 |

The first reference exercised separated spaces, shared water, large landmass ratios, island clearance and five distinct inlet openings. The second exercised a connected mainland, enclosed water, region shares, detached continents and sky travel. Its smaller continents occupied about 7–8% each against a 5% target. This is a known approximation even with the recorded checks passing. The coverage audit retained six and seventeen possible gaps respectively.

The five examples exercised multiple planets, one mainland, a city, submerged geography and a subterranean world with two past accounts. The 57 structured example entries went through the configured reader. The browser reported 56 current checks and two individual historical checks passing. Those examples provide range evidence. They cannot estimate reliability on a random author's prose.

## 11. Review questions and release policy

| Question for engineering review | Current position | Evidence that would justify reopening it |
| --- | --- | --- |
| Should an unspecified layer inherit a world-specific default? | Retain surface after membership is known. | A non-surface world where several otherwise valid places are stranded on an invented surface. |
| Should a site move when only incoming evidence changes? | Preserve eligible prior points and surface conflicts. | A reproducible update that fails while a fresh compile with the same facts succeeds. |
| Should scale outrank spacing? | Retain approximate calibration, clearance and post-render checks. | Explicit measurements consistently outside tolerance despite a feasible alternative layout. |
| Should the reader see more records together? | Keep targeted reviews and deterministic reconciliation. | Repeated omissions that require comparing distant passages. Measure added tokens and false positives. |
| Should charts be built lazily? | Keep the existing worker path. | A representative large world exceeds an agreed memory or interaction budget. Profile browser grids separately from PHP. |
| Should the solver change? | Keep deterministic iteration and diagnose residuals. | A small feasible example that consistently violates a material relationship after rendering. |

### How to extend the compiler without teaching it a particular world

Start by deciding which information is missing. A statement already present in the graph should not require another provider call merely because the renderer cannot draw it.

1. If the quotation is missing, inspect source selection and the reader. Version a changed interpretation contract. Test disagreement and obsolete readings.
2. If a claim is present but absent from a view, inspect spatial scope and time in `WorldTopology`. Add a counterexample where the same relation does **not** imply membership.
3. If the right chart contains the wrong constraint, inspect `selectChartFacts`. State how the new relation composes with existing directions, scales and multiple hosts.
4. If the solver is wrong, define a measurable property and test a conflicting case. Keep stable ordering and explain what should happen to pinned sites.
5. If terrain breaks a good placement, change the relevant generator and add a check against the physical result. Keep the source claim visible if no faithful rendering exists.
6. Replay accepted sets with and without prior points. Compare edits, reports, historical accounts and the rendered consequence. Decide separately whether a map source version, definition change or data migration is warranted.

**Release policy.** Deliver PHP, prompts, schemas and frontend assets together. Restart long-running workers through the normal release workflow. This cleanup requires no migration, new extraction contract, mass reread or historical rewrite. An existing draft that suffered the depth defect needs recompilation to gain the missing attachment. Review it separately before adoption. No production action was taken.

**Where to stop.** Keep the two approved references stable and investigate the first concrete mismatch in the next unfamiliar world. Record the source evidence, graph, local constraints, emitted geometry and final measurement. Fix the earliest stage that lost the intended meaning. A world name, record ID or expected screenshot must never select a production behaviour.
