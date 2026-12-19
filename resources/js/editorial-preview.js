function passageEnd(characters, start) {
    let boundary = characters.indexOf("\n", start);
    while (boundary !== -1) {
        let next = boundary + 1;
        while ([" ", "\t", "\r"].includes(characters[next])) next++;
        if (characters[next] === "\n") {
            while (["\n", "\r"].includes(characters[next])) next++;
            return next;
        }

        boundary = characters.indexOf("\n", boundary + 1);
    }

    return characters.length;
}

function prepareChapter(source, changes) {
    const characters = Array.from(source);
    const ordered = changes.map((change, index) => ({ ...change, index }))
        .sort((first, second) => first.start - second.start || first.index - second.index);
    const passages = [];
    let start = 0;
    let changeIndex = 0;

    while (start < characters.length || passages.length === 0) {
        let end = passageEnd(characters, start);

        const entries = [];
        while (changeIndex < ordered.length && (ordered[changeIndex].start < end || end === characters.length)) {
            const change = ordered[changeIndex++];
            entries.push(change);
            const changeEnd = change.start + change.length;
            if (changeEnd <= end) continue;

            end = passageEnd(characters, changeEnd);
        }

        passages.push({ start, end, entries });
        start = end;
    }

    return { characters, passages };
}

const MARK_ONLY = /^[\s\p{P}\p{S}]+$/u;
const CONTEXT_SIZE = 70;
const STATE_LABELS = { undecided: "Undecided", accepted: "Accepted", declined: "Declined", applied: "Applied", locked: "Locked", concern: "Concern" };
const STATE_CHIPS = {
    undecided: "bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300",
    accepted: "bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200",
    declined: "bg-zinc-100 text-zinc-500 line-through dark:bg-zinc-800 dark:text-zinc-400",
    applied: "bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300",
    locked: "bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400",
    concern: "bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200",
};
const KIND_LABELS = { correction: "Correction", review: "Author review", concern: "Concern" };

