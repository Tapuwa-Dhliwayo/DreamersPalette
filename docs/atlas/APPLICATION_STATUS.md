# Atlas application workflow • status on 2026/12/20

Claude's side of the plan: persistence, jobs, history, proposals and the editor host. The engine and compiler are Codex's; see [the contract](FOUNDATION_CONTRACT.md), [engine progress](ENGINE_PROGRESS.md) and [coordination](COORDINATION.md). Nothing here is deployed.

## What an author can do

| Action | Where | What happens |
|---|---|---|
| See every revision | Maps → Atlas → Map history | Thumbnails per realm, origin ("Built from the records", "Saved in the editor", "New places added", "Restored from revision N"), milestones. Legacy revisions say they were redrawn by today's engine. |
| Name a milestone | Map history | One name per revision; can be renamed or removed. |
| Restore an earlier map | Map history → Restore this map | A new revision with that revision's geometry and settings; later revisions stay. A frozen revision restores to the same frozen foundation. |
| Open an earlier frozen revision | Map history → Open this revision | The editor, read only, from that revision's own verified bytes. |
| Establish the map | Atlas page → Establish this map, or Map history → Establish this map | Freezes the map as today's engine draws it (the picture shown) in a new revision, "Established from revision N". Until then the map cannot grow by checks. |
| Check for new geography | Atlas page, once established | Places what new records describe around the established map, in the background. |
| Try other layouts | Atlas page → Other layouts | Draws the whole world again with a new seed, beside the map; up to four are kept. Use this layout makes it the established map in a new revision; Discard drops it. Nothing changes until one is chosen. |
| Review and accept | Atlas page | Before/after pictures, the new places with type and host, what stays unchanged per realm, blockers and existing issues. Leaving places out checks again with the rest. Accepting makes a new revision. |
| Update from canon | Atlas page → Update this map from the records | Only for a map not yet established: redraws from the records, keeping land and water from a chosen revision. Refused on an established map. |

## How it is put together

- **Readings.** Every reading outcome is kept (`studio_world_geography_readings`). A build, rebuild or check captures the exact readings it used as an immutable `studio_atlas_reading_sets` row.
- **Foundations.** `AtlasGeometry` keeps content-addressed manifests and gzip blobs under `storage/app/private/atlas-geometry/`, verified on the way in, never overwritten. `resources/atlas/cli/foundation.mjs` is the only route into the engine: `build`, `render`, `propose`.
- **Revisions.** `studio_map_versions` gains `kind`, `manifest` (frozen revisions only), `reading_set_id`, `proposal_id`, `restored_revision`. Previews in `studio_map_version_previews`; milestones in `studio_map_milestones`.
- **Jobs.** `studio_atlas_jobs`, run by one detached `studio:atlas-job` worker at a time under a lease; `studio:atlas-job --recover` every minute restarts stopped work. Kinds: `preview`, `propose`, `establish`, `layout`.
- **Proposals.** `studio_atlas_proposals` binds the parent revision and base manifest, the reading set, the selected keys and the candidate manifest with its review and checks. Acceptance re-checks the parent and decides the proposal in the same transaction as the new revision.
- **Editor host.** A revision with a manifest opens from `…/foundations/{manifest}` and `…/foundations/{manifest}/blobs`; the browser verifies every SHA-256 before attaching. Read only: no save, no brushes, no Generate.

## Before release

- **Layouts.** `studio_atlas_layouts` keeps each layout's seed, reading set and frozen manifest; choosing one records the revision it became.
- **Migrations** `2026_12_20_000001` to `000006` (new tables and columns, plus a backfill of reading history).
- **Scheduler.** `studio:atlas-job --recover` joins the existing `studio:atlas-read --recover`. No queue worker is needed; the worker is launched with `setsid nohup` like the reader.
- **Node** on the server (`config('studio.node_binary')`); each engine process is capped at 768 MB and runs one at a time.
- **Storage.** Vaelora's 20 legacy revisions backfill to 60 previews. A frozen revision costs its manifest, about 490 KB of uncompressed JSON for Vaelora, plus only the blobs that differ from its parent: none for the village, 12 blobs (13 KB gzip) for the island. Manifests dominate, and could be stored compressed later. Backfill with `php artisan studio:atlas-job --previews=<map>`.
- **Secure context.** The frozen editor needs `crypto.subtle` and `DecompressionStream`, so HTTPS (or localhost).

## Open

- **Editing frozen maps.** Once a revision is frozen (an accepted addition), the editor is read only until the engine has a change protocol for frozen geometry. An author who accepts an addition loses manual coast and terrain edits on that map for now. This needs Tapuwa's attention before release.
- **Engine and compiler** (Codex): renames have no metadata-only operation; engine messages are not yet written for authors. The water-label and archived-continent failures are fixed in `c188a64` and were verified through this flow.
- **Not built yet:** selective redesign of one region, retiring archived places (waits on Tapuwa's decision on archived land). Layouts are compared by their surface picture only.
- **Verified only by hand.** Everything above was exercised in a private local database with Vaelora's production rows, through the real application in headless Chromium. The new places used in those checks were hand-made readings, not AI readings. No automated tests were written.
