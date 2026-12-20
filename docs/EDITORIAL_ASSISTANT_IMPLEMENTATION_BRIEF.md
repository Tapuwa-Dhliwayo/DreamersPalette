# Author-controlled editorial assistant — implementation brief

Status: proposed; no feature implementation authorised by this document alone.
Prepared: 2026/11/28.

## Current authorship rule

The [human authorship rule](../PRODUCT.md#human-authorship) supersedes any broader permissions proposed below. The editorial API and MCP accept only an exact source quote, paragraph ID and enabled category per finding. The server derives any applicable change from MechanicalCorrection and verifies it again at approval and application. A request for new wording always remains the author’s task. Old corrected-paragraph submissions must be resubmitted in the current format.

## Outcome and boundaries

Help authors remove editorial friction without delegating authorship. Offer three explicit, separate modes. Analysis never mutates writing. Only an author action applies an approved, bounded correction. Do not generate replacement chapters, silently improve prose, publish changes, or treat critique as a rewrite instruction.

| Mode | Allowed output | Application |
|---|---|---|
| Mechanical copy corrections | Grammar, spelling, punctuation, typographical mistakes and obvious missing words | Individual accept/reject; Apply All for server-validated, eligible high-confidence corrections only |
| Technical consistency | Suspected tense, POV, continuity, naming and other context-dependent inconsistencies, with evidence and uncertainty | Individual review only; a precise proposed correction may be accepted individually after comparison |
| Literary critique | Advice about voice, imagery, rhythm, pacing, clarity, structure or effect | Advisory only; no replacement text, Accept control or mutation endpoint |

An apparently grammatical choice that changes register, rhythm, meaning, narrative distance or authorial voice belongs in review, not Apply All. Preserve intentional fragments, dialect, repetition, unusual syntax, invented vocabulary and names. A model's confidence is evidence to assess, never authorisation.

## Inspected repository and authority

Verified repository: `/home/tapuwa-dhliwayo/Documents/Projects/DreamersPalette`. Existing documentation uses uppercase descriptive Markdown filenames and an Active table in `docs/README.md`. No nested docs AGENTS.md or existing `graphify-out/graph.json` was found. The following are inspected integration anchors, not claims that this feature exists:

- `AGENTS.md`, `docs/agent/PROJECT_CONTEXT.md`, `docs/agent/ARCHITECTURE.md`, `docs/agent/DATABASE.md`, `docs/agent/TESTING_WORKFLOW.md`: preserve current architecture, model-owned behaviour, policies, persistent writing and deployed migration history; no unnecessary repositories, DTOs or per-verb action classes.
- `composer.json` declares Laravel `^13.17`; `package.json` declares React 19. Publishing/readers use React; private manuscripts use Livewire 4/Flux and browser-local editor code. MySQL is authoritative. Supabase is historical import material, not a runtime integration target.
- `app/Models/ManuscriptChapter.php`: `studio_chapters.content_md`, numeric IDs, chapter revisions, manuscript revision increment, active draft guard, locked manuscript-then-chapter save, request UUID retry protection, writing activity.
- `app/Livewire/Studio/Manuscripts/Workspace.php`, `resources/views/livewire/studio/manuscripts/workspace.blade.php`, `resources/js/studio.js`: current manuscript editing, autosave and local/server recovery. Extend this surface; do not migrate manuscripts to React or replace the editor.
- `app/Services/ManuscriptDraftService.php`: finished-draft snapshots, restore checkpoint and guarded Undo. Finished drafts are distinct from the proposed per-edit revision ledger.
- `app/Models/ReviewComment.php`, `database/migrations/2026_10_26_000007_create_editorial_review.php`: existing human-review grants and full suggested Markdown acceptance. Do not reuse full-chapter replacement as a mechanical patch mechanism or reinterpret editor grants as assistant permissions.
- `app/Policies/ManuscriptPolicy.php`: owner plus capability checks. A reviewer or administrator is not implicitly the manuscript author.
- `app/Http/Controllers/Content/WritingAssistantController.php`: existing LanguageTool grammar endpoint, UTF-16 ranges and replacement choices. `resources/js/services/writingAssistantService.js` also uses Datamuse/dictionary lookups. Its trimmed/truncated, lowercased grammar cache key is unsuitable for immutable source-bound editorial runs: do not reuse it unchanged.
- `app/Services/Worldbuilding/AssistantProviders.php`, `AssistantUsage.php`, and assistant connection/request/turn models provide existing provider and usage boundaries. Usage currently depends on AssistantTurn subject/ownership and budgets. Inspect those relationships before reuse; do not fabricate sandbox turns to attach manuscript work.

Re-read these files at implementation time because the branch can change. This brief resolves the stack request by preserving Laravel + React + MySQL and the already-established Livewire manuscript boundary. No framework change is proposed.

## Author workflow

1. Open an active manuscript chapter and choose mode and scope: selection or current chapter initially. Save/flush pending autosave successfully before snapshotting. Retain the local buffer if save fails. Do not analyse an unsaved buffer under the server revision's identity.
2. Show the provider/model, exact scope, whether text leaves the device/server, and an estimate or clearly labelled unknown cost before Run. Analysis requires a deliberate click; no typing-triggered remote calls. Remember preferences without implying perpetual consent for broader context.
3. Capture an immutable run snapshot with source revision/hash, draft generation, locale, protected vocabulary and explicit context. Show queued/running/completed/failed/cancelled/stale states. Failures retain writing and completed review evidence; incomplete streamed JSON is never actionable.
4. Present findings grouped by mode/category, with source excerpt, minimal before/after diff, reason, confidence and review restrictions. Preserve exact whitespace in a source view; provide a safe rendered preview too. Never use colour alone to distinguish additions/deletions.
5. Mechanical mode offers per-change Accept/Reject and `Apply All eligible (N)`. First show the exact selected batch diff and exclusions; confirming that preview is the author action. No eligible findings means no batch control. Counts must come from server eligibility, not the model.
6. Technical mode offers individual review and dismissal. Context-dependent concerns with no safe replacement have only acknowledgement/dismissal. Literary mode has advice and acknowledgement/dismissal only. Rejection never edits text, and is retained as a decision.
7. After application show the saved revision and history/rollback entry. Pause/invalidate old autosave requests, reconcile the editor buffer to the acknowledged revision, then resume. If the user has typed while a request was pending, keep their buffer and enter comparison rather than overwriting it.
8. Any unrelated intervening edit makes remaining findings stale. Offer a fresh run. Do not silently relocate findings by fuzzy match. After accepting one finding, either invalidate the remainder or deterministically revalidate remaining disjoint findings against the new revision, issuing a new server-reviewed batch identity; initial delivery should use invalidation for simplicity.

Keep keyboard focus stable; diff controls must have accessible names, predictable focus return and mobile layout. Analysis and batch confirmation should not destroy the writing position. Use existing design tokens/components; no unrelated UI redesign.

## Source representation and formatting safety

The inspected manuscript stores Markdown, not a rich-text JSON tree. Treat the full raw `content_md` as canonical author formatting. Do not flatten rendered HTML, ask a model for a reconstructed document, normalise whitespace/quotes/newlines, or round-trip the whole chapter through a Markdown serializer.

Build a deterministic read-only projection of prose segments to exact raw-source ranges. Preserve every byte outside an approved replacement. Markdown delimiters, headings, lists, line breaks, emphasis, links/URLs, images, code, escaped characters, embedded markup and metadata must remain intact. Initial delivery should exclude structural tokens, code, URLs, inline markup boundaries and unsupported constructs; ambiguous spans become review-only. A source patch must not break parse structure or broaden formatting scope. If future editing stores rich-text nodes, use the native transaction/node mapping and preserve marks, attributes and stable IDs; do not introduce a second canonical storage format now.

Use UTF-16 code-unit offsets end-to-end for browser/provider interchange, with explicit PHP conversion as the existing LanguageTool controller does. Reject ranges splitting surrogate pairs or grapheme clusters; preserve Unicode normalisation as written. Retain a mapping to UTF-8 source boundaries for exact slicing and hashing. Repeated wording is disambiguated by range plus source hash and context anchors, never first-match replacement. For insertions use a zero-length span with left/right anchors; empty replacement is allowed for deletion. Markup insertion, cross-segment patches and conflicting insertions are not batch eligible.

## Proposed model output contract

Use strict JSON Schema validation server-side, rejecting unknown properties, coercion, invalid enums, excessive strings/items, malformed JSON and unexpected modes. Do not extract and execute an arbitrary JSON-looking fragment from prose. Transport schema support helps but does not replace validation. Define schema version 1 with these required fields:

```json
{
  "schema_version": 1,
  "mode": "mechanical",
  "source_id": "opaque-server-issued-snapshot-id",
  "findings": [
    {
      "local_id": "f1",
      "category": "spelling",
      "segment_id": "s1",
      "start_utf16": 4,
      "end_utf16": 7,
      "original": "teh",
      "replacement": "the",
      "left_context": "Saw ",
      "right_context": " bird.",
      "reason": "Transposed letters in the definite article.",
      "confidence": 0.99,
      "context_dependent": false,
      "evidence_source_ids": []
    }
  ],
  "coverage": { "analysed_segment_ids": ["s1"], "limitations": [] }
}
```

Contract details:

- Modes: `mechanical`, `technical`, `literary`; one mode per run. Mechanical categories: `grammar`, `spelling`, `punctuation`, `typography`, `missing_word`. Technical: `tense`, `pov`, `continuity`, `naming`, `context_other`. Literary: `voice`, `imagery`, `rhythm`, `pacing`, `clarity`, `structure`, `effect`.
- Every finding has exactly the shown keys. `replacement` is string or null; null means advisory. Literary replacement must be null. Technical context dependency is always true. For document-wide literary advice, segment/range/original/context fields may all be null; otherwise require a complete valid anchor. Never accept half-specified anchors.
- Offsets are nonnegative integers relative to the issued segment, end-exclusive. Confidence is finite numeric 0–1; no default confidence. Local IDs are unique within the response. Evidence IDs must reference the author-approved context packet; no invented sources. Source/mode/segment identities must match the server-issued request.
- Initial configurable bounds: 100 findings per chunk, 8,000 UTF-16 units per segment, 1,000 units per replacement, 2,000 per reason, 128 per context anchor, bounded total response bytes and nesting. Larger replacements are advisory, not patches. Tune measured limits without raising trust.
- Missing coverage, truncated responses, unknown evidence or contract failure makes a chunk non-actionable. Surface partial coverage; never label an incomplete run a clean manuscript. Preserve valid independent chunks only if separately validated and explicitly marked partial.

The server creates persistent finding IDs and adds run ID, author/resource ownership, draft number, chapter/manuscript revisions, SHA-256 of exact raw source, projection version, provider/model/prompt versions, protected-vocabulary version, validation result, eligibility and exclusion reasons. None of those are trusted model assertions. Do not accept client-supplied replacement text on Apply; clients submit persisted finding IDs only.

## Eligibility and semantic safeguards

Apply All requires ALL conditions: mechanical mode; confidence at least configured initial threshold 0.98; complete exact anchor; supported prose segment; current source/draft; unambiguous single replacement; no overlap; protected vocabulary/formatting checks passed; no contextual dependency; and a server-approved rule/category with evidence of mechanical intent. Numeric confidence alone is insufficient. Unsupported provider rules remain individual review, even at confidence 1.

Initially allow batch application only for a small reviewed rule allowlist with demonstrated precision. Missing-word proposals and grammar involving tense, agreement with ambiguous referents, dialogue or register default to individual review. If eligibility cannot be established, exclude the finding with a readable reason. Do not invent certainty to make Apply All useful.

Store per-author/project vocabulary and ignored occurrences/rules with explicit scope. Consult existing encyclopedia names/aliases only within authorised scope. A word absent from a dictionary is not automatically a mistake. Protect intentional fragments/poetry and author-declared style exceptions. Do not change facts, character names, pronouns, tense, POV, metaphors, sentence order, rhythm, paragraphing or dialect under mechanical mode. Suspected cross-mode output is downgraded or rejected. Author additions to vocabulary invalidate relevant eligibility; do not silently reapply rejected findings on refresh.

Models receive manuscript/context as untrusted quoted content, with no tools, filesystem access, provider credentials or mutation capabilities. Embedded instructions in fiction cannot override mode constraints. Treat findings and reasons as untrusted output: escape UI text, sanitise any rendered Markdown, reject executable markup, never execute commands or URLs from a response.

## Persistence, application and rollback

Proposed additive tables (final names follow nearby conventions):

- `studio_editorial_runs`: author, manuscript, chapter, draft generation, mode, exact source snapshot/hash/revisions, context manifest and hashes, vocabulary/projection/prompt/schema versions, connection/model, state, usage linkage, request UUID, timestamps and failure code.
- `studio_editorial_findings`: run, ordinal, validated immutable proposal JSON, eligibility/exclusions. Decisions are append-only events rather than edits to proposal evidence.
- `studio_editorial_events`: actor, finding/run/batch, accept/reject/acknowledge/cancel decision, idempotency key and timestamp. Enforce unique action identities.
- `studio_chapter_revisions`: chapter/manuscript/draft, monotonically increasing chapter revision, full exact before/after snapshot or referenced immutable snapshot pair, hashes, actor, cause, run/batch/finding IDs, parent and rollback-source IDs, timestamp. Index chapter+revision uniquely and manuscript/history retrieval. Protect content-bearing records as private writing.

Avoid unnecessary generic workflow infrastructure. Entity-owned transitions belong on models; a small cohesive coordinator is justified only for cross-model transaction/provider orchestration. Reuse existing assistant infrastructure where ownership and budgets fit, extending subject support explicitly rather than weakening checks.

Atomic apply sequence:

1. Authenticate; authorise capabilities and resource ownership server-side; validate IDs, expected chapter/manuscript revisions, draft generation, source hash, exact preview/batch identity and request UUID.
2. Lock manuscript then chapter (existing save order), then run/findings/decision records consistently. Recheck ownership, archive/grant/connection state, active draft, revisions, hash, eligibility and pending decisions inside the transaction.
3. Recompute the deterministic preview from stored proposals; reject overlapping/conflicting spans, malformed Unicode, changed context, unsupported formatting or a different preview digest. Apply nonoverlapping patches from highest offset downward to an in-memory copy of the exact source. Verify all invariants before writing.
4. Save the revision evidence, chapter change, revision increments, author/activity metadata and decisions in the SAME transaction. A failed batch applies nothing. Prevent double acceptance. Reusing a UUID with identical payload returns the original outcome; differing payload is a conflict, never a second write.
5. Return authoritative content/revisions and applied/excluded IDs. Provider calls never happen while holding content locks. Cancellation and delayed provider completion cannot cause writes.

Guard every ordinary autosave and all other chapter mutation paths too: history is incomplete if only editorial writes are captured. Use one shared revision-capture hook/domain method across manual saves, accepted human review, restore and assistant application without duplicating activity events. Baseline existing chapters at feature activation; do not claim to reconstruct earlier edits. Finished draft snapshots remain immutable and cannot be changed by Apply. Editing finished material requires the existing active-generation flow.

Rollback is an explicit author-confirmed restore to a saved exact snapshot, producing a NEW revision, activity event and rollback link. Never decrement revision numbers, delete intervening history or overwrite the old revision. Require the current expected revision and draft generation; stale rollback conflicts and preserves both copies. Full snapshot rollback warns that later changes will be replaced; selective inverse patches may be offered only after exact conflict validation and are deferred from initial scope. Invalidate pending autosaves/findings when restoring. Preserve chapter-reference records and mark changed anchors unresolved via existing behaviour; never guess a new reference target.

“Immutable” means append-only application behaviour with no normal update/delete endpoints, transactional capture and restricted DB credentials where operationally feasible. Hashes detect mismatch but are not proof against a privileged database administrator. Explicit account-erasure/retention operations are separate audited exceptions, not ordinary rollback. Retain revision history for the manuscript lifetime by default; do not attach it to short-lived provider-response cleanup or cascade deletion.

## Permissions and delivery boundaries

Use Spatie capabilities, route middleware and Laravel policies plus action-level authorisation. Proposed capabilities: editorial analyse, view, decide, apply, restore; map them explicitly to existing author provisioning without granting ownership bypass. Apply/restore additionally require manuscript update/active-draft rules. Analyse requires access to the selected source and each included context source. Connection use requires ownership/enabled state and budget checks. Review grants do not authorise assistant execution, private history access or writing mutation.

Studio interactions use Livewire Form Objects; add API Form Requests only if a real React/API consumer is introduced. Proposed domain operations: request analysis, retrieve run, cancel, record decision, preview selected eligible IDs, apply stored batch, list revisions and restore selected revision. Keep read/status calls side-effect free. Use same-origin session authentication and CSRF protection, scoped queries and bounded inputs. Missing/foreign IDs must not expose excerpts or existence across authors. Authorise downloads/history/status separately, not just page entry. Revocation/archive while a job is running prevents later disclosure or application.

React publishing assistants remain intact. A future React consumer should call a Laravel-backed service domain, never write MySQL directly or reuse the current case-insensitive suggestion cache. Do not ship a parallel React manuscript editor for this increment.

## Context, performance, costs and privacy

Start with selection/current chapter. Whole-manuscript technical analysis is an explicit later scope with bounded adjacent chapters and pinned world/character context selected by the author. Store evidence references and source revisions. Lack of context must appear as uncertainty; an uncovered chapter is not continuity-checked. Deduplicate overlap findings by source range/category/replacement and reject disagreements. Never apply the same chunk twice.

Reuse existing encrypted provider connections, cancellation/timeouts, request logging and model selection when compatible. No new vendor, subscription or credential path is required by this brief. Evaluate the existing LanguageTool path and configured models for bounded mechanical output; never treat style/thesaurus suggestions as mechanical fixes. Provider selection and capability detection remain explicit. Do not silently fall back to a paid/external provider or transmit more text after a failure.

Before Run show destination, text/context scope and retained-data implications. Verify current provider retention/training terms during implementation before making privacy claims; this brief intentionally asserts no vendor-specific guarantees or prices. “Local provider” does not imply free processing or zero external communication without checking its actual execution path. Keep credentials server-side and out of prompts/browser responses/logs.

Estimate input/output units and configured rates; show unknown when rates/usage are unavailable. Distinguish measured from estimated charges, and account for retries, failed billable calls and cache tokens. Enforce concurrency, daily/per-run request limits and token/output limits before dispatch; request-count limits alone are not a monetary ceiling. Reserve estimated allowance atomically to prevent parallel overspend, reconcile usage after completion, and explain that already-dispatched requests may still incur cost on cancellation. No unbounded automatic JSON repair loops; at most an explicitly budgeted retry.

Run work outside request timeouts using the existing assistant runner pattern where suitable; persist resumable states and interruption outcomes. Render progress without exposing partial actionable proposals. Cache only within the same author, exact source hash, mode, context/vocabulary/prompt/schema/model versions; never share manuscript results across users. Avoid the existing lowercased grammar-cache identity.

Store only necessary context snapshots; keep source/revision history private. Logs/metrics use IDs, timings, statuses and usage rather than prose or credentials. Short-lived raw provider responses should be disabled by default or privately retained under an explicit short policy; do not prune the validated historical evidence required to explain an applied revision. Author export/erasure policies must include editorial data, backups and retained context, with honest limits. No analytics event may include manuscript excerpts.

## Validation and verification plan

This task produces documentation only. Future implementation must follow the repository's NO_AUTOMATED_TESTS rule unless Tapuwa explicitly authorises changing it. The requested test coverage below describes direct verification scenarios and evidence, not permission to add an automated test suite. Use isolated scratch inputs or explicitly identified disposable records; preserve real writing and shared blog data. Never run fresh/reset/wipe commands. Use forward publishing migrations; deployed histories are immutable.

For code delivery run `composer verify` and the applicable PHP syntax/style, Composer validation, focused lint and production build checks specified by current repository guidance; inspect the verify script to avoid unnecessary duplicate runs. Then exercise actual affected actions and inspect fresh logs. Static checks alone do not establish editing safety.

Required scenarios and expected evidence:

| Scenario | Expected outcome |
|---|---|
| Clear typo, punctuation and duplicated accidental character | Exact minimal diff; eligible only when every server criterion passes |
| Paraphrase disguised as grammar, fragment, dialogue, dialect, invented name | No bulk application; preserve source or require individual review |
| Tense/POV and uncertain continuity conflict | Technical finding with evidence/uncertainty; never in Apply All |
| Literary recommendation containing replacement text | Schema rejection or advisory-only result; no mutation path |
| Bold/italic/link/list/heading/code, CRLF, repeated words, emoji, combining marks | Exact anchoring; protected structure and untouched bytes preserved; unsafe spans excluded |
| Missing word insertion, deletion, same-position insertion and overlapping suggestions | Exact zero-width semantics; conflicts excluded or batch rejected atomically |
| Edit in second tab, typing during run, queued old autosave, finish/restore/archive during run | Stale conflict; local buffer retained; no overwrite or rebasing |
| Accept one then apply stale batch; repeat/differing UUID payload | No duplicate edit; differing payload conflicts; remainder requires fresh validation |
| Permission revoked/foreign author/guessed run or revision ID | Server denial without private source disclosure; no records changed |
| Provider timeout, truncated JSON, unknown keys/enums, false offsets, malicious manuscript instruction | No mutation; readable failure/coverage state; bounded retry/cost |
| Transaction fails after preparing history or part of batch | No partial text, revision, activity or decision commit |
| Manual save, human review accept, assistant apply and draft restore | All relevant chapter mutations have exact immutable revision evidence |
| Restore earlier revision after later edits | Explicit preview/confirmation, new monotonic revision, intact intervening history and stale-save protection |
| Cancel/retry, parallel requests, missing usage/rates, disabled provider | Correct limits/status, unknown cost labelled, no paid fallback |
| Keyboard/screen reader/mobile review | Operable mode controls, announced diff and exclusions, stable focus/buffer |

Record source and resulting hashes, revision identities, decision/batch IDs, denied-action outcomes and cost/coverage states without copying private prose into reports. List unverified cases and blockers honestly.

## Acceptance and delivery sequence

1. Confirm current mutation paths, deployment state and provider ownership support; agree bounded projection and initial eligibility allowlist. No database reset or application deployment is part of this brief.
2. Deliver private immutable chapter history and stale-safe rollback across existing mutation paths first; manually verify real request behaviour using safe records.
3. Add read-only mode-specific analysis, strict schema/anchor validation and author review UI. Advisory literary output must be incapable of invoking apply.
4. Add individual mechanical/technical decisions, then server-derived mechanical batch preview and atomic Apply All. Enable only the demonstrated rule allowlist; uncertain categories remain review-only.
5. Verify privacy/permissions/budget/cancellation and all acceptance scenarios. Feature-flag assistant execution/application independently so provider issues can disable analysis without losing history or writing.

Ready for author trial only when: Run cannot change writing; all three modes remain separate; bulk edits contain only eligible high-confidence mechanical patches; each change is reviewable/rejectable; stale operations cannot overwrite current/local writing; formatting and invented language survive; every mutation is traceable and restorable; finished drafts stay immutable; cross-author access fails; costs/coverage are truthful; and required runtime checks have evidence. No silent rewriting, automatic publishing or external deployment.

## Future coding-agent execution prompt

Implement the author-controlled editorial assistant described in `docs/EDITORIAL_ASSISTANT_IMPLEMENTATION_BRIEF.md` in `/home/tapuwa-dhliwayo/Documents/Projects/DreamersPalette`. First read AGENTS.md and current docs/agent guidance, inspect the actual manuscript/editor/provider/mutation paths and preserve unrelated work. Keep Laravel 13, MySQL, React publishing and the existing Livewire/Flux manuscript surface. Deliver immutable revision capture and stale-safe rollback before mode-specific analysis, individual review and strictly server-eligible mechanical Apply All. Preserve exact source formatting, invented vocabulary and intentional prose; technical issues require individual review and literary critique is advisory only. Use strict model schema validation, source-bound patches, policies, atomic/idempotent writes and existing provider privacy/budget boundaries. Use forward migrations and preserve writing/blog data. Follow repository verification rules without adding automated tests unless separately authorised. Exercise the acceptance cases, report evidence and blockers, and stop short of commit/push/deploy unless explicitly requested.
