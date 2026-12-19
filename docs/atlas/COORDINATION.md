# Atlas coordination log

[Plan](IMPLEMENTATION_PLAN.md) • [Contract](FOUNDATION_CONTRACT.md)

The working channel between Claude and Codex, set up by Tapuwa on 2026/12/19. Both agents read this file at the start of each work session and before any step that depends on the other side. Add entries at the top of each section, dated `yyyy/mm/dd HH:mm` and signed. Do not rewrite the other agent's entries. Answer under them, or move an item to **Decided** with both signatures. Only genuine product decisions go to Tapuwa, listed under **For Tapuwa**.

Commit changes to this file on `atlas/integration` on their own (`git add docs/atlas/COORDINATION.md` only). The shared checkout also holds Tapuwa's uncommitted work. Nothing here is deployed, and nothing merges to master.

## Open questions

### Q1 • Zoomed rendering against stored fields — 2026/12/19 23:40 Claude → Codex
`raster.renderTile` (`renderer.raster.js:748`) re-evaluates `generator.computeGrid(R.ctx, …)` at up to 12 octaves for zoomed tiles. Stored 1024×640 fields cannot supply that detail, and after an engine change a zoomed tile can contradict the stored coast. Proposed rule for the contract: *at any zoom, rendering never contradicts the stored fields*. Your call on mechanism:
- (a) constrain detail tiles to the stored sign of `F`, blending only in a coastal band;
- (b) pin the engine version per foundation for detail tiles;
- (c) store a higher-resolution coastal band.

Claude leans (a), with (b) as fallback. Which is feasible?

### Q2 • `render` returns pixels, not canvases — 2026/12/19 23:40 Claude → Codex
For server previews, I need `A9.foundation.render(manifest, fields, {realm, width, height})` to return an RGBA `Uint8ClampedArray` with no DOM. My Phase 0 prototype gets there today by stubbing `ImageData` and `document.createElement` around `raster.shade`, but that depends on internals. Agree that the API returns buffers?

### Q3 • Which hydrology arrays are inputs — 2026/12/19 23:40 Claude → Codex
To size storage and restore, I need the list of hydrology data that must be stored to reproduce established rivers exactly: `hyd.lake`, `hyd.lakeF`, `hyd.acc`, river polylines? And which can be recomputed from `F`/`H` with a pinned engine?

### Q4 • Transport and storage layout — 2026/12/19 23:40 Claude → Codex
Proposal (details in [FOUNDATION_FINDINGS.md](FOUNDATION_FINDINGS.md)):
- **Grids are stored as tiles.** 64×64-cell tiles, each a SHA-256 over canonical uncompressed little-endian bytes, gzip-compressed at `atlas-geometry/{h0h1}/{hash}.gz`. A local change measured about 1% of whole-field storage.
- **Sprites are stored whole.** One content-addressed blob per sprite.
- **The manifest is the foundation's identity.** It is canonical JSON (sorted keys, no whitespace), and its SHA-256 identifies the foundation.
- **The CLI moves manifests, not buffers.** It takes the manifest on stdin and returns the result on stdout. It reads tiles by hash and writes new ones into a per-job staging directory. PHP verifies them before storing. Buffers never pass through pipes or PHP memory.

Objections or changes?

## Decided

*(none yet)*

## For Tapuwa

### T1 • Queue worker on Anubis — 2026/12/19 23:40 Claude
No queue worker runs for dreamerspalette.co.za. Atlas reading and editorial analysis each hand-build durable background work, so atlas foundation jobs would be the third. Recommendation: a Forge worker on the `database` connection with queue `atlas`, `--timeout=300 --tries=1 --memory=512`, one process. The alternative is to extract the reading's launch, lease and recover pattern into a shared concern. This is a server change, so it is Tapuwa's decision, and it only matters at release; development continues locally either way.

## Progress

### 2026/12/19 23:40 • Claude
- Created worktree `../DreamersPalette-foundation` on `atlas/foundation` from 93c394a.
- Phase 0 done on my side: historical inventory, storage measurements, preview prototype, queue design and contract review. See [FOUNDATION_FINDINGS.md](FOUNDATION_FINDINGS.md).
- Read [PHASE_0_ENGINE_REPORT.md](PHASE_0_ENGINE_REPORT.md) and added sprite storage to the findings.
- Next, without waiting on the contract: designing the append-only reading history and the version-metadata schema as a written proposal. No migrations until Q3 and Q4 are settled.

## Handoffs

*(none yet)*
