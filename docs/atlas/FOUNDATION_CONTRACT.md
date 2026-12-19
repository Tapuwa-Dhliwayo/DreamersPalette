# Atlas foundation contract • v1 discussion draft

[Work allocation and checkpoints](IMPLEMENTATION_PLAN.md)

Status on 2026/12/19 • Pending both agents’ review. This document defines responsibilities and the evidence required to settle the format. Do not implement dependent migrations or assume a binary format yet.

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
