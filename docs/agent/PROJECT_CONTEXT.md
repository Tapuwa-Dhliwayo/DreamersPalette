# Project Context

Updated: 2026/10/27.

**Project:** DreamersPalette. **Owner:** TAPUWA_OR_ALATE.
**System:** Laravel 13 REST APIs and React 19. **Testing:** NO_AUTOMATED_TESTS.
**Publishing Laravel deployment:** LIVE on Anubis; final Supabase snapshot imported,
Cloudflare cutover verified by Tapuwa, and Vercel removed. Both blog and publishing
migration histories are deployed and immutable.

## Current architecture

Publishing has been rebuilt to join the existing `dreamerspalette` MySQL database
on Anubis, alongside the blog. This supersedes the separate-database/UUID design.
The user explicitly authorized rebuilding publishing; the blog must be preserved.
Supabase PostgreSQL is the content/behavior snapshot, not an architecture contract.

Use native numeric Eloquent IDs. `users` is the existing shared Laravel table.
Publishing content has nullable unique `source_uuid` columns solely for import
provenance/idempotency. Authors reference users directly. Profiles live in
`publishing_profiles` with user_id. Reader URLs/slugs and source writing remain.

Publishing owns the `publishing_migrations` ledger, prefixed Spatie permission
tables, `publishing_profiles` and `publishing_passkeys`. It never takes over blog
migration history or users.role. Optional encrypted factors remain in publishing
profiles, accessed through Eloquent attributes for native Fortify actions. No
publishing columns are added to shared users. Session cookies and encryption keys
stay site-specific; shared users are not automatic SSO. Session-only Sanctum
explicitly ignores bearer tokens; no unused personal-access-token table is created.

Standard Laravel logout rotates the shared remember token. Password rotation is
family-wide and requires `dreamers:sync-admin --rotate-password`; a normal sync
preserves existing credentials. Administrator ID, when configured, is numeric.

Models own lifecycle behavior, Form Requests validate API inputs, policies authorize
resources, and existing React services use same-origin Laravel APIs. The new private
manuscript/worldbuilding studio is Laravel + Livewire 4 + Flux Pro with Form Objects
and small browser-local editor modules. Existing React poetry/readers remain intact.
Studio writing is separate from published chapter rows. Drafts have one active
generation; finishing locks it and starts the next from identical content. Editorial
review uses author-issued draft grants and separate proposed changes, never
by unlocking finished prose. No repository/per-verb action layer is required.

## Local and remote state

Anubis runs both sites in `dreamerspalette`, with numeric shared users and separate
blog/publishing migration ledgers. Earlier authorised work imported publishing and
linked its public storage; the new studio is local work only so far. Naming a server
authorizes read-only investigation; do not infer permission for a new deployment.

Local development was repaired on 2026/10/25: normal `.env` now uses the device’s
persistent MySQL database `dreamerspalette_laravel` with the compatible numeric
schema and studio migrations. The old UUID tables are preserved under
`legacy_20261025_` names and a private SQL backup. The existing local account’s
email/password were retained. Do not run destructive fresh/reset commands: the
current writing must survive. Tapuwa clarified that obsolete UUID data is not a
compatibility or preservation requirement; Anubis’s deployed MySQL schema is the
local migration baseline. Legacy cleanup was deferred while reviewing studio visuals.

Earlier verification used `.env.rebuild` and isolated socket-only MySQL.
A second scratch database verified a standalone install. No production user rows
were copied. Private resumption instructions are in
`storage/app/private/native-rebuild/README.md`.

Read `docs/LARAVEL_MIGRATION.md` and `docs/LARAVEL_SYSTEM_REVIEW.md` for current
operations, shared-user boundaries, evidence and remaining release checks.

## Commands and safety

Use `php artisan serve` for normal persistent local development. The optional
private rehearsal environment still uses `--env=rebuild` after starting its
isolated MySQL helper. Use `npm run dev` for development assets or
`npm run build` for production assets. Open the Laravel URL; web root is `public`.

