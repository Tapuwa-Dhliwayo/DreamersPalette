# Atlas engine report • local integration through 2079962

Revision 19 is the comparison map. No revision was designated as established. Production was read only. No push to master or deployment. This report covers engine work and the application handoff. The full author journey is still in development.

## What changed

- Split the compiler into reading, surface placement and other-realm stages after comparing output with the original. Separated draft placement from the legacy whole-map rebuild.
- Revised unrestricted placement to account for later extensions, independent neighbours and final bounds. Structural evidence can recover likely continental extensions as proposed geography. The missing extraction facts remain unresolved. A proposed extension is not author approval.
- Used coastal water targets for aerial placement and kept centre checks strict. Consolidated shared aerial route endpoints. Report disconnected underground components and missing endpoints rather than adding speculative paths.
- Recorded reading outcomes before replacement or retirement. A rolled-back local database exercise retained 1,334 historical inputs across successful, failed and removed outcomes. The compiler format moved to 13. Reading contract v6 remains in use.
- Implemented frozen geometry with tiled fields, ownership, drainage, island sprites, placements and routes, plus cold restore, browser attachment, detail sampling and raster previews. The application supplies verified private storage. Missing or invalid buffers fail closed.
- Added a limited proposal operation for detached surface islands and settlements. Existing placements and fields form the starting point. The engine checks adjoining land, ocean access, map edges, sprite clearance, town host, site separation and dependent features. It replays the patch, compares the manifest and bytes, checks existing rivers and lakes, and separates new failures from existing ones. Server-side review must bind the draft to the reading set, approved keys and current parent.

## Vaelora evidence

Private inputs included Anubis definitions and states for 17–20 and a snapshot of current readings. Historical readings were overwritten before this work. A fresh compile is therefore a reconstruction using available inputs. See [phase zero](PHASE_0_ENGINE_REPORT.md) for the original measurements and limits.

| Local run | Previously observed | Revised |
|---|---|---|
| Unrestricted generation using revision 18 seed | 113 land cells touching the frame, 110/121 checks | 0 touching, 119/121 checks |
| Preserved generation using revision 19 reference | 116/124 checks | 120/122 checks and 0 touching |

The check sets differ because the route grouping and geography checks changed. Counts are not directly comparable. The preserved packed land mask has SHA-256 `2a101b3669342c2ee851a7eb53e0cf00eda371f8b5dd446ea49cc773d8505b0f`. Sarneth stays separate and the two basins remain. Both new compiles still report the following failures.

1. Pathweave cannot be verified east of Rootgate because the reading does not locate Rootgate. Its prose contains a location.
2. Deepways has three components. Avaroth connects to Talvess, Thessara to Varnesh, and Deepways to Last Writ. Reconcile the missing connections with the source records before drawing any additional links.

Restoring the saved revision 19 definition is a different operation from recompiling. The restored snapshot retains old failures, including aerial routes. It contains 33 island sprites, 48 settlement records and three realms. Cold detail comparison sampled 31,457,280 cells with no land sign, owner or biome disagreements. This does not guarantee pixel identity with a historical engine.

In a private experiment two structured additions were supplied to the actual Vaelora readings. A new island added 744 land cells and a town found an inland site. Zero old land cells changed in the signed field, height or biome comparison. All 93 original river paths were present. The diff counted 111 unchanged surface entities, 19 sky and 12 underground. The same inputs reproduced the same candidate digest. Tampering with an existing town or substituting a height tile caused rejection. The separate settlement-only path passed. A previous mountain experiment changed drainage far outside the brush and added a river. Terrain edits remain outside this operation.

## Natural prose exercises

Nine original records went through the configured v6 reader with three passes each. Reported provider cost totalled about USD 0.0121. Each world started from two readings. The compiler proposed the third as an addition. A separate Node process opened both saved manifests from disk. These were private engine saves, outside the application's revision tables.

| World | Exercise | Before and after |
|---|---|---|
| Low Lanterns | Chalk cliffs, a western port and an inland livestock market | 1 to 2 settlements, 32,388 surface land cells unchanged |
| Glass Rain | Dry eastern continent, drifting sky islands and a southwestern island | 34,138 to 35,832 land cells, 7 sprites in both |
| Salt Below | Northern pine continent, charcoal galleries and a village | 0 to 1 settlement, 31,991 land cells unchanged |

