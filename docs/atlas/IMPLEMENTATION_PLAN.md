# DreamersPalette Atlas • engineering handoff
2026/12/19 • Phase 0 authorised locally • No production changes authorised

The author establishes a map once. Adding a village should show a village on that map. Experiments never replace it. History shows what was accepted and lets the author return to it.

## Starting work

Read [the proposed interface](FOUNDATION_CONTRACT.md) before coding. Both agents branch from the same documentation commit on atlas/integration. Claude creates a sibling worktree with `git worktree add -b atlas/foundation ../DreamersPalette-foundation atlas/integration`. Codex uses ../DreamersPalette-engine. Keep the original checkout on atlas/integration for the shared documents. Do not switch branches in another agent’s checkout.

Claude can begin history inventory, private storage measurements, a thumbnail prototype and the queue design immediately. Codex starts the geography experiments. Use existing production-derived inputs locally, never commit private snapshots. Exchange results and objections through Tapuwa. Review the contract together before building anything that depends on its format. Independent fixes can proceed in parallel. Codex integrates reviewed commits at each checkpoint. Neither branch deploys.

## Author journey

1. Read the records with an up-front estimate. Explain missing, failed and outdated readings. Opening a saved atlas, exploring alternatives and restoring it require no AI call.
2. Show candidate maps. “Establish this atlas” records an explicit author decision. Saving a preview or opening a map cannot approve it.
3. New writing creates a review showing additions, changes, conflicts and what stays fixed. Offer keep, accept or open the source entry. Show changes on the map before acceptance.
4. Let the author name milestones, compare versions and restore an earlier map as a new revision. Keep historical previews available. Put seeds, checks and engine details under advanced diagnostics.

## Evidence guiding the work

The unrestricted revision 18 lost three regional extensions when v6 omitted their structured facts. Preservation concealed that loss. The frame fit happened before later placement adjustments and terrain extensions. Deepways already had six nodes in three disconnected pairs in revision 17. A whole-mask equality check rejects additions. Only four of the first twenty revisions had previews. Historical readings were overwritten. These are diagnostic examples, never rules keyed to a world or entry.

## Ownership