Run PHP syntax checks, `vendor/bin/pint --test`, `composer validate`, focused lint
and the frontend build. Existing unrelated full-lint findings remain documented.
Verify by actual requests/scratch scripts and manual charters. Add no automated tests.

Destructive Artisan fresh/reset/rollback/wipe commands are prohibited in all
environments because a shared database contains blog data too. Do not rewrite
deployed blog migrations. Publishing originals were rewritten only because this
Laravel publishing schema has never been deployed. Use forward migrations after
its deployment. Preserve the private snapshot, source Supabase, writing, slugs,
media, blog data and reader theme/accessibility conventions.

Studio visual direction, 2026/10/25: manuscript pages are part of DreamersPalette,
not a separate visual application. Reuse the dashboard’s global atmospheric
background and framed surfaces while keeping the writing area readable.

World/magic increment, 2026/10/25: private Worlds screens now live locally under
/studio/worlds. World systems own Markdown notes/aliases, rules, linked cases and
immutable versions. Manuscripts link to a shared world and explicitly qualify,
replace or exclude its rules with source-change review. Finished drafts pin the
system versions and copy manuscript adjustments. See WORLD_MAGIC_WORKSPACE.md.
Use explicit Save for world forms; the manuscript retains autosave. No automatic
alias highlighting, generic encyclopedia or geography tools are claimed yet.
2026/10/27: Tapuwa now wants to use real data on the live site after a first-version
code audit and cleanup. The candidate is committed locally on dev and remains undeployed.
See STUDIO_V1_CODE_AUDIT.md and STUDIO_V1_RELEASE.md for findings and live gates.

World development expansion, 2026/10/25: private world tools now add combined
character/God/Herald roles, event participants and fictional chronology, arcs/beats
with Flux Pro charts, and reusable custom-axis alignment placements. New finished
drafts retain these records as copied context. See WORLD_DEVELOPMENT_TOOLS.md.
Relationships, calendar arithmetic, placement dragging and temporal changes remain
future work. This continues the approved browse/expanded-tools visual direction.


Local increment, 2026/10/26: encyclopedia entries and manuscript passage references
now support selection-based creation/linking/aliases and preview recognition. Private
studio records have recoverable archive/restore tools; old queued chapter saves are
invalidated. No cascading deletion or permanent purge. See
ENCYCLOPEDIA_REFERENCES_AND_ARCHIVING.md (under docs/) for actual scope and limits.
Raw-editor inline highlighting, relationship/comparison tools, maps and editorial
collaboration remain future work. Production remains unchanged.

2026/10/26: local world Relationships and Compare routes now use the Thinking
Livewire component, RelationshipForm/ComparisonForm and two additive tables.
These reuse the active subject catalogue, retain existing archived subject links,
archive/restore independently and copy into finished draft context. See
`docs/WORLD_RELATIONSHIPS_AND_COMPARISONS.md`. No production deployment.

2026/10/26: manuscript Compile uses a separate Livewire component/Form Object,
studio_compiles manifests and private files, working/finished chapter selection,
Markdown/Browsershot PDF and 24-hour retention. Preferences live on manuscripts;
normal scheduler prunes expired copies. Regular Chrome headless mode keeps its
sandbox enabled. See docs/MANUSCRIPT_COMPILE.md. No production deployment.


## Current local studio increment

The authoritative delivery/review ledger is `docs/STUDIO_REMAINING_WORK.md`.
Local dev now includes recovery-first draft restoration, private versioned maps,
custom calendars, deliberate public-book adoption/finished-draft releases, scoped
editorial review, investigations, dependency impact and knowledge/reveal records.
Compile supports Markdown, sandboxed Browsershot PDF and fixed review packets.
Optional local MCP retrieval is scoped to an explicitly enabled, expiring packet;
no remote HTTP connector or client/account configuration was enabled. Details:
`docs/STUDIO_NEW_WORKFLOWS.md` and `docs/STUDIO_REVIEW_HANDOFF.md`.

