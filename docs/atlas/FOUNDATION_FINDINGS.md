# Phase 0 • history, storage, previews and queue • 2026/12/19

[Contract](FOUNDATION_CONTRACT.md) • [Plan](IMPLEMENTATION_PLAN.md) • [Engine findings](ENGINE_FINDINGS.md)

Claude's Phase 0 evidence and review of the contract draft. Production was read only (`ssh anubis`, tinker reads, one `scp` of a saved preview). Revision 12–20 snapshots were copied to a private scratch directory and replayed with the engine at 93c394a in Node. No AI calls, no writes, no tracked source changes. The measurement and preview scripts are temporary and live outside the repository.

## Historical inventory

Anubis holds three atlas maps, all in world 2.

| Map | Kind | Versions | Saved images | Engine labels | Snapshot JSON |
|---|---|---:|---|---|---:|
| 1 Vaelora atlas | multi-realm, built from records | 20 | revisions 8, 12, 17, 20 (all files present) | atlas-1 ×13, atlas-2 ×7 | 2.1 MB |
| 3 Auregate | city, built from a settlement | 4 | revision 3, with `.layout.json` | atlas-1 ×3, atlas-2 ×1 | 4 KB |
| 2 Auregate | city, archived | 2 | none | atlas-1 ×2 | 1 KB |

- `studio_map_versions`: 26 rows, 2.6 MB with indexes. `studio-maps/`: 6 files, 7.1 MB.
- `atlas-baselines/1/` holds three 81,920-byte masks named by **version id** (15, 18, 23), not by revision, with no engine version in the key.
- `studio_world_geography_records`: 1,334 rows, one per record (unique on world and record key). Earlier readings are overwritten, so no historical reading set can be rebuilt. A record of which reading produced which revision has to start now.
- **The saved images are not map images.** Revision 20's PNG is a 1837×963 capture of the editor viewport, with letterboxing, labels, territory overlays and the current view and zoom. Its size and framing depend on the author's window. Saved images cannot serve as comparable thumbnails or as evidence of geometry. Keep them as "what the author saw".
- **Revision 12's surface land field is identical to revisions 17, 19 and 20** (same `F` hash) when replayed with today's engine. Its elevation and biome fields differ. Preservation kept land and water exactly, but relief and biomes changed between 12 and 17. An author would see that as their approved map changing.
- Every saved revision from 12 onward replays headless today. Revision 18 reproduces 39 rivers against 93, matching Codex's measurement.

**Proposal for legacy history.** Mark revisions 1–20 `legacy`. Show the saved image where one exists, and a headless replay labelled "redrawn with the current engine" otherwise. Do not generate foundations for them. The first foundation comes from whichever revision Tapuwa establishes.

## Storage measurements

A replay of revisions 12, 17, 18, 19 and 20 gives three realms per revision, each 1024×640, with fields `F` and `H` (Float32) and `id` and `bio` (Uint8).

| Field (surface, revision 19) | Raw | gzip 6 | brotli 5 |
|---|---:|---:|---:|
| F | 2,621,440 | 1,601,336 | 1,565,833 |
| H | 2,621,440 | 481,505 | 476,183 |
| id | 655,360 | 7,266 | 4,507 |
| bio | 655,360 | 16,545 | 13,805 |

- Underground `F` is the second-largest field (1.77 MB gzip from revision 17 on). Sky fields are small (under 50 KB).
- **Deduplication is needed.** Five revisions are 60 field blobs, but only 34 are unique: 55.7 MB raw, 8.2 MB gzip.
- **Brotli saves about 4% over gzip.** Use gzip: it is native to both PHP and Node.
- **Loading is cheap.** Decompressing every field of a revision takes about 30 ms in Node.
- **Tiles beat whole fields for local changes.** Fields split into 64×64-cell tiles and addressed by SHA-256 give 160 tiles per field. On revision 19 I touched every `F`, `H` and `bio` value in Codex's 120×120 island window. Storing that change took 27 new tiles (18 KB gzip) instead of three new whole fields (2.05 MB): about 1%. The window is mostly ocean, so land-heavy windows will cost more, but the ratio follows the area changed.
- **Derived data that rivers depend on.** `hyd` holds `rivers` (93 polylines, 139 KB JSON, 60 KB gzip) plus `lake`, `lakeF` and `acc` arrays. `territory.owner` is already a Uint16Array. `territory.footprints` currently carries raw cell-index lists in JSON. Persist those as fields, not as JSON lists.
- **Anubis capacity.** 29 GB free of 50 GB; 2 CPUs; 3.9 GB RAM (2.3 GB available), shared with three other sites and two Horizon daemons.

- **Sprites need their own records.** Codex's report ([PHASE_0_ENGINE_REPORT.md](PHASE_0_ENGINE_REPORT.md)) shows that the sky grid leaves out the 29 independent sky islands (1.66 MB gzip as local fields) and 4 independent surface islands (234 KB). Each sprite is a small local grid. Store it as one content-addressed blob per sprite, plus chart position, drift and host. Tiling a sprite gains nothing.

**Recommendation:** tile-addressed fields. Each tile is the canonical uncompressed little-endian bytes of a 64×64 block, hashed with SHA-256 and stored gzip-compressed at `atlas-geometry/{h0h1}/{hash}.gz`. A manifest lists the tile hashes of each field, with type, dimensions, origin and scale. A revision that changes nothing new costs only its manifest. History is protected by never deleting a hash that any version or pending proposal references.

