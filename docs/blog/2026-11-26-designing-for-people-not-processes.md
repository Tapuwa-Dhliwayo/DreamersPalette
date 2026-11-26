# Designing for people, not processes

Source notes for a blog post about the DreamersPalette usability overhaul, 2026/11/26.
Written to be drafted from with Codex. Everything below is what actually happened in the
working session, including the parts that went wrong. Section 11 lists what the post must not
claim.

---

## 1. The one-line story

An engineer built a writing app for himself, and it worked, because he knew how it was built.
A conversation at work about usability made him ask how much of his engineering thinking had
leaked into the interface. A structured review said: most of it. One day of planning and
building later, the same app reads as something made for other people. Tapuwa's own verdict
after comparing the live site with the rebuilt local one:

> "This feels like an app developed for people. My current dashboard is for me."

## 2. Where it started

The trigger was a discussion with a superior at work about UI/UX: number of clicks to a
desired action, readability without a manual, dashboards and views whose purpose is obvious.
That raised an uncomfortable question about DreamersPalette, a personal tool:

- Tapuwa describes himself as a process person.
- Because the app was personal, he did not see that quick actions were buried behind several
  screens, or that common tasks took more clicks and more thought than they should.
- He had felt it, and ignored it.

Background on the app, for readers:

- **DreamersPalette** is a writing and publishing platform. Public readers see poems,
  collections and books.
- **Publishing** (poems, collections, novels, chapters) is a React 19 app.
- **The writing studio** (manuscripts, drafts, worldbuilding, an AI sandbox) is Laravel 13 +
  Livewire 4 + Flux Pro.
- Live data at the time: 1 book, 2 manuscripts, 83 poems, 1 world ("Asprino 9").

## 3. The reading that framed the review