Studio migrations through `2026_10_26_000010_create_world_reasoning_tools` are
applied locally; Anubis is unchanged. No database reset was performed. Exact
synthetic review fixtures were removed; real world 1/manuscript 1 were preserved.
The local server runs as transient user service `dreamers-studio.service`, with
Node 22 for PDF rendering. Stop it before starting another server on port 8000.
It is not enabled at boot. No studio commit/push/deployment has been performed.

2026/10/27 Anubis preparation: Tapuwa authorised preparing the live server for
this candidate. Site-specific upload limits, a publishing scheduler, matching
Chrome dependencies and a dedicated PHP-FPM worker are installed. Sandboxed PDF
rendering passed under that actual worker; the old site's home/login still return
200. The shared PHP service's namespace restrictions remain unchanged. Production
code is still master c20cb94; studio migrations have not run. See the preparation
record in STUDIO_V1_RELEASE.md for paths and Forge maintenance implications.

2026/10/27: Tapuwa requested focused commits for a code read-through. The complete
studio candidate is committed locally on dev; see STUDIO_CODE_READTHROUGH.md.
No push, merge, studio migration or application deployment accompanied the commits.

## Anubis-to-local testing baseline — 2026/11/03

Tapuwa explicitly authorised replacing `dreamerspalette_laravel` with Anubis data.
Anubis is the source of truth for test-data refreshes: copy Anubis to local only;
never write local test data back to Anubis. Local changes are disposable and may
be overwritten by a requested refresh. This is not an automatic sync schedule.

The live database `dreamerspalette` was captured read-only and restored into the
existing local `dreamerspalette_laravel`, replacing its prior tables. Public assets
and private runtime assets were copied; server backups and historic migration
source files were excluded. Both live and local code were revision
`3568892d3e3077bc5b97c2bdf8979993e320cf50`; all studio migrations through
`2026_10_26_000010_create_world_reasoning_tools` were already applied on Anubis.
This supersedes earlier statements that the studio is undeployed.

Private recovery/capture files are under
`storage/app/private/anubis-refresh-20261103T091124Z/` and must stay ignored.
All restored INSERT statements matched the source snapshot; all 48 copied asset
files matched archive checksums. A local user-name write was read back and rolled
back, confirming writable access without retaining a fixture. Local mail remains
log-only and sessions file-based. The local encryption key is retained, with source
decryption keys privately configured as previous keys. No migrations, account
credential changes, live data writes or production deployment were performed.

Manual check for the next issue-reproduction session: sign in locally using the
copied account; open the affected manuscript/world and confirm its writing/assets;
make a deliberate local edit, save and reload. Report issues against this captured
baseline. Local browser login and application workflows were not verified by this
refresh; database read/write and snapshot integrity were verified directly.

## Anubis refresh instruction — 2026/11/04

Tapuwa clarified that requests to “read” or pull current Anubis data mean replacing
local data with the current Anubis snapshot, not merely inspecting the server.
This authorization persists for future refresh requests. Copy Anubis to local only;
never send local test data back to Anubis. Retain local environment configuration
and a private recovery backup; refresh runtime assets alongside the database.

Refreshed the existing local database and runtime assets on 2026/11/04. Imported
INSERT statements match the current source snapshot; all 46 runtime asset files
match the captured archive. Recovery capture:
`storage/app/private/anubis-refresh-20261104T112543Z/` (ignored/private).
No application code or Anubis data was changed.

## Local world sandbox — 2026/11/04

Approved local-only implementation adds Worlds → Sandbox, provider connections,
conversation/proposal context, naming guidance, visual board/sequence editing and
reviewed canonisation with guarded Undo. Two additive migrations are applied locally.
Anubis remains unchanged. See `docs/WORLD_SANDBOX.md` for runtime and verified scope;
`docs/manual-testing/world-sandbox.md` is the first author review charter.