export default function editorialPreview(preview) {
    const { characters, passages } = prepareChapter(preview.source, preview.changes);
    const changes = passages.flatMap((passage) => passage.entries.map((change) => ({ ...change, passage: passage.start })));
    const passageByStart = new Map(passages.map((passage, position) => [passage.start, { ...passage, number: position + 1 }]));
    const categoryCounts = [...new Set(changes.map((change) => change.category))].map((name) => ({
        name,
        count: changes.filter((change) => change.category === name).length,
    }));
    const ready = preview.status === "ready";
    const applied = new Set(preview.accepted ?? []);
    const blocked = new Set(preview.blocked);
    const eligible = change => change.kind !== "concern" && !blocked.has(change.index) && !applied.has(change.index);
    const patternKey = change => JSON.stringify([change.original, change.replacement]);
    const patterns = new Map();
    for (const change of changes.filter(eligible)) {
        const key = patternKey(change);
        if (!patterns.has(key)) patterns.set(key, { key, label: (change.original || "∅") + " → " + (change.replacement || "∅"), count: 0 });
        patterns.get(key).count++;
    }
    const contexts = new Map();

    return {
        ready,
        mode: "inline",
        category: "",
        pattern: "",
        undecidedOnly: false,
        active: null,
        listOpen: false,
        configOpen: false,
        noticeOpen: true,
        isSheet: false,
        card: { top: 0, left: 0 },
        applying: false,
        explaining: false,
        saving: false,
        failed: false,
        reasons: {},
        version: preview.review_version,
        selected: (preview.decisions?.selected ?? []).filter(index => !blocked.has(index)),
        declined: preview.decisions?.declined ?? [],
        categories: categoryCounts,
        patterns: Array.from(patterns.values()).filter(row => row.count > 1),
        passages,
        changes,
        eligible,

        init() {
            const query = window.matchMedia("(max-width: 639px)");
            this.isSheet = query.matches;
            query.addEventListener("change", (event) => {
                this.isSheet = event.matches;
                this.$nextTick(() => this.placeCard());
            });
        },

        async explain(index) {
            if (this.explaining) return;
            this.explaining = true;
            try {
                const reason = await this.$wire.explain(index);
                this.reasons[index] = reason || "No explanation received. Check account activity before retrying.";
                this.$nextTick(() => this.placeCard());
            } finally {
                this.explaining = false;
            }
        },

        inScope(change) {
            return (!this.category || this.category === change.category)
                && (!this.pattern || patternKey(change) === this.pattern);
        },

        state(change) {
            if (blocked.has(change.index)) return "locked";
            if (applied.has(change.index)) return "applied";
            if (change.kind === "concern") return "concern";
            if (this.declined.includes(change.index)) return "declined";
            return this.selected.includes(change.index) ? "accepted" : "undecided";
        },

        stateLabel(change) {
            return STATE_LABELS[this.state(change)];
        },

        chipClass(change) {
            return STATE_CHIPS[this.state(change)];
        },

        // Accepted, applied and still-undecided suggestions all read as part of the revised text.
        proposed(change) {
            return applied.has(change.index) || (eligible(change) && !this.declined.includes(change.index));
        },

        get visible() {
            return changes.filter(change => this.inScope(change)
                && (!this.undecidedOnly || this.state(change) === "undecided"));
        },

        get filterCount() {
            return [this.category, this.pattern, this.undecidedOnly].filter(Boolean).length;
        },

        get current() {
            return changes.find((change) => change.index === this.active);
        },

        get currentPosition() {
            return this.visible.findIndex((change) => change.index === this.active) + 1;
        },

        get counts() {
            return changes.reduce((counts, change) => {
                counts[change.kind]++;
                return counts;
            }, { correction: 0, review: 0, concern: 0 });
        },

        get progress() {
            const states = changes.map((change) => this.state(change));
            const total = (kind) => states.filter((state) => state === kind).length;
            const accepted = total("accepted");
            const declined = total("declined");
            const toReview = total("undecided");
            const decidable = accepted + declined + toReview;

            return {
                suggestions: this.counts.correction + this.counts.review,
                accepted, declined, toReview, decidable,
                applied: changes.filter((change) => applied.has(change.index) && change.kind !== "concern").length,
                percent: decidable ? Math.round(100 * (accepted + declined) / decidable) : 0,
            };
        },

        get summary() {
            const { suggestions, accepted, declined, toReview, applied: appliedCount } = this.progress;
            const parts = [suggestions + (suggestions === 1 ? " suggestion" : " suggestions")];
            if (appliedCount) parts.push(appliedCount + " applied");
            if (ready) parts.push(accepted + " accepted", declined + " declined", toReview + " to review");
            if (this.counts.concern) parts.push(this.counts.concern + (this.counts.concern === 1 ? " concern" : " concerns"));

            return parts.join(" · ");
        },

        get readyToApply() {
            return ready && this.selected.length > 0 && this.progress.toReview === 0;
        },

        get undecidedInView() {
            return this.visible.filter((change) => this.state(change) === "undecided");
        },

        get decidedInView() {
            return this.visible.filter((change) => ["accepted", "declined"].includes(this.state(change)));
        },

        get groups() {
            const groups = [];
            for (const change of this.visible) {
                let group = groups[groups.length - 1];
                if (!group || group.passage !== change.passage) {
                    group = { passage: change.passage, number: passageByStart.get(change.passage).number, rows: [] };
                    groups.push(group);
                }
                group.rows.push(change);
            }

            return groups;
        },

        label(value) {
            return String(value).replace(/[_-]/g, " ").replace(/^./, (first) => first.toUpperCase());
        },

        kindLabel(kind) {
            return KIND_LABELS[kind];
        },

        ariaLabel(change) {
            return `${this.label(change.category)}: ${change.original || change.replacement}, ${this.stateLabel(change).toLowerCase()}`;
        },

        isChip(change) {
            const text = change.original + change.replacement;
            return change.kind !== "concern" && text !== "" && MARK_ONLY.test(text);
        },

        // Whitespace and bare punctuation are invisible at reading size, so they are drawn as a symbol.
        mark(text) {
            return text.replace(/\n/g, "¶").replace(/\s/g, "␣");
        },

        text(start, end) {
            return characters.slice(start, end).join("");
        },

        // Text around a change, cut at word boundaries, so a suggestion is recognisable without its page.
        context(change, size = CONTEXT_SIZE) {
            const key = change.index + ":" + size;
            if (contexts.has(key)) return contexts.get(key);

            const passage = passageByStart.get(change.passage);
            const end = change.start + change.length;
            const from = Math.max(passage.start, change.start - size);
            const to = Math.min(passage.end, end + size);
            const flat = (value) => value.replace(/\s*\n\s*/g, " ");
            const before = flat(this.text(from, change.start));
            const after = flat(this.text(end, to)).replace(/\s+$/, "");
            const parts = {
                before: from > passage.start ? "…" + before.replace(/^\S*\s/, "") : before,
                after: to < passage.end ? after.replace(/\s\S*$/, "") + "…" : after,
            };
            contexts.set(key, parts);

            return parts;
        },

        segments(passage, inline = false) {
            const segments = [];
            let cursor = passage.start;
            for (const change of passage.entries) {
                if (change.start < cursor || (!inline && !this.proposed(change))) continue;

                if (change.start > cursor) segments.push({ text: this.text(cursor, change.start) });
                segments.push({ change });
                cursor = change.start + change.length;
            }
            if (cursor < passage.end) segments.push({ text: this.text(cursor, passage.end) });

            return segments;
        },

        revised(passage) {
            return this.segments(passage).map((segment) => segment.change?.replacement ?? segment.text).join("");
        },

        setMode(mode) {
            const anchor = this.readingAnchor();
            this.mode = mode;
            this.$nextTick(() => {
                this.restoreAnchor(anchor);
                this.placeCard();
            });
        },

        get scroller() {
            return this.$root.closest("#studio-main");
        },

        readingAnchor() {
            const top = this.scroller.getBoundingClientRect().top + 56;
            const row = Array.from(this.$refs.reader.querySelectorAll("[data-passage]")).find((element) => element.getBoundingClientRect().bottom > top);
            return row ? { start: row.dataset.passage, offset: top - row.getBoundingClientRect().top } : null;
        },

        restoreAnchor(anchor) {
            if (!anchor) return;

            const row = this.$refs.reader.querySelector(`[data-passage="${anchor.start}"]`);
            if (!row) return;

            const top = this.scroller.getBoundingClientRect().top + 56;
            this.scroller.scrollTop += row.getBoundingClientRect().top + anchor.offset - top;
        },

        findingElement(index) {
            return this.$refs.reader.querySelector(`[data-finding="${index}"]`);
        },

        // The change settles in the upper third so the card opening below it stays on screen.
        reveal(index) {
            const element = this.findingElement(index);
            if (!element) return;

            const scroller = this.scroller;
            const offset = element.getBoundingClientRect().top - scroller.getBoundingClientRect().top;
            const floor = this.$refs.toolbar.offsetHeight + 24;
            scroller.scrollTo({ top: scroller.scrollTop + offset - Math.max(floor, scroller.clientHeight * 0.3), behavior: "smooth" });
        },

        placeCard() {
            const card = this.$refs.card;
            const element = this.active === null ? null : this.findingElement(this.active);
            if (!card || !element || this.isSheet) return;

            const reader = this.$refs.reader.getBoundingClientRect();
            const rects = element.getClientRects();
            const first = rects[0];
            const last = rects[rects.length - 1];
            const gap = 8;
            const fitsBelow = last.bottom + gap + card.offsetHeight < window.innerHeight - 80;
            const fitsAbove = first.top - gap - card.offsetHeight > 112;
            const above = !fitsBelow && fitsAbove;

            // The card never slides under the sticky toolbar or apply bar, whichever way it was placed.
            const floor = this.$refs.toolbar.getBoundingClientRect().bottom + gap;
            const ceiling = (this.$refs.bar?.getBoundingClientRect().top ?? window.innerHeight) - gap - card.offsetHeight;
            const wanted = above ? first.top - card.offsetHeight - gap : last.bottom + gap;

            this.card = {
                top: Math.max(floor, Math.min(wanted, Math.max(floor, ceiling))) - reader.top,
                left: Math.min(Math.max(0, first.left - reader.left), Math.max(0, reader.width - card.offsetWidth)),
            };
        },

        revealRow(index) {
            const list = this.$refs.list;
            const row = list?.querySelector(`[data-row="${index}"]`);
            if (!row || list.offsetParent === null) return;

            const offset = row.getBoundingClientRect().top - list.getBoundingClientRect().top;
            if (offset < 0 || offset > list.clientHeight - row.offsetHeight) list.scrollTop += offset - list.clientHeight / 3;
        },

        inspect(index, scroll = true) {
            if (!changes.some((entry) => entry.index === index)) return;

            this.mode = "inline";
            this.active = index;
            this.$nextTick(() => {
                if (scroll) this.reveal(index);
                this.placeCard();
                this.revealRow(index);
            });
            if (scroll) setTimeout(() => this.placeCard(), 500);
        },

        pick(index) {
            this.listOpen = false;
            this.inspect(index);
        },

        close() {
            this.active = null;
            this.listOpen = false;
        },

        step(direction) {
            const visible = this.visible;
            if (!visible.length) return;

            const position = visible.findIndex((change) => change.index === this.active);
            const next = position === -1 ? (direction > 0 ? 0 : visible.length - 1)
                : (position + direction + visible.length) % visible.length;
            this.inspect(visible[next].index);
        },

        advanceFrom(change) {
            const undecided = changes.filter((entry) => this.inScope(entry) && this.state(entry) === "undecided");
            const next = undecided.find((entry) => entry.index > change.index) ?? undecided[0];
            if (next) this.inspect(next.index);
            else this.active = null;
        },

        async choose(change, decision) {
            if (!(await this.decide([change], decision))) return;

            if (decision === "clear") this.$nextTick(() => this.placeCard());
            else this.advanceFrom(change);
        },

        async bulk(scope, decision) {
            const verb = { accept: "Accept", decline: "Decline", clear: "Clear decisions on" }[decision];
            if (scope.length > 1 && !window.confirm(`${verb} ${scope.length} suggestions in view?`)) return;

            await this.decide(scope, decision);
        },

        onKey(event) {
            if (event.ctrlKey || event.metaKey || event.altKey || event.defaultPrevented) return;
            if (event.target.closest?.("input, textarea, select, [contenteditable], [role='menu'], [role='listbox']")) return;

            const current = this.current;
            const decidable = current && ready && eligible(current);
            const actions = {
                j: () => this.step(1),
                k: () => this.step(-1),
                ArrowDown: () => current && this.step(1),
                ArrowUp: () => current && this.step(-1),
                a: () => decidable && this.choose(current, "accept"),
                d: () => decidable && this.choose(current, "decline"),
                u: () => decidable && this.choose(current, "clear"),
                Escape: () => this.close(),
            };
            const action = actions[event.key];
            if (!action) return;

            if (event.key !== "Escape" || current || this.listOpen) event.preventDefault();
            action();
        },

        async decide(scope, decision) {
            if (!ready || this.saving || this.failed || this.applying) return false;
            const indices = new Set(scope.filter(eligible).map(change => change.index));
            if (!indices.size) return false;

            const selected = this.selected.filter(index => !indices.has(index));
            const declined = this.declined.filter(index => !indices.has(index));
            switch (decision) {
                case "accept": selected.push(...indices); break;
                case "decline": declined.push(...indices); break;
                case "clear": break;
                default: throw new Error("Unknown decision " + decision);
            }
            this.saving = true;
            try {
                const version = await this.$wire.decide(preview.id, this.version, selected, declined);
                if (version !== this.version + 1) {
                    this.failed = true;
                    return false;
                }
                this.version = version;
                this.selected = selected;
                this.declined = declined;

                return true;
            } catch {
                this.failed = true;

                return false;
            } finally {
                this.saving = false;
            }
        },

        async apply(wire, undo = false) {
            if (this.applying || this.saving || this.failed || (!undo && !this.selected.length)) return;

            const count = this.selected.length;
            const message = undo
                ? "Undo the last application? The working draft returns to its text before it."
                : `Write ${count} accepted ${count === 1 ? "change" : "changes"} into the working draft? You can undo the last application.`;
            if (!window.confirm(message)) return;

            this.applying = true;
            try {
                await wire.applyPass(preview.id, this.version, undo);
            } finally {
                this.applying = false;
            }
        },
    };
}