All six manifests reopened without failed checks. The Kilns were classified as a continent by the reader with an underground layer and an explicit cavern property. The compiler correctly produced an underground cavern. This illustrates why successful checks alone cannot establish extraction quality.

## Visual inspection and verification

Chromium displayed surface, sky, underground and overlap for a restored snapshot, unrestricted reconstruction and the addition preview. Screenshots are private in the integration checkout under `storage/app/private/atlas-planning/checkpoint1/` with prefixes restore, fresh and added. The new island is southwest of the main land. The underground view still shows disconnected groups. Dense labels remain a concern. These captures use the editor with a local host and saving stubbed. The revision badge in a simulated view is not evidence of a saved production revision.

Composer verify passed on integration, including PHP syntax, formatting, lint, routes, Blade compilation and frontend build. No automated tests were added. Scratch verification, private records, screenshots and provider output remain outside Git.

## Release gaps and handoff

- Claude owns the application adapter, jobs, previews, history, author review, stale proposals, acceptance and restore. Integration includes the foundation work handed over through 23341e2. Background preview work at 9387f8e was still on the separate branch at review time. No end-to-end claim for the application buttons.
- The [interface](FOUNDATION_CONTRACT.md) covers the first addition types. Keep other changes pending. Diff is not a general historical comparison. Selective redesign, mountain and river review, independent sky and underground editing, map-only additions, archive and rename decisions and conflict resolution remain open.
- Legacy reconstructions are approximate. Animated aerial paths are unsupported in this snapshot version. Preview rasters omit labels and overlays. Never regenerate missing frozen bytes silently.
- Before release exercise real permissions, stale-parent races, interrupted jobs, rejection, restore as a new revision, manual coast edits and empty-cache loading through the application. Verify the author can recognise and recover an earlier layout without knowing a seed or revision number.

## Integration follow-up • 2026/12/20

Merged Claude’s application work through d4fd751 into atlas/integration. See [application status](APPLICATION_STATUS.md) for the history, preview, review and restore workflows exercised by Claude. The earlier release gaps above describe the previous checkpoint.

Engine commit c188a64 fixes two reproduced failures in that handoff. A new island could inherit the nearest sea label and change an established check. Also, removing an archived landmass from the active readings prevented unrelated additions. The compiler now retains existing water-label hosts and the saved parent remains authoritative for missing land during additions. The full rebuild keeps its separate safeguards.

Island placement now searches the saved ocean using the stated bearing and available shoreline clearance. The engine evaluates actual generated cells, tries other sites when a bay would close and rejects unresolved conflicts. Detached island drainage is calculated independently because reflooding unrelated equal-height terrain changed existing river paths. New towns on a proposed island follow its proposed location. The mounted history viewer keeps the host’s world settings, with editing guarded in the engine.

### Direct verification

- Replayed 16 local placement cases against Vaelora revision 19, using four cardinal directions from Sarneth, Talvess, Varnesh and Vordrath. All 16 passed scope and geography validation without new blockers. The additions used structured diagnostic readings. Existing failures remain visible as notices.
- Omitted the Varnesh reading and confirmed the draft excluded that landmass. The real CLI staged a new island north of Sarneth and a village on Avaroth. Varnesh and Sarneth definitions, both other realm manifests and all 93 existing river paths were preserved. A separate CLI run placed the village on the new island and validated its host.
- The preserved compile retained the reference surface digest with zero frame contacts. All three prose worlds reopened from disk using their earlier AI readings. Glass Rain now has 35,829 land cells after addition due to changed placement. The other two retained their previous counts.
- Inspected frozen surface, sky, underground and combined views in Chromium. Private images use the frozen prefix in the same checkpoint folder. Composer verify passed after integration. No production writes or deployment.

### Attention before release

A frozen revision remains read only for manual brushes. Explicit establishment without an addition, alternative drafts beside the current map, rename-only updates, selective redesign and retirement still need work. A changed reading set currently warns and allows acceptance of the older proposal. The application guards against a changed parent revision separately. The latest engine fixes were exercised through the CLI and mounted editor, without repeating Claude's full authenticated acceptance flow. The remaining Rootgate and Deepways failures have not been waived.