## Preview prototype

A Node script renders a foundation preview without a browser or canvas package:
- It calls the engine's own `A9.raster.shade` with stubbed `ImageData` and `document.createElement("canvas")` that only capture `putImageData`.
- It composites land over water, draws rivers from `A9.raster.drawRivers` as thin lines, box-downsamples, and encodes PNG with `node:zlib` (`deflateSync`, `crc32`).

| Revision 19 | Size | PNG | Render time |
|---|---|---:|---:|
| surface | 512×320 | 219 KB | 543 ms |
| sky | 512×320 | 72 KB | 575 ms |
| underground | 512×320 | 105 KB | 422 ms |

- At 256×160 the surface preview is 54 KB.
- `buildWorld` takes about 1.7–1.8 s. The whole run peaks at about 160 MB RSS (200 MB when building five revisions in one process).
- The output uses the engine's shading and palettes. It matches revision 20's saved capture in land shape. It has no labels or overlays.
- Revisions 18 and 19 are clearly told apart: revision 18 lost the northern, eastern and southern extensions of Avaroth.

**Proposed split:** history and review show this deterministic, fixed-size preview for every revision and proposal, made in the same job that produces the foundation. The editor capture stays an optional extra. Labelled previews can follow once the engine renders labels to pixels.

## Queue design

**What exists today.**
- `QUEUE_CONNECTION=sync` locally and on Anubis. No supervisor worker runs for dreamerspalette.co.za. The only `queue:work` on the server belongs to the blogs site. The `jobs`, `failed_jobs` and `job_batches` tables exist.
- **Atlas reading** writes a `studio_world_atlas_readings` row, launches `setsid nohup artisan studio:atlas-read {id}`, and recovers stale rows from the scheduler every minute through leases.
- **Editorial analysis** uses the `background` driver: in-process and not durable. It recovers through its own lease columns and the scheduler.

**Third-use rule.** Atlas foundation work would be the third hand-built durable background mechanism.

**Recommendation (decision for Tapuwa):** run a Forge queue worker for dreamerspalette.co.za, on the `database` connection with a dedicated `atlas` queue: `--queue=atlas --timeout=300 --tries=1 --memory=512`, one process.
- The proposal or foundation-job row stays the business record: status, progress, error, lease. The queued job only executes, so a lost job is recovered by re-dispatching from the row.
- One atlas job at a time per server; the machine has 2 CPUs and shared memory.
- If a worker is not wanted, extract the reading's launch, lease and recover pattern into one shared concern and use it for both. Do not copy it a third time.

**Process limits** for each Node call:
- `node --max-old-space-size=768`, a 120 s Symfony Process timeout, and the job's own 300 s ceiling.
- Progress is written to the row between operations (build, validate, render), not streamed.

**Transport.**
- The manifest is JSON on stdin, and the result is JSON on stdout.
- **Buffers never pass through pipes or PHP memory.** The CLI reads tiles by hash from the store and writes new tiles into a per-job staging directory.
- PHP verifies every staged hash before it moves a tile into the store and before it references the tile. A failure deletes the staging directory and leaves the established map untouched.

## Review of the contract draft

Agreed: the boundary table, the required records, append-only acceptance, the failure categories and the gates. Items to settle before v1:

1. **Zoomed rendering reads procedural definitions, not stored fields.** `raster.renderTile` (`renderer.raster.js:748`) calls `generator.computeGrid(R.ctx, …)` at up to 12 octaves for detail tiles. Frozen 1024×640 fields cannot supply zoomed detail. After an engine change, a zoomed view would re-derive coastlines that disagree with the stored field. The contract needs a rule: **at any zoom, rendering must not contradict the stored fields.** Options for Codex:
   - (a) constrain detail tiles to the stored sign of `F`, blending only within a coastal band;
   - (b) pin the engine version per foundation for detail tiles;
   - (c) store a higher-resolution band along established coasts.

   I lean to (a), with (b) as a fallback.
2. **`render` should return RGBA buffers with no DOM.** The prototype shows the stubs work, but they rely on internals. A pixel-buffer API keeps the CLI independent of renderer internals.
3. **Checksum scope.** SHA-256 over each tile's canonical uncompressed little-endian bytes, and SHA-256 over the canonical manifest JSON (sorted keys, no whitespace). The manifest hash is the foundation's identity.
4. **Owner lookup.** `grid.id` is an index into the realm's landmass draw order, which changes when landmasses are added. Every foundation stores its lookup table. Owner fields are Uint16 (`territory.owner` already is), which removes the 255 limit.
5. **Fields per realm.** `F`, `H` (Float32); `id`/owner (Uint16 with lookup); `bio` (Uint8); `territory.owner` (Uint16); and, if rivers are preserved, `hyd.lake`, `hyd.lakeF`, `hyd.acc` and the river polylines. Codex to confirm which hydrology arrays are inputs and which are derived.
6. **Reading sets.** Claude adds append-only reading history: a row per record reading, plus a current pointer. A reading set is the hash of its sorted record readings. A foundation and a proposal reference a reading-set hash, never "current readings".
7. **Previews in the contract.** `render` must produce a fixed-size, deterministic preview from a manifest alone, so that a revision's preview does not depend on anyone opening the editor.

## Next steps (not started; wait for the contract to settle)

- Migrations: reading history, foundation and proposal records, version metadata.
- `resources/atlas/cli/` adapters over `A9.foundation.*`.
- The atlas job runner, the preview store, and the history UI with legacy revisions.