| Work | Responsible | Files |
|---|---|---|
| Extraction rules, prompt, voting, provenance, reconciliation | Codex | GeographyExtraction.php, resources/atlas/extraction/**, config/atlas.php |
| Compiler stages, fixed placements, conflicting constraints, feature changes | Codex | app/Services/Worldbuilding/AtlasCompiler* and Worldbuilding/Atlas/** |
| Generated geometry, drawing, labels, geometry differences, validation, engine compatibility, preview pixels | Codex | resources/js/atlas/engine/** |
| Node entry points, process limits, queues, image encoding and storage | Claude | resources/atlas/cli/**, resources/atlas/surface.mjs, jobs, new persistence config |
| Scheduling, progress, costs, reading history and proposal creation | Claude | AtlasReading.php, studio:atlas-read, scheduler, WorldGeographyRecord persistence |
| Storage, approval, snapshots, restore, concurrency and permissions | Claude | WorldMap, MapVersion, proposal models, new migrations, routes, policies, controllers |
| Author workflow, editor host, save integration, review, history and diagnostics | Claude | Atlas and Maps Livewire classes and views, resources/js/atlas-editor.jsx, resources/js/atlas/** outside engine, related styles |
| Contract and integration branch | Codex edits and merges, Claude reviews | docs/atlas/FOUNDATION_CONTRACT.md |
| End-to-end verification | Claude runs author workflows, Codex independently measures outputs | Shared evidence, separate scratch directories |

Claude owns storage of reading outcomes. Codex must provide a single agreed handoff from GeographyExtraction to that persistence code before new outcomes replace old ones. Neither side edits the other's files. Use separate worktrees, local databases, queues, caches and blob directories. Start atlas/engine and atlas/foundation from the same atlas/integration commit. No changes to master, production reads beyond authorised diagnostics, live AI runs or deployment without authorisation.

## Shared contract to settle at checkpoint 0

- Codex's PHP compiler consumes an immutable reading set and established placements. It returns intended feature changes, dependencies, source evidence, missing facts and conflicts. The application orchestrates it. No layout calculations in controllers, jobs or CLI adapters.
- Codex exposes build, apply, diff, validate and render under A9.foundation. Claude's CLI transports versioned JSON manifests and binary buffers and encodes previews. The browser and CLI use the same geometry implementation. Neither the compiler nor the engine writes atlas history.
- An accepted revision references immutable inputs, compiled definition, state, engine and format versions, seed, frame, resolution, per-realm fields, feature placements, edits, networks and previews. Store content by hash, verify on read, deduplicate unchanged blobs and protect all referenced history from cleanup. Benchmark storage on actual maps.
- Use stable entry keys, separate identifiers for independent footprints, and durable map-only IDs. Keep the owner lookup stable across additions. Separate physical land ownership from overlapping political, terrain and network membership. Preserve sky island geometry, movement and chart positions separately where a static grid is insufficient. Never apply baked strokes twice. Retain legacy absolute strokes and flag ambiguous relocation.
- A proposal records the base revision, source snapshot, type, candidate manifest, per-feature differences, dependencies, conflicts, author decisions and validation evidence. Alternatives use distinct seeds. A restore references saved content without regenerating it or rewriting canon. An engine upgrade requires review if established geography changes.
- Accept exactly the candidate reviewed. Partial acceptance requires a new preview and validation of the chosen subset and its dependencies. Verify blob integrity and validation against the candidate. In a short locked transaction recheck the base revision and relevant source fingerprint, authorise and append the accepted revision. Stale proposals require review again. Restore uses the selected historical inputs and checks the current head. Failed jobs leave the established map intact.
- Known contradictions require resolution. A missing fact never silently deletes geography. Show uncertain relationships and unmet canon checks separately from mandatory preservation, frame, containment and connectivity checks. Never invent routes to pass a check. Record pre-existing defects and allow faithful restoration without silently repairing them.

## Sequence and handoffs

0. Codex captures current outputs before changing generation. On a local production-derived copy compare revisions 17–20, including state and features. Use 19 as the author's reference. Prototype adding a detached island and a mountain near a watershed. Measure actual changed cells, seams, downstream effects, memory and time. Claude inventories retained assets, measures storage and prototypes history and queued preview handling. Agree file formats, errors and example requests before migrations or dependent implementation. If a river basin must change, expand the visible proposal or stop. Never silently widen the edit.
1. Codex separates compiler stages with output parity first. Independently repair missing regional extent evidence, final footprint fitting and network ownership. Verify unpreserved generation using revision 18's inputs where available. Claude builds immutable input capture, storage, historical previews, milestones and restore. Preserve compatibility with the existing reader and mask path until replacements work. Verify cold-cache reload, exact new-format restore and no changes to earlier snapshots.
2. Codex places additions around established features and reports geometry changes. Claude builds review, acceptance, rejection and stale proposal handling. Exercise settlement, mountain, island, contradiction, rename, archive, missing facts, manual edits and external canon updates. Check unchanged features across all realms and failure recovery.
3. Claude integrates alternative layouts, selective redesign and restoration, author explanations and optional city links. Codex supplies candidate generation, map overlays, independent sky and underground changes and final label work. Verify alternative rejection leaves the established atlas untouched.
4. Claude runs the integrated workflow in the real application. Codex checks all layers and overlay visually, records before and after images and measures geometry independently. Repeat with three unrelated natural-prose worlds through extraction, save, expansion and restore. Follow project instructions on manual verification. No automated tests unless requested. Report limitations before requesting release approval.

## Product defaults for review

Keep existing resolution per map with versioned dimensions. Preserve accepted land, water, elevation, ownership, placements, region boundaries, routes, edits and established rivers and biomes. Permit label reflow. Pin or store any derived geography needed for faithful restoration. A saved image is visual evidence only. Mark unsupported historical reconstructions as approximate. Keep archived land by default, allow map-only geography, and allow one primary atlas without deleting other maps. Treat revision 19 as a comparison reference only until Tapuwa explicitly establishes a version. Keep each phase independently reviewable. No automatic rollout.

See [initial engine measurements](ENGINE_FINDINGS.md) for the storage and watershed experiments.
