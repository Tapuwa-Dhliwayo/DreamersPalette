# Phase 0 • engine measurements • 2026/12/19

Local Node runs of the engine at 61ac3d0 used saved definitions and editor state from Anubis for Vaelora revisions 17–20. The snapshots were read only. No AI was called. These measurements describe the current engine replay, not historical pixel fidelity. The experiments used temporary scripts outside tracked source.

## Reference and storage

At 1024 × 640, revisions 17, 19 and 20 reproduced the same packed land mask (SHA-256 2a101b3669342c2ee851a7eb53e0cf00eda371f8b5dd446ea49cc773d8505b0f). Their field, height, landmass index and biome arrays also matched, with 93 river polylines each. Revision 18 had 39 rivers and 113 perimeter cells with positive land field. The others had zero such cells. A perimeter count detects contact, not how much land fell beyond the frame. Check an expanded area before final placement.

| Revision 19 surface field | Current runtime type | Bytes | Gzip bytes |
|---|---|---:|---:|
| Signed land field F | Float32 | 2621440 | 1601336 |
| Height H | Float32 | 2621440 | 481505 |
| Landmass index id | Uint8 | 655360 | 7266 |
| Biome bio | Uint8 | 655360 | 16545 |

These are separate gzip streams excluding hydrology, territories, sky, underground, edits and metadata. F contains distances used near coasts. A binary mask preserves its sign only. Persist field type, dimensions, origin, scale, byte order and owner lookup. The runtime index is zero-based, so do not silently reinterpret zero as ocean. Use F to distinguish water. Plan for more than 255 owners. Compare canonical uncompressed field bytes before compression.

## Local island experiment

On revision 19, appended an independent temporary surface feature using an existing island shape family, new identity, centre (440,1040), radii (45,34), and no copied labels. Evaluated a 120 × 120 cell window at map origin (320,920) at two map units per cell, seven octaves. All four fields matched a full run with the added feature inside the window. Of 3107 new land cells, none replaced established land. Copying only new land into the old grid and recomputing hydrology preserved all 93 river polylines exactly.

That land-only copy is insufficient for release. The full evaluation changed 30598 signed field values, including all 476 window perimeter cells. Height, ownership and biome had no perimeter changes. A hard cut can leave an underwater discontinuity. Determine the renderer's sampling range, expand the window or blend only in unprotected water, and inspect coastline and depth shading visually before accepting a strategy. This proves local grid evaluation for one isolated feature, not general placement or seam-free rendering.

## Watershed experiment

Applied five coincident radius-42 raise strokes at the head of the longest river (1414,166). Height changed in 1396 cells and biome in 685. The land field and territory assignment remained identical. Flow accumulation changed in 556 hydrology cells, including 216 beyond 50 map units, reaching about 150 units. River count increased from 93 to 94.

Recompute drainage for comparison and include changed downstream reaches in the proposed change. Never silently overwrite established rivers or truncate them at a rectangular patch. Keep accepted river geometry or a reproducible compatible representation. If the footprint expands, show the expanded preview and require a new decision.

## Handoff

Claude can use the measured sizes for initial storage experiments. The transport contract remains open pending both reviews. The next engine checkpoint needs visual seam inspection, hydrology dependency handling, a separate sky representation and cold-cache round-trip evidence. No revision has been designated as established.
