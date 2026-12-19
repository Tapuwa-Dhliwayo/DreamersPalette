// Incremental additions are evaluated against a frozen world. The incoming
// definition supplies proposals only, never replacements for existing features.
(function (A9) {
  "use strict";
  const foundation = A9.foundation;
  const equal = (a, b) => foundation.canonical(a) === foundation.canonical(b);

  function conflict(message, features = []) {
    throw Object.assign(new Error(message), { code: "unresolved_constraint", features });
  }

  function additionsFor(base, definition, selected) {
    const chosen = new Set(selected);
    if (!chosen.size || chosen.size !== selected.length) conflict("Select distinct new features");
    const islands = [], towns = [];
    for (const id of chosen) {
      if (Object.hasOwn(base.definition.rules.entities, id) || !Object.hasOwn(definition.rules.entities, id)) {
        conflict("Expected a new feature", [id]);
      }
    }
    for (const host of definition.anchors.landmasses) {
      if (host.realm !== "surface") continue;
      if (chosen.has(host.id) && host.role === "island") {
        const island = structuredClone(host);
        delete island.settlements;
        if (island.inlandSeas?.length || island.bridges?.length) conflict("Review dependent water and crossings first", [host.id]);
        islands.push(island);
      }
      for (const spec of host.settlements || []) {
        if (!chosen.has(spec.id)) continue;
        if (!Array.isArray(spec.at) || spec.landmarks?.length || !["land", "coast"].includes(spec.snap)) {
          conflict("Review the settlement's host and dependencies first", [spec.id]);
        }
        towns.push({ host: host.id, spec: structuredClone(spec) });
      }
    }
    if (islands.length + towns.length !== chosen.size) conflict("Only detached surface islands and settlements can be added", selected);
    return { islands, towns };
  }

  function openOcean({ w, h, F }) {
    const ocean = new Uint8Array(F.length);
    const queue = new Uint32Array(F.length);
    let end = 0;
    function visit(i) {
      if (F[i] > 0 || ocean[i]) return;
      ocean[i] = 1;
      queue[end++] = i;
    }
    for (let x = 0; x < w; x++) {
      visit(x);
      visit((h-1)*w+x);
    }
    for (let y = 0; y < h; y++) {
      visit(y*w);
      visit(y*w+w-1);
    }
    for (let start = 0; start < end; start++) {
      const i = queue[start];
      if (i % w) visit(i-1);
      if (i % w !== w-1) visit(i+1);
      if (i >= w) visit(i-w);
      if (i < F.length-w) visit(i+w);
    }
    return ocean;
  }

  // Evaluate the complete bounds even when the proposed position is off-frame.
  async function addIsland(surface, state, mass) {
    const { grid, owners } = surface;
    const { w, h, px } = grid;
    const [left, top, right, bottom] = mass.bbox;
    const x0 = Math.floor(left / px) - 1, y0 = Math.floor(top / px) - 1;
    const width = Math.ceil(right / px) - x0 + 2, height = Math.ceil(bottom / px) - y0 + 2;
    if (!(width > 0 && height > 0 && width <= 2*w && height <= 2*h)) conflict("Invalid island bounds", [mass.id]);
    const ctx = A9.gen.realmCtx({ ...state, edits: {} }, "surface", [mass]);
    const patch = await A9.gen.computeGrid(ctx, x0*px, y0*px, px, width, height, 7, {});
    const cells = [];
    for (let k = 0; k < patch.F.length; k++) {
      if (patch.F[k] <= 0) continue;
      const x = x0 + k % width, y = y0 + Math.floor(k / width);
      if (x <= 0 || x >= w-1 || y <= 0 || y >= h-1) conflict("The new island reaches the map edge", [mass.id]);
      const i = y*w+x;
      for (const next of [i, i-1, i+1, i-w, i+w]) {
        if (grid.F[next] > 0) conflict("The island would join established land", [mass.id, owners[grid.id[next]]]);
      }
      if (!surface.ocean[i]) conflict("The island would fill an inland basin", [mass.id]);
      if (surface.depth[i] <= 1) conflict("The island would overlap a charted island", [mass.id]);
      cells.push([i, k]);
    }
    if (!cells.length || owners.length >= 65536) conflict("The island cannot be represented at this resolution", [mass.id]);
    const index = owners.push(mass.id) - 1;
    for (const [i, k] of cells) {
      grid.F[i] = patch.F[k];
      grid.H[i] = patch.H[k];
      grid.bio[i] = patch.bio[k];
      grid.id[i] = index;
    }
  }

  function addTown(next, surface, host, spec) {
    const { grid, hyd, owners } = surface;
    const index = owners.indexOf(host);
    const land = next.definition.anchors.landmasses.find(l => l.id === host);
    if (!land || index < 0) conflict("Select the settlement's landmass first", [host, spec.id]);
    const [cx, cy] = spec.at;
    const reference = spec.snapBearing && next.settlements.find(s => s.id === spec.snapBearing.reference);
    if (spec.snapBearing && !reference) conflict("Missing reference settlement", [spec.id, spec.snapBearing.reference]);
    const existing = next.settlements.filter(s => s.realm === "surface");
    let point, best = 320 ** 2;
    for (let i = 0; i < grid.F.length; i++) {
      if (grid.F[i] <= 0 || grid.id[i] !== index) continue;
      const x = (i%grid.w+.5)*grid.px, y = (Math.floor(i/grid.w)+.5)*grid.px;
      const distance = (cx-x)**2 + (cy-y)**2;
      if (distance >= best || A9.gen.lakeAt(hyd, x, y)) continue;
      if (reference) {
        const [dx,dy] = spec.snapBearing.direction;
        if ((dx && (x-reference.x)*dx <= 0) || (dy && (y-reference.y)*dy <= 0)) continue;
      }
      if (spec.snap === "coast" && ![i-1,i+1,i-grid.w,i+grid.w].some(j => grid.F[j] <= 0)) continue;
      if (existing.some(s => (s.x-x)**2+(s.y-y)**2 < 12**2)) continue;
      point = { x, y };
      best = distance;
    }
    if (!point) conflict("No available settlement site near the proposed position", [host, spec.id]);
    (land.settlements ??= []).push(spec);
    next.settlements.push({ ...spec, entity: spec.id, realm: "surface", landmass: host, ...point });
  }

  async function apply(base, { definition, additions }, { get, put }) {
    const { islands, towns } = additionsFor(base, definition, additions);
    const next = structuredClone(base);
    const draft = next.definition;
    const surface = foundation.loadRealm(next, "surface", get);
    draft.anchors.landmasses.push(...islands);
    for (const key of additions) draft.rules.entities[key] = structuredClone(definition.rules.entities[key]);
    for (const rule of definition.rules.canonChecks || []) {
      const check = structuredClone(rule);
      if (check.type === "settlementOn") {
        check.settlements = check.settlements.filter(id => additions.includes(id));
        if (!check.settlements.length) continue;
        // Keep established checks intact even if later readings omit an old site.
        check.id = "sites-" + check.landmass + "-" + check.settlements.join("-");
      }
      const references = Object.values(check).flat();
      if (!references.some(id => additions.includes(id))) continue;
      const missing = references.filter(id => typeof id === "string" &&
        Object.hasOwn(definition.rules.entities, id) && !Object.hasOwn(draft.rules.entities, id));
      if (missing.length) conflict("Select the related features first", missing);
      const previous = draft.rules.canonChecks.find(c => c.id === check.id);
      if (previous && !equal(previous, check)) conflict("Review changes to an existing canon check", additions);
      if (!previous) draft.rules.canonChecks.push(check);
    }
    if (islands.length) {
      A9.openWorld(structuredClone(draft));
      const masses = A9.gen.landmassesFor(next.state, "surface");
      const chart = next.realms.surface;
      surface.ocean = openOcean(surface.grid);
      surface.depth = A9.gen.depthField(surface, chart.islands.map(s => ({ ...s, L: { size: s.size } })));
      for (const island of islands) {
        const mass = masses.find(l => l.id === island.id);
        if (!mass) conflict("The island has no land field", [island.id]);
        await addIsland(surface, next.state, mass);
      }
      const remaining = openOcean(surface.grid);
      if (surface.ocean.some((ocean, i) => ocean && !remaining[i] && surface.grid.F[i] <= 0)) {
        conflict("The addition would enclose open water", islands.map(island => island.id));
      }
      if (!equal(masses.map(l => l.id), surface.owners)) conflict("The proposed owner order changed");
      const ctx = A9.gen.realmCtx(next.state, "surface", masses);
      surface.hyd = A9.gen.hydrology(surface.grid, ctx);
      Object.assign(chart, foundation.freezeTerrain(surface.grid, surface.hyd, put));
      // The historical whole-surface digest remains on the parent snapshot.
      // Acceptance compares the actual protected cells with that parent.
      delete draft.rules.baseline;
    }
    for (const { host, spec } of towns) addTown(next, surface, host, spec);
    return next;
  }

  function features(manifest) {
    const records = new Map(Object.entries(manifest.definition.rules.entities).map(([key, entity]) => [key, { entity }]));
    for (const mass of manifest.definition.anchors.landmasses) {
      const record = records.get(mass.id);
      if (!record) continue;
      record.land = { ...mass };
      delete record.land.settlements;
      record.position = mass.anchor;
    }
    for (const town of manifest.settlements) {
      const record = records.get(town.id);
      if (!record) continue;
      record.site = town;
      record.position = { x: town.x, y: town.y };
    }
    return records;
  }

  function summary(record) {
    if (!record) return undefined;
    return { name: record.entity.name, type: record.entity.type, host: record.site?.landmass, ...record.position };
  }

  function diff(base, candidate, { get }) {
    const before = features(base), after = features(candidate);
    const changed = new Set(), changes = [], unchanged = {};
    for (const realm of Object.keys(base.realms)) {
      unchanged[realm] = 0;
      if (equal(base.realms[realm].grid, candidate.realms[realm].grid)) continue;
      const a = foundation.loadRealm(base, realm, get), b = foundation.loadRealm(candidate, realm, get);
      if (a.grid.w !== b.grid.w || a.grid.h !== b.grid.h) conflict("Review the change in resolution");
      for (let i = 0; i < a.grid.F.length; i++) {
        if (a.grid.F[i] === b.grid.F[i] && a.grid.H[i] === b.grid.H[i] &&
            a.grid.id[i] === b.grid.id[i] && a.grid.bio[i] === b.grid.bio[i]) continue;
        if (a.grid.F[i] > 0) changed.add(a.owners[a.grid.id[i]]);
        if (b.grid.F[i] > 0) changed.add(b.owners[b.grid.id[i]]);
      }
    }
    for (const feature of new Set([...before.keys(), ...after.keys()])) {
      const a = before.get(feature), b = after.get(feature);
      const { entryId: entry, realm } = (b || a).entity;
      if (!changed.has(feature) && equal(a, b)) {
        unchanged[realm] = (unchanged[realm] || 0) + 1;
        continue;
      }
      let action = "reshape";
      if (!a) action = "add";
      if (!b) action = "retire";
      if (a && b && !equal(a.position, b.position)) action = "move";
      changes.push({ feature, entry, realm, action, before: summary(a), after: summary(b), conflicts: [] });
    }
    return { changes, unchanged };
  }

  // Rebuild only the proposed patch. Compare all metadata and bytes, including
  // protected realms and edits, without depending on the host's hash algorithm.
  async function verifyPatch(base, candidate, allowed, get) {
    const bytes = [];
    const expected = await apply(base, { definition: candidate.definition, additions: allowed }, {
      get, put: block => bytes.push(block) - 1,
    });
    for (const layer of ["grid", "hyd"]) {
      const proposed = candidate.realms.surface[layer];
      const rebuilt = expected.realms.surface[layer];
      if (equal(rebuilt, base.realms.surface[layer])) continue;
      for (const field of Object.keys(rebuilt.fields)) {
        const tiles = rebuilt.fields[field].tiles;
        for (let i = 0; i < tiles.length; i++) {
          const key = proposed.fields[field].tiles[i];
          const original = bytes[tiles[i]], actual = get(key);
          if (original.length !== actual.length || original.some((byte, j) => byte !== actual[j])) {
            conflict("The candidate changes terrain outside the proposed patch", allowed);
          }
          tiles[i] = key;
        }
      }
    }
    if (!equal(expected, candidate)) conflict("The candidate contains unrelated changes", allowed);
  }

  async function validate(base, candidate, { get, allowed }) {
    const blockers = [], notices = [];
    const block = (code, message, features = []) => blockers.push({ code, message, features, preExisting: false });
    try {
      await verifyPatch(base, candidate, allowed, get);
    } catch (error) {
      if (error.code !== "unresolved_constraint") throw error;
      block(error.code, error.message, error.features);
      return { blockers, notices };
    }
    const original = await foundation.restore(base, { get });
    const checks = A9.validator.run(original, base.state);
    const world = await foundation.restore(candidate, { get });
    const current = A9.validator.run(world, candidate.state);
    for (const check of current) {
      if (check.ok) continue;
      const preExisting = checks.some(old => old.id === check.id && !old.ok && old.detail === check.detail);
      const features = Object.keys(candidate.definition.rules.entities).filter(id => check.id.split("-").includes(id));
      (preExisting ? notices : blockers).push({ code: check.id, features, message: check.label + " — " + check.detail, preExisting });
    }
    const old = original.surface.hyd, hyd = world.surface.hyd;
    const paths = new Set(hyd.rivers.map(foundation.canonical));
    if (old.rivers.some(path => !paths.has(foundation.canonical(path)))) block("river_changed", "An established river would change", allowed);
    if (old.lake.some((lake, i) => lake !== hyd.lake[i] && (lake || old.land[i]))) block("lake_changed", "An established lake or basin would change", allowed);
    return { blockers, notices };
  }

  Object.assign(foundation, { apply, diff, validate });
})(window.A9);