Local author 1 has My ChatGPT/My Claude connections using existing local CLI logins.
No API key was configured or paid API verification performed. Provider credentials
and connection/session state must not travel with future Anubis content refreshes.
The local app runs as transient user service `dreamers-studio.service`, not at boot.
Disposable review fixtures were removed; original populated source tables match the
captured Anubis baseline except the advanced local migration ledger. Original world,
people and chapter counts remain 1, 5 and 20. No push or deployment performed.

2026/11/04 local source-reading correction: selected exercise chapters are now a
consultable collection rather than full text in each request. Questions persist
before preparation; shared bounded reading, saved source snapshots/notes, scoped
citations and whole-reading pause/resume are implemented. Conversation summaries
exclude manuscript reading. Exercise 13 and its selected 15 chapters are preserved;
its question was not automatically resubmitted. See WORLD_SANDBOX.md and the focused
world-sandbox-source-reading manual charter. No Anubis refresh/deployment occurred.

2026/11/04 author-review follow-up: local sandbox now reuses versioned novel
reading across same-world exercises, continues whole-reading batches automatically
by default, retains disclosure/panel state, opens citations in place, exposes
per-question model/local effort, and adds persistent studio-wide assistant activity.
Existing 33 reading sections and original exercise messages were preserved. Local
source/worker migrations were amended with matching non-destructive local schema
changes; no reset or Anubis update. See WORLD_SANDBOX.md and
manual-testing/world-sandbox-continuity.md for review scope and limitations.

## Encyclopedia conversations and private usage — 2026/11/05

All six approved local stages implemented: multi-author connection boundaries,
versioned encyclopedia proposal contract, conversational board refinements and
reviewed updates, per-provider-request usage ledger, honest allowance visibility
(OpenRouter key cap where available; provider links otherwise), and two-author
runtime/request plus desktop/mobile browser verification. Hosted authors bring
own API keys; local subscription access stays limited to the configured local
owner. Request budgets and per-author concurrency protect reading loops. Optional
saved model rates provide explicitly estimated token costs, never subscription bills.

New additive assistant_usage migration applied locally without reset; current
writing/connections retained. Undo reversal persistence and activity polling locks
were fixed during review. Neutral provider/runtime/browser fixtures removed.
No push, deployment or Anubis mutation. Paid API/live key-allowance verification
needs an author-supplied API connection. See ASSISTANT_ENCYCLOPEDIA_AND_USAGE.md and
manual-testing/assistant-encyclopedia-usage.md for exact scope, evidence and review.

2026/11/05 model-picker follow-up: Connections and chat now fetch named searchable
models using the connection's own local client/account or API key. Thinking effort
follows discovered local model capabilities. Scoped caches, loading/failure states,
server validation and preserved saved choices replace manual model IDs. Local Codex
and Claude discovery plus desktop/mobile browser and ownership checks passed without
sending a generation request or modifying original content/connections. API-key
branches await an actual configured API key for live verification. See
manual-testing/assistant-model-selection.md. The author also identified that hidden
response modes prevented a natural request to fill trio sheets from producing linked
character updates; that conversation-intent/recovery finding remains unresolved.

2026/11/05 conversational correction: the hidden response-mode selector is removed.
New ordinary turns use one structured reply protocol and derive discuss/propose/
refine/clarify from the author's words. Linked drafts stage automatically and have
reply-local grouped review. Legacy replies/thoughts can prepare linked updates from
saved content/citations without novel rereading. Actual trio recovery turn 49 holds
three pending updates to people 2/3/4; response 72, thought 47 and all original people
remain unchanged. No real trio draft was accepted. Open questions are retained in
Notes and acknowledged at acceptance; they no longer prevent a combined review.
Live neutral discussion/build/refinement/acceptance checks passed with rolled-back
fixtures, alongside ownership/citation checks. No schema reset, tests or deployment.
See manual-testing/conversational-world-updates.md for the current review workflow.


