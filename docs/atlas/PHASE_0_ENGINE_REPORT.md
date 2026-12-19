# Phase 0 • Atlas engine investigation

2026/12/19 • Codex • Local prototype and measurements

## Decision

Proceed with fixed established geography and local additions. A detached island can be evaluated locally and rendered without a visible seam in the measured case. A bounded terrain change can reroute rivers far outside that boundary. Review must therefore cover downstream effects. A saved land mask alone cannot preserve this map.

The prototype is disposable. No runtime changes, production writes, AI readings or acceptance of an atlas were made. The proposed interface remains under review with Claude. This report covers the engine investigation, not completion of the application or the subsequent engineering phases.

## Evidence and limits

Read the saved definitions and editor states for Vaelora revisions 17–20 from Anubis. Replayed them in Node using the engine at integration commit 93c394a. Compared generated fields, used the existing validator, and exercised the overview raster renderer in Chromium. No historical reading set was reconstructed. Private snapshots, scratch scripts and author imagery stay outside Git.

The saved definition and editor state of revisions 19 and 20 are structurally identical. This does not imply identical revision metadata or previews. Use 19 as the author’s reference. Revision 20’s saved preview can assist comparison. Do not designate either as established automatically.

| Surface replay | Land touching perimeter | River polylines | Result |
|---|---:|---:|---|
| 17 | 0 | 93 | Reference mask |
| 18 | 113 | 39 | Unrestricted generation |
| 19 | 0 | 93 | Matches 17 |
| 20 | 0 | 93 | Matches 17 |

The signed field, elevation, biome and landmass index arrays matched for 17, 19 and 20. See [initial measurements](ENGINE_FINDINGS.md) for the mask digest and per-field sizes. The 113 contacts in 18 establish a boundary problem but do not count cropped land beyond the frame. Fit final geometry including extensions and measure a padded region around each unwrapped frame. Account for intentional edge crossings separately.

## Existing checks on production-derived data

Revision 18 passed 110 of 121 checks. Revision 19 passed 116 of 124 with its revision 17 mask independently generated, hash checked and supplied. Omitting the mask produced one additional failure. These are local engine results on live snapshots. Earlier local readings and scores are not a release benchmark.

Both failed Shattered Crown over Glass Ocean, Pathweave east of Rootgate, Deepways connectivity and four sky connections. Sentinel Isles failed against Avaroth in 18 and against Pale Sea in 19. Revision 18 also failed two terrain checks involving Pale Mountains and Midnight Valley, plus sky formation spacing. Revision 19 is a visual reference with known defects. Keep existing defects visible and distinguish new regressions from them.

The earlier investigation found missing extension facts for three major regions and a disconnected Deepways graph of six nodes in three pairs. Retain source evidence and compare accepted facts before interpreting an omission as a deletion. A graph should describe membership separately from known direct passages. Report gaps without inventing alignments.

## Island experiment

Used revision 19 with an independently keyed temporary island based on an existing shape family. The experiment supplied its position directly. It isolates generation from automatic placement and extraction. The local grid covered 120 × 120 cells at the normal two map units per cell. That is 14,400 of 655,360 cells, about 2.2% of the surface. The full build was the comparison reference.

- The local window matched all four full-build fields within the window. The addition created 3,107 land cells and replaced zero existing land cells.
- Copying only the new island’s land into the original grid and recalculating drainage left all 93 river polylines identical.
- The full calculation changed 30,598 signed field values, including all 476 window perimeter cells. A land-only patch therefore does not reproduce the complete signed field.
- Chromium rendered the original surface, the patched version and the full candidate using generator.depthField and raster.shade. The two candidate composites differed at zero of 655,360 pixels. The original differed from the full candidate at 77,410 pixels. Visual inspection of the island and surrounding water showed no rectangular join.

The overview derives water shading from distance to the land mask. Recompute that derived layer across the realm. Do not overwrite ocean depth only inside a sharp rectangle. A single patch can affect shading well beyond its coast. This explains the difference between field bytes and visible pixels. It does not establish equivalence for zoom tiles, overlays, labels, independent island sprites, rivers drawn over the raster, or future engines. Test those separately before using this path in the editor.

Private evidence in the integration checkout under storage/app/private/atlas-planning/phase0 includes 0.png (original), 1.png (patch), 2.png (full candidate) and compare.png (crops in that order).

## Watershed experiment

Five radius-42 raise strokes at the head of the longest river changed 1,396 height cells and 685 biome cells. The land field and territorial assignment stayed fixed. Flow accumulation changed in 556 hydrology cells, 216 beyond 50 map units, reaching roughly 150 units. The river count rose from 93 to 94.

The initial safe approach is to derive candidate drainage across the realm and compare river paths, lakes and downstream effects before saving. If the affected set grows, preview the expansion and require a fresh decision. Rejecting the change retains all established fields. A fixed feathering width cannot guarantee this property.

## Storage and cold-process experiment

Serialized each realm’s F and H as native Float32, id and bio as Uint8, surface territory ownership as Uint16 and the three river lists as JSON. Also evaluated the sprites at 1.25 pixels per map unit and stored their four local fields separately. Gzipped each payload independently. In a fresh Node process read and decompressed each file and compared SHA-256 digests of the original bytes.

| Payload | Raw bytes | Gzip bytes |
|---|---:|---:|
| Three realm grids, river lists and surface territorial ownership | 21,148,461 | 4,203,506 |
| Four independent surface islands | 526,580 | 234,498 |
| Twenty-nine independent sky islands | 3,689,970 | 1,658,401 |
| Total across 148 payloads | 25,365,011 | 6,096,405 |

All 148 digests matched. This proves byte preservation only. A complete editor restore from stored bytes remains unimplemented. Storage excludes manifests, hydrological lake fields, readings, author edits, movement metadata, high-resolution detail, thumbnails and history overhead. The measured total is neither a complete revision budget nor the expected incremental cost. Deduplicate by content and measure changed payloads in real use.

## Handoff and release gates

1. Claude should budget for separate sprite fields, chart positions, drift and host relationships. The sky realm grid alone omits 29 islands. Retain typed field metadata, owner lookup and stable feature IDs. Grid index zero can identify a real landmass. Use a separate land mask or signed field to distinguish water.
2. Codex proposes versioned little-endian payloads with type, dimensions, origin and scale. Compute integrity over uncompressed bytes and bind metadata to a separately hashed manifest. Agree compression, failure return values, transport and compatibility with Claude before locking v1.
3. Preserve old-generation replay for legacy maps. A version string alone cannot reproduce an unavailable engine. Mark approximations and retain original previews. Verify a full save, cache eviction, restore and re-open through the application.
4. Before changing placement, capture equivalent compiler outputs. Then address lost geographical intent, bounded placement, disconnected networks and layer-specific failures. No deterministic fix may depend on the world or names used here.
5. Remaining coupled work includes automatic placement, complete hydrology and sprite restoration, sharp zoom behaviour, conflict review, concurrency, history and validation with unrelated prose worlds. These require later checkpoints in the [implementation plan](IMPLEMENTATION_PLAN.md).
