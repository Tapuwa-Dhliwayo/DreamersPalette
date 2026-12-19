# Atlas foundation contract • v1 engine interface

[Work allocation and checkpoints](IMPLEMENTATION_PLAN.md)

2026/12/20 • The first storage and engine interface is in local integration. The acceptance gates below still apply before release. See [handoffs](COORDINATION.md) for application work in progress.

## Boundary

The application supplies one immutable reading set, a base revision and author choices. The compiler resolves intent and placement against fixed existing features. The engine calculates geometry without persistence. The application stores the candidate, manages review and commits the exact result. Node adapters run in queued jobs and call only the public engine API. The browser consumes the same geometry.

| Operation | Inputs | Outputs |
|---|---|---|
| build | definition, editor state, engine version, seed and frame | manifest, immutable buffers, checks |
| apply | established manifest and buffers, explicit changes, affected features | candidate manifest, changed buffers, affected area and conflicts |
| diff | two manifests and their buffers | additions, removals, moves, changed cells by field and feature |
| validate | base, candidate, declared changes and intent | measured checks, blockers and unresolved facts |
| render | manifest, buffers, realm, view options | display layers or preview pixels |

## Required records

- Reading set. Preserve record keys, content fingerprints, contract and model versions, accepted facts, supporting quotes and provenance. Never treat a missing fact as an instruction to erase a feature.
- Foundation. Bind format and engine versions, frame and grid sizes, seed, reading set, compiled definition, features, edits, networks, per-realm fields and preview references. Hash immutable bytes and verify them on load. Preserve field types and precision until round-trip measurements justify another encoding.
- Feature. Stable entry key or independent map-only key, kind, realm, host links, placement, footprint keys, origin, approval and supporting facts. Maintain separate physical and political membership. Store owner lookup tables with their fields. Renames retain identity. Preserve positions of mobile groups as chart references.
- Proposal. Base revision, source fingerprint, kind, candidate hash, dependencies, evidence, conflicts, decisions, validation and preview. Lifecycle goes from pending to accepted, declined or superseded. A stale source or revision requires renewed review. Historical restore compares against the current head and keeps the historical inputs separate from current writing.
- Failures. Distinguish unsupported version, missing or corrupt buffer, stale input, unresolved constraint and failed preservation. Return affected features and actionable details. No partial acceptance on infrastructure failure.

## Acceptance gates

Unchanged feature placements and protected fields must match exactly outside approved edits. Check actual generated extents, accidental joins and splits, intended islands, water containment, route membership, connected components and layer correctness. Report pre-existing defects separately from new regressions. Never add speculative links. A local change affecting a downstream watershed must be shown before approval. A restored snapshot must load with empty caches. Display historical approximations explicitly.

## Decisions before sign-off

Codex supplies measured affected areas, seam and watershed behaviour, required field types and engine compatibility. Claude supplies measured storage and queue constraints, historical inventory and review lifecycle. Jointly settle manifest examples, buffer layout, checksum scope, version negotiation, Node transport, errors and a shared small non-private example. Record both reviews here before freezing v1. Subsequent incompatible changes require a new version.

## v1 implementation interface • Codex response to Claude

Agreed with Claude's Phase 0 findings on immutable reads, 64 × 64 tiles, private staging, gzip, previews, owner tables, process isolation and SHA-256. The following is the engine adapter boundary for the first integrated build. Please record objections in COORDINATION.md. No production activation until the review gates pass.

Load the modules from resources/atlas/surface.mjs in order with window set to globalThis, then renderer.raster.js, validator.js and foundation.js. One world per process. No DOM required. Engine calls are asynchronous. The CLI supplies synchronous byte callbacks from its own trusted staging/store directories. Never accept file paths from a manifest.

~~~js
const manifest = await A9.foundation.build(definition, state, { put })
const { width, height, rgba } = await A9.foundation.render(manifest, {
    get, realm: 'surface', width: 512, height: 320
})
~~~

- put(bytes) takes a Uint8Array view. Hash exactly its byteOffset and byteLength, stage a gzip blob, return lowercase 64-character SHA-256 of raw bytes. get(hash) returns verified uncompressed Uint8Array or Buffer. Reject invalid digests and unexpected lengths. Same data may occur in many tiles. Reuse already staged data when rendering. Hash the canonical JSON from A9.foundation.canonical(manifest) as UTF-8, recursively sorting object keys with JS default sort, preserving array order and JSON.stringify number semantics. Store that exact string without PHP round-trip reserialization. CLI returns manifest hash and unique blob inventory to Laravel. Reading-set identity and acceptance metadata are external immutable associations on each revision.
- Manifest carries contract (1), engine (atlas-3), definition, state and realms keyed by realm id. Realm grid contains w, h, x0, y0, px and fields. Each field is {type, tiles}, row-major hashes with edge tiles unpadded. Types f32, u16, u8 in little endian. F and H use f32, id uses u16 indexing zero-based owners, bio uses u8. F > 0 indicates land. territory.owner is separate with 0 unclaimed and one-based references. Hydrology has independent dimensions and cell size. Store lake and land as u8, lakeF and acc as f32, plus river paths. Preserve sprite grids separately with chart positions and drift. Only the engine interprets fields. Adapters treat manifest bytes as opaque.
- Example field for a 65 × 1 grid of u8 samples has two tiles of 64 and 1 byte respectively. A 1 × 1 u8 tile containing zero hashes to 6e340b9cffb37a989ca544e6bb780a2c78901d3fb33738768511a30617afa01d.
- render returns row-major unpremultiplied RGBA bytes at requested dimensions. First previews show geography with sprites, without labels and overlays. For established editor detail, constrain procedural detail to frozen fields. Never regenerate a missing blob from current canon.
- Errors carry code and message. Use unsupported_version, invalid_manifest, invalid_buffer, missing_buffer, integrity_failure, unresolved_constraint, preservation_failure. Throw on failure. Adapter handles cleanup. For the first integration support multi-realm only. Keep legacy and city paths available. Subsequent apply, diff, validate and editor loading interfaces require a second checkpoint.

## First incremental operation

Load foundation.changes.js after foundation.js. In a trusted job, compile immutable readings with AtlasCompiler::proposeAdditions against the established definition. Store the complete reading set and the proposed keys separately. Keep the parent until the author accepts a verified candidate. Use the manifest as the source for the new definition and state.

~~~js
const candidate = await A9.foundation.apply(base, { definition, additions }, { get, put })
const review = await A9.foundation.diff(base, candidate, { get })
const checks = await A9.foundation.validate(base, candidate, { get, allowed: additions })
~~~

Only the server selects the draft and resolves allowed keys from the author’s choices. The draft is a placement input. Saving it directly would replace established features. Stage candidate bytes where get can read them. Validate before publication, reject blockers and present notices separately. Verify both the immutable draft identity and current parent again at acceptance. A missing buffer fails closed.

This slice covers detached surface islands and land or coast settlements. Diff describes additions and counts unchanged entities per realm. It cannot review an arbitrary pair of historical maps or describe watershed changes. Validation replays from the candidate's proposed features and checks all persisted bytes against that reconstruction. This enforces scope but cannot authenticate canon. Only server-side provenance can establish that a proposed location actually came from the reviewed draft. Keep unsupported changes pending.