## Author dashboard and world-tool display — 2026/11/06

Local dashboard now includes manuscript word/activity tracking, explicit additions/removals and size charts, chapter counts, optional weekly goals, recent work and review/release attention. Activity starts from a current-size baseline rather than fabricated history. Relationships have a network/inspector and explicit mutual direction; the null optional-field edit failure is fixed. Compare has a full-page matrix/editor; Timeline has an event rail; character dossiers link to connections. Two additive migrations under 2026_11_06 are applied locally. No production deployment or database reset. See `docs/DASHBOARD_WRITING_ACTIVITY.md` and `docs/WORLD_RELATIONSHIPS_AND_COMPARISONS.md`. Testing charters are created only when Tapuwa explicitly requests one.

## Poetry analysis increment — 2026/11/07

Local source now adds a private React poetry analysis workspace, immutable source
snapshots, conversations, comparison selection, author notes and revision-aware
follow-ups. It shares assistant connections, turns, usage and activity with worlds;
world generation/proposals remain separate. See POETRY_ANALYSIS_IMPLEMENTATION.md
and CLAUDE_POETRY_ANALYSIS_REVIEW.md for scope, three execution rounds and limits.
The new 2026_11_07_000001 migration is NOT applied to normal MySQL: this execution
sandbox blocks database sockets. Full migrations and 41 cumulative runtime checks
passed on disposable SQLite with simulated provider responses. Chrome launch was
also blocked, so frontend interactions, real provider generation, detached worker
startup and MySQL concurrency remain unverified. No production work or reset.
Pre-existing unrelated structured-world/timeline changes were preserved.


2026/11/07 poetry review follow-up: the first reviewer confirmed the local MySQL
migration/indexes are in place (no poetry usage yet). All thirteen reported issues
were addressed: latest-only retry, relative world links, retained stopped-cost
estimates, recovering/immediate polling, explicit previous-text context, aligned
activity filtering, deliberate New selection, note attribution/restore, original
Claude world prompt, bounded cancellation checks, shared model-owned expiry/stop
and dedicated activity controller, plus HTTP-safe cryptographic UUID generation.
53 isolated runtime and five JavaScript checks passed. Browser checks covered the
empty local workspace, mobile draft/pane continuity, desktop structure and activity
menu without creating writing/conversations or sending a provider request. See the
review-corrections section of POETRY_ANALYSIS_IMPLEMENTATION.md for remaining limits.

2026/11/07 second poetry review: latest-attempt JSX lookup is now explicit findLast;
world timeout copy and unknown-stop no-op semantics restored. Guarded model-owned
failRun cleanup retains the last streamed tail and releases active turns promptly
on end-of-stream access loss. 59 cumulative isolated runtime checks and seven
focused JavaScript checks passed, alongside build/lint/Pint/syntax checks. No real
provider, normal database fixtures, deployment or commit.


## Account profile — 2026/11/07

`/account` is a shared Livewire/Flux profile destination from the React dashboard
and studio/world header. Authors can edit display name/bio and upload or remove a
JPG/PNG/WebP avatar (2 MB limit). Account lives entirely in the studio shell:
`/account/security` mounts the existing React 2FA/passkey settings as an island
(`resources/js/account-security.jsx`), and `/dashboard/security` plus the GET of
`/user/confirm-password` redirect there. The sidebar shows the saved avatar and
studio uses display name.
Own-account policy and account.view protect route, render and actions. Shared user
name/email/password are unchanged. Missing publishing profiles are created on save;
existing ones update in place. No migration is required. Failed database saves
remove their new upload; replaced historical avatar files are retained.