Before any critique, a reading guide was written (published as a private artifact, "Designing
for people, not processes"). These are the ideas and sources the work leaned on.

### 3.1 The core idea: implementation model vs mental model

Alan Cooper's distinction (*The Inmates Are Running the Asylum*, *About Face*):

- The **implementation model** is how software is built: tables, relations, states, jobs.
- The **mental model** is how a person thinks about their task.
- Engineers tend to build screens that mirror the implementation: every entity gets a list
  page, every list a detail page, and every action lives on the record it changes. That is
  correct, but it moves the navigation work onto the user. To do one thing they must know
  which record owns it.

This turned out to be the single best description of what was wrong with DreamersPalette.

### 3.2 Six ideas carried through the work

1. **Count thinking, not just clicks.** The "three-click rule" is a myth: Nielsen Norman Group
   research found people happily click more when each click is obvious. What makes people quit
   is a click they have to think about ("information scent").
2. **Top tasks** (Gerry McGovern). A few tasks make up most use. They should be visible where
   the user lands, in their words, one action away. Everything else can be deeper.
3. **Recognition beats recall** (one of Jakob Nielsen's ten heuristics). Let people see
   options rather than remember where things live.
4. **Progressive disclosure.** Show what most people need most of the time; put the rest one
   deliberate step away. The engineer's failure mode is the reverse: every option exposed
   because every option exists.
5. **Speak the user's language.** Words like *entity, sync, exchange, incident, worker, queue*
   are the builder's vocabulary. A writer thinks in *stories, chapters, characters, drafts*.
6. **Do the hard work to make it simple** (GOV.UK design principles). Simplicity is shifted
   work: defaults, remembered state and sensible ordering, so the user doesn't carry it.

### 3.3 The reading list (in the order recommended)

Start here:

- Steve Krug, *Don't Make Me Think, Revisited* (2014). People scan and pick the first
  reasonable option; design for that.
- Jakob Nielsen, *10 Usability Heuristics for User Interface Design* (Nielsen Norman Group
  article): https://www.nngroup.com/articles/ten-usability-heuristics/. Used as the lens for
  the critique.
- Alan Cooper, *The Inmates Are Running the Asylum* (1999; 2004 edition). Written about
  exactly this question: what happens when engineers design the software they build.

Then deeper:

- Don Norman, *The Design of Everyday Things* (revised edition, 2013). Affordances,
  signifiers, feedback, mapping.
- Jeff Johnson, *Designing with the Mind in Mind* (3rd edition, 2020). The psychology behind
  the rules; explains *why* the heuristics hold, which suits an engineer.
- Adam Wathan & Steve Schoger, *Refactoring UI* (2018): https://www.refactoringui.com/.
  Visual hierarchy for developers.
- Jon Yablonski, *Laws of UX* (site and book, 2020): https://lawsofux.com/. Hick's law,
  Fitts's law, Jakob's law.
- Alan Cooper et al., *About Face* (4th edition, 2014). Implementation vs mental models;
  "excise" (work that serves the software, not the user).
- Gerry McGovern, *Top Tasks* (2018). The direct answer to "quick actions should be one
  click away".

For testing and words:

- Steve Krug, *Rocket Surgery Made Easy* (2009). Do-it-yourself usability testing.
- Government Digital Service, *Government design principles*:
  https://www.gov.uk/guidance/government-design-principles. "Start with user needs" and "Do
  the hard work to make it simple".
- Jenifer Tidwell et al., *Designing Interfaces* (3rd edition, 2020). A catalogue of proven
  patterns.

Tapuwa is reading through this list and intends to continue; the post can frame it as a
reading list in progress.

### 3.4 Self-check: has engineer thinking leaked into the UI?

The guide included an eight-point checklist. Every point turned out to apply in some form:

1. Navigation matches the database tables.
2. The most common action is on a detail page.
3. The landing screen is a list, not a starting point.
4. Labels use internal names.
5. Every option has equal weight.
6. The app forgets where you were.
7. Operational screens sit beside everyday ones.
8. You would need to explain it before handing it over.

## 4. The critique

The review was grounded in the running app: 17 screens screenshotted at desktop (1440 px) and
phone (390 px) width, plus tracing navigation links through the code.

### 4.1 What was already right

- "Resume your work" on the dashboard, naming the chapter: the mental-model design done right.
- The writing view's typography and calm.
- Empty states that explain the record and offer one action.
- yyyy/mm/dd dates throughout.

### 4.2 What was wrong

1. **Two apps, two front doors.** Login landed on the React dashboard with a sidebar. Clicking
   "Manuscripts" dropped you into the studio with a different top bar, different items,
   different labels. The logo went to a different place in each. To a non-technical person
   this feels like switching websites.
2. **Publishing a book was hidden.** The book's publish page had no link from the book itself.
   It was reachable only from a dashboard alert that appeared while a finished draft was
   waiting. (The first version of the critique said "unreachable"; checking the code properly
   found the alert link. The correction was recorded rather than glossed over.) Review access
   had no link anywhere.
3. **Three names for one thing:** Manuscript, Novel, Book.
4. **The system's vocabulary on screen.** "Finish draft" sounded like "I'm done", but it
   actually locked a snapshot and started the next draft: a git commit wearing a writer's
   word. Also "0 locked drafts", "Compile", "Retained releases", "Release 1 · Before studio
   adoption", "Saved to server", "Activity · 0 working · 0 updates", "Retained summary".
5. **The AI Sandbox start screen was a prompt builder.** Title, question, "Instructions for
   this exercise", "Retained summary", and a checkbox list of every world record. The writer
   was configuring the assistant's prompt.
6. **Worlds: 13 tabs of equal weight, opening on an empty one.** Sandbox, Encyclopedia, Magic,
   Characters, Timeline, Arcs, Alignment, Relationships, Compare, Maps, Calendars,
   Investigations, Knowledge: a list of tables, not of jobs. A world opened on "Magic systems",
   which was empty. On a phone the strip scrolled sideways with most tabs hidden.
7. **Lists where a starting point should be,** with Archive as prominent as opening the record.
8. **Operations beside writing.** "Incidents" sat in the main nav next to "Write".

### 4.3 Top tasks: clicks and decisions before and after (targets)

| Top task | Before | Target |
|---|---|---|
| Continue writing | 1 click, 1 decision (pick from a mixed list) | 1 click, 0 decisions |
| Look up a character or place | 4 clicks, 3 decisions | 1 action: search from anywhere |
| Publish the book | ~9 clicks, 4 decisions; no link from the book | 3 clicks, 0 decisions |
| Start an AI exploration | 4 clicks + a 4-field form | 2 clicks, 1 decision |
| Ask for editorial review | Typed URL only | 2 clicks from the book |

Counts were traced from the code paths, not timed with real users.

## 5. The plan

Tapuwa read the critique, agreed, and asked for a big plan rather than small fixes. The plan
was written as a shared document ("DreamersPalette Usability Overhaul") with exact files and
line numbers per phase, so it could be parsed and challenged.

### 5.1 Six decisions, each with a recommendation

| # | Decision | Chosen | Why |
|---|---|---|---|
| D1 | How to get one app | Keep both stacks; share one navigation definition and one frame | Same result for the user without a ~2,900-line rewrite |
| D2 | Shell layout | A top bar with 4 items + your name menu | Writing needs full width |
| D3 | One name | "Book" everywhere | Readers already see `/books` |
| D4 | Old Novels/Chapters screens | Remove from navigation | The only live book is studio-managed |
| D5 | Remember where you were | A new `last_opened` column | Works across devices; the only schema change |
| D6 | Rename "Finish draft" | "Save as Draft N" | Says what is kept and that writing continues |

Principle for the decision record: nothing changed drafts, locking, release or permission
rules. Only navigation, naming and entry points.

### 5.2 Eight phases

1. One home and one shell (shared navigation class, shared frame CSS, a "Continue writing"
   block).
2. One book lifecycle: a book bar with Write, Versions, Get feedback, Export, Save as
   Draft N and Publish.
3. A full vocabulary pass (a rename table of ~30 labels).
4. Worlds: a world home page, 13 tools grouped into 4 (People & places, Story, Rules &
   setting, Thinking), search from anywhere.
5. Lists: Archive into ⋯ menus, Undo instead of confirm for recoverable actions.
6. The writing screen: two bars instead of four rows; a phone layout.
7. Sandbox: one question box; named characters picked up automatically.
8. Settings: everything under your name in one place.

## 6. How it was built

- The one database migration was written and run first, on request, so it would not block
  later work.
- The code was written by Sonnet subagents in three rounds, with file sets kept apart so
  parallel agents didn't collide. The orchestrating session reviewed and verified between
  rounds.
  - Round 1: shell, home and settings; worlds and Sandbox.
  - Round 2: the book lifecycle and writing screen; lists, archive and undo.
  - Round 3: vocabulary sweep, search in the top bar, polish.
- Scale: about 116 files touched, roughly 2,240 lines added and 650 removed (uncommitted at
  the time of writing).
- New single sources of truth: `app/Support/AppNavigation.php` (navigation for both stacks)
  and `app/Support/WorldTools.php` (world tool groups).

Bugs caught by screenshots between rounds:

- The studio lost its background image: an old CSS rule overrode the new shared frame.
- The Sandbox start screen had a stray back link and a full-width record picker.
- Prose sat directly under the chapter title once the formatting row moved.
- Filler subtitles on the Poems page ("Write, organize, and publish individual pieces"),
  against the project's own copy rules.

## 7. What changed for a writer

- **One app:** the same frame and top bar everywhere (Home, Books, Worlds, Poems, search, your
  name). The logo always goes Home.
- **Home opens on "Continue writing"** with the book and chapter named.
- **Books:** with one book you land in it. The book bar has Publish one click away. "Save as
  Draft 1" replaces "Finish draft"; "Versions" replaces "Drafts". The Publish page preselects
  the newest version and shows the reader-site status, cover and Take offline in one block.
- **Worlds:** each world opens on a home page with search, recently changed records, linked
  books and the four tool groups. Search in the top bar finds a character in one step from
  any studio page.
- **Sandbox:** "What do you want to explore in Asprino 9?", with named characters appearing as
  chips.
- **Lists:** Archive lives in ⋯ menus, followed by an 8-second Undo. Poems and Collections are
  tabs on one page with status pills; the bulk bar appears only after you tick something.
- **Words:** no Manuscript, Novel, Compile, "locked draft", "Saved to server", "Retained",
  "Exercise" or "Incidents" in visible text.

## 8. The verification story: the most honest part

This is probably the most useful section for the post, because it's where the process failed
and then improved.

### 8.1 What "verified" meant at first

After the build, the work was reported as verified:

- `composer verify` (syntax, formatting, lint, routes, Blade compile, frontend build),
- every changed page rendered through Livewire as the real user,
- screenshots of 15+ screens at two widths.

### 8.2 What it missed: pages that would not scroll

Tapuwa found unscrollable pages within minutes and asked how the work had been verified. The
honest answer:

- Render checks prove a page *builds*, not that it *behaves*.
- The screenshots were "full page", but in this app the browser window never scrolls; each
  page scrolls inside its own frame. So every screenshot only showed the top of the page. An
  unscrollable page looks perfect in that picture.
- Nobody, human or agent, had scrolled a page or clicked a menu in a real browser.

The fix to the process was a probe that wheel-scrolls from the middle of each page and
measures whether content extends past the frame, run on 29 pages at two widths. It found one
real failure (the new world home page) and two false alarms (text inside collapsed sections,
which Chrome still measures). Lesson recorded: UI work is verified by interaction, not by
renders and above-the-fold screenshots.

### 8.3 Load gaps between the two apps

Tapuwa noticed loading flashes when switching pages and suspected the React/Livewire mix.
Measuring rather than guessing:

| Switch | Before | After |
|---|---|---|
| Studio → React (Book → Poems) | Blank white page, "Loading…", frame at ~460 ms | Frame and top bar at ~80 ms |
| React → React | ~54 ms | ~42 ms |
| React → studio | ~410 ms | ~210 ms |
| World tool → world tool | ~280–310 ms (full reload) | ~110–260 ms (in-place swap) |

The server was never the bottleneck: studio pages answered in 60–110 ms and the session check
in 8 ms. The gap was the browser starting React from an empty page. Fixes:

- The server now paints the frame and top bar in the first HTML, so React takes over a page
  that already looks right.
- The session is embedded only on private dashboard pages, which are sent `no-store`.
- Bare loading text became skeleton rows inside the frame.
- The 2.36 MB PNG background became a 122 KB WebP.
- Livewire `wire:navigate` was added for world tools and lists, so they swap in place.

The verification caught a regression introduced by the fix itself: the frame padding was
applied twice on React pages, insetting the frame by 64 px and cutting off its bottom. It was
measured to the pixel and corrected.

Tapuwa's framing on why this mattered, even though users won't switch apps as much as the
builder does: the point is for it to make sense and not feel random.

### 8.4 Real data finds a real bug

Tapuwa asked to replace the local database with the live data. Within minutes he spotted
that Home said "Continue: Dawn of the Moon", but he had been doing writing exercises in **Dark
Tales**.

- Cause: "Continue writing" preferred the last book *opened* over the last book *written in*.
  Test browsing had opened Dawn of the Moon after the import. A writer opening an old book to
  look something up would have hit exactly the same thing.
- Fix: Continue now follows the chapter most recently edited, across all books. Opening a
  book records nothing.
- The general lesson: "where you last were" and "where you last worked" are different
  things, and a writing tool should follow work. Synthetic test data could not have shown
  this; real data did immediately.

## 9. Before / after at a glance

- **Navigation:** before, two shells (a sidebar in React, a 7-link top bar in the studio).
  After, one top bar everywhere.
- **Names:** Manuscript / Novel / Book became Book.
- **Publishing a book:** about 9 clicks and hidden, down to 3 clicks from the book.
- **Finding a character:** 4 clicks, down to 1 search from anywhere.
- **Worlds:** 13 equal tabs opening on an empty one became a world home plus 4 groups.
- **AI Sandbox:** a 4-field prompt form became one question box.
- **Archive:** a visible button next to every record became a ⋯ menu with Undo.
- **Studio → React switch:** a white flash and "Loading…" became the frame in about 80 ms.

## 10. Lessons worth writing about

1. **A personal tool hides its own usability debt.** The builder carries the implementation
   model in their head, so nothing feels hard. A fresh pair of eyes, even a structured review,
   names what you stopped seeing.
2. **Navigation that mirrors tables is the main symptom.** Fix the entry points and the words
   before touching visuals.
3. **Name things by what happens to the work.** "Finish draft" vs "Save as Draft 1" is a
   one-label change with an outsized effect.
4. **Recoverable actions want Undo, not confirmation.** Keep confirms for what readers see
   immediately (publish, unpublish, take offline).
5. **Verify by interaction.** Builds, renders and screenshots pass while a page cannot scroll.
6. **Measure before explaining.** The load gap looked like "two frameworks". The measurement
   showed the server was fast and the empty first paint was the problem.
7. **Real data beats test data for finding meaning bugs.** "Opened" vs "written" only showed
   up with real writing history.
8. **Corrections are part of the record.** Two claims in the first critique ("publishing is
   unreachable", "you have to click a small arrow to open a book") were wrong when checked,
   and the plan said so.

## 11. Facts to keep accurate (for Codex)

- **No real-user testing yet.** Click counts are traced from code; timings are headless Chrome
  against the local dev server (`php artisan serve`), not production. Don't present them as
  production performance or user research.
- **Still to verify by hand** at the time of writing:
  - Undo in a real browser.
  - Phone menus.
  - Version rows (they need a saved version).
  - Take offline (it was only reviewed in the code).
- **Nothing is deployed.** The work is uncommitted on the local machine. The `last_opened`
  migration must run when it is deployed.
- **Small known regression:** the browser Back button no longer warns about unsaved world-form
  edits (in-app links still do).
- **AI involvement:** Claude did the critique and the plan, and orchestrated the build;
  Sonnet subagents wrote most of the code. Tapuwa made every product decision, approved the
  plan, ran the comparison against live, and found the scrolling, load-gap, single-world and
  Dark Tales issues himself.
- **Privacy:** the artifacts mentioned (reading guide, plan, walkthrough charter) are private.
  Don't link them publicly without sharing them first. Don't publish live database details
  beyond what is in this file.
- **Dates use yyyy/mm/dd.**

## 12. Suggested outline for the post

1. Hook: "My dashboard is for me." The moment a personal tool stops being only personal.
2. The conversation at work, and the question it raised.
3. Implementation model vs mental model, in plain words, with one concrete DreamersPalette
   example ("Publish" hidden one level below the book).
4. The critique: three or four of the strongest findings, with the before/after table.
5. Decisions over details: the six decisions and why "keep both stacks" won over a rewrite.
6. What changed for a writer (screenshots: Home, book bar, world home, Sandbox start).
7. The verification story: unscrollable pages, the load gap, the Dark Tales bug.
8. Lessons (pick four or five from section 10).
9. The reading list, framed as "what I'm reading next".

Possible titles:

- "Designing for people, not processes"
- "My writing app was built for me. Here's how I rebuilt it for people."
- "The implementation model leaked into my UI"