11 disposable runtime checks passed, covering create/update, field preparation,
identity preservation, valid image storage, validation, avatar removal and ownership.
Focused ESLint/Pint, PHP syntax, route registration, frontend build and diff checks
passed. Browser confirmed profile rendering and navigation to Security; subsequent
mobile verification was blocked by browser debugger synchronization timeout.
The actual author's profile was not changed. No production deployment or commit.

## World sandbox layout — 2026/11/07

The sandbox shows one working surface at a time: Discuss | Board | Timeline | List.
Discuss gives the conversation the main area with a rail of what it produced; the
other modes give the arrangement the space and turn the conversation into a drawer.
Details open as a slide-over only for a selection or a chosen action (`$panel` is
empty otherwise); structured records keep their full-width editor. Each exercise
remembers its last mode in the session. Assistant replies over 6,000 characters show
as a card that opens a reader (`AssistantMessage::readsAsDocument()`). Board cards
are compact by default (a per-browser preference), links show for the selected card
unless "All connections" is ticked, and Tidy layout (`WorldExercise::tidyBoard()`)
arranges rows by kind and events in story order to the board's width, with Undo.

## Standards cleanup — 2026/11/07

Publishing saves now run through PublishingContent with model-owned slug allocation,
locked parent/record authorization and edit-token conflict checks. All four React
publishing editors send the loaded token. Browser recovery is author-scoped, keeps
its base version, offers explicit comparison/restoration and tolerates blocked or
full storage. Historical unscoped copies are ignored because their owner is unknown.
Publishing lists use policy-derived capabilities for row and bulk actions.

Sandbox alternative creation and event sequencing live on their subject models;
Livewire retains UI coordination and open-form revision handling. Connection discovery
and poetry retry validation live in their forms/requests. Unexpected world assistant
exceptions are logged with turn/exercise context. Reader feeds share their loading
hook; date/time labels and supported lookup/compile formats are explicit. AGENTS.md
project paths and stack descriptions match the current Laravel application.

Full ESLint, Pint, frontend build, Composer validation and diff checks passed.
32 isolated PHP runtime checks covered publishing conflicts/ownership/capabilities,
managed-novel protections, sequencing, forks, compile formats and failure diagnostics;
11 JavaScript checks covered recovery isolation/storage errors/date formatting.
The existing 59-check poetry rehearsal also passed. Fixtures used disposable SQLite
transactions and simulated providers; real MySQL races/provider workers were not run.
Browser confirmed the publishing list and populated poem editor load without editing
or saving author data. Recent view decluttering was preserved. No migration required.

## Local experimentation authorization — 2026/11/07

Tapuwa explicitly confirms this local environment is disposable test data used for
structural and visual experiments before live deployment. Agents may adjust local
sample content, ratings and arrangements and redo experiments as needed within the
requested work. Do not treat this authorization as applying to Anubis/production.
Use populated examples to deliver real visual feedback, not only lists or proposals.

## Arc visual workspace — 2026/11/07

The active local trio arcs have 33 provisional 0–100 connection ratings for visual
experimentation (Samuelá 10, Tamarius 10, Tiberius 13). These are illustrative design
fixtures, including speculative values for offstage/separated scenes, not canon.
The arc workspace now uses a fixed-scale interactive SVG curve with numbered beat
markers, a horizontal beat selector and one selected detail panel with event/source
links and existing edit/archive controls. Missing ratings break the line rather
than being interpolated; single points remain selectable. Character accents are
stable. The graph scrolls within its own region on narrow screens.

composer verify passed. Browser exercised graph selection, beat-strip navigation,
keyboard activation and the selected-beat edit form; all three arcs were rated
through the actual forms. A 390px viewport had page width 390px and the 640px graph
contained within its 301px scroll region. No new errors appeared in the normal log.
Local production assets rebuilt for immediate viewing; no deployment or migration.

## Error incidents and feature pauses — 2026/11/08

Local implementation adds correlated private incident references, deduplicated email
alerts with scheduler retries, safe server/Livewire/API error responses, persistent
feature pauses and browser notices that preserve unsaved work. HTTP mutations and
Livewire requests are guarded until explicit operator resolution. Known expected
client/provider outcomes do not trigger shared feature pauses. Operations use
`php artisan dreamers:incidents list|notify|resolve`; diagnostic state is independent
of MySQL under private persistent storage. Local log mail does not deliver alerts.
See `docs/ERROR_INCIDENTS.md` for scope, configuration, verification and release gaps.
No reset, migration, production change or real alert email accompanied this work.

## Incident pause threshold and admin page — 2026/11/08

Unexpected errors now open a watching incident and alert by email; a feature pauses
only after 3 occurrences or 2 distinct users on one error signature within 10
minutes (`config/incidents.php`), with a second email on pause. Studio > Incidents
(`incidents.manage`, superadmin; migration `2026_11_08_000001`) resolves or pauses
incidents, and `php artisan dreamers:incidents release` resolves all open ones for
the Forge deploy script. See `docs/ERROR_INCIDENTS.md`. Migration run locally only.

## External chat workflow: account MCP and exchange imports — 2026/11/10

Local, uncommitted, undeployed. Model conversation moves to the author's own Claude,
ChatGPT or Codex client; DreamersPalette stays the durable home. A read-only account
MCP server (`/mcp/account`, Passport OAuth on a separate `api` guard, four tools) is
registered only when `ACCOUNT_MCP_ENABLED` is true (on in local `.env` only). Authors
choose readable material under Account → External access; default deny. Work returns as
an exchange Markdown package (`dreamerspalette-exchange` fenced JSON), uploaded or pasted
in the sandbox (Import work) or poetry workspace (Import analysis). World packages stage
through the same `SandboxProposals` code as internal replies via `ProposalSource`; no
turn, connection or usage row is created. Imports stay pending until canon review.

Migrations `2026_11_10_000001`, `000002` and Passport's five are applied locally only.
Verified by rolled-back scratch runs, real HTTP requests, locally minted tokens and
`composer verify`. Not verified: real client connections, the browser OAuth consent
flow, and all new screens in a browser. See `docs/MCP_AND_EXTERNAL_CHAT_WORKFLOW_PLAN.md`.

## Usability overhaul (local, undeployed) — 2026/11/26

- One navigation definition, `app/Support/AppNavigation.php`, feeds the Blade header and the React `TopBar` (via the `/api/auth/user` payload, including `search_world_url`). One frame, `resources/css/app-frame.css`, serves both shells.
- Vocabulary: a long work is a "Book" in every label (routes, classes and columns keep Manuscript/Novel). Versions, "Save as Draft N", Export, Feedback pack, AI accounts, Open questions and Who knows what replace the older labels.
- World Home is `studio.world` (`Worlds\Home`); Magic moved to `studio.world.magic`. `WorldTools` groups the tools into four menus; `WorldSearch` sits in the top bar.
- Publish and Versions live on the book bar; the Publish page also holds the cover, "Take offline" and publishing history.
- Lists use `<x-studio.archived-link>` for archived records, and archiving shows an undo toast that calls the same restore method.
- `publishing_profiles.last_opened` (migration `2026_11_26_000001`) remembers the last book, chapter and world; it has been applied to the local database only.

## Generated maps (atlas) — 2026/12/04

- A map can be `kind = atlas`: a generator definition and V2 state live on `studio_world_maps` (`atlas_*` columns, migration `2026_12_04_000001`, applied locally only), edited in a dedicated page at `studio.world.map.atlas` and saved with a PNG preview through `AtlasMapController`. The engine source is `resources/js/atlas`; see `docs/WORLD_ATLAS.md`.
- `studio:import-atlas` creates an atlas map from `resources/atlas/worlds/{definition}`. It has not been run against a real world.
