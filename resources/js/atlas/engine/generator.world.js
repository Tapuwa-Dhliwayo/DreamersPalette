import { chartPassages } from "./seaPassages.js";

/* generator.world — orchestrates a full world build from state:
 * each realm's fields → island & aerial isles → hydrology → the shared medium's
 * features → proposed infrastructure (ports, gates, outposts, markers) → sea lanes.
 * All randomness flows from state.seed + per-region counters. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const generator = A9.gen;
  const BIOME = generator.BIO;
  // canon cores that paint/erase cannot remove: landmasses may list `core` points
  function protectedCores(realm, lms) {
    const cores = [];
    lms.forEach((L, idx) => {
      const def = A9.anchors.landmass(L.id);
      ((def && def.core) || []).forEach((core) => {
        let [x, y] = core.at;
        // shards surround open water: guard the fragment nearest the point instead
        if (L.frags && L.frags.length) {
          const nearest = L.frags
            .slice()
            .sort((p, q) => Math.hypot(p.c[0] - x, p.c[1] - y) - Math.hypot(q.c[0] - x, q.c[1] - y))[0];
          [x, y] = nearest.c;
        }
        cores.push([L.id, x, y, core.r, idx]);
      });
    });
    return cores;
  }
  generator.realmCtx = function (state, realm, lms) {
    return {
      realm: realm,
      landmasses: lms,
      seed: state.seed,
      edits: generator.EditGrid.fromStrokes(state.edits && state.edits[realm]),
      cores: protectedCores(realm, lms),
      fallbackIndex: Math.max(
        0,
        lms.findIndex((L) => (A9.anchors.landmass(L.id) || {}).fallback),
      ),
      wrapY: A9.realms.isWrapped(realm),
      riverThreshold: ((A9.realms.get(realm) || {}).riverThreshold || 150) * generator.cellScale() ** 2,
      noRivers: Object.fromEntries(
        lms.filter((L) => (A9.anchors.landmass(L.id) || {}).rivers === false).map((L) => [L.id, 1]),
      ),
    };
  };
  // A host may evaluate realm grids elsewhere: gridComputer(state, realm, size, onProgress)
  // must resolve to exactly what computeGrid returns (the browser uses a worker pool). If it
  // fails, the grid is evaluated here instead.
  generator.gridComputer = null;
  // The landmasses of a realm. A realm id is unique across world kinds.
  generator.landmassesFor = function (state, realm) {
    if (A9.realms.has(realm)) {
      return generator.buildSurface(state, realm);
    }
    if (realm === "surface") {
      return generator.planet.landmasses(state);
    }
    throw new Error("No landmasses for realm " + realm);
  };
  // The last generated grid of each realm, before terrain edits. Terrain strokes leave the
  // field alone, so a build that differs from the previous one only in terrain strokes reuses
  // the generated grid instead of evaluating it again. Nothing writes to a grid once it is
  // built (applyTerrainEdits returns a new one), so it is shared rather than copied.
  const gridCache = {};
  generator.clearGridCache = function () {
    for (const realm of Object.keys(gridCache)) {
      delete gridCache[realm];
    }
  };
  function fieldKey(state, realm) {
    const isTerrain = (s) => generator.TERRAIN_MODES.indexOf(s.mode) >= 0;
    return JSON.stringify([
      realm,
      state.seed,
      state.gen,
      state.params,
      state.anchorsOverride,
      ((state.edits && state.edits[realm]) || []).filter((s) => !isTerrain(s)),
    ]);
  }
  generator.buildRealm = async function (state, realm, onProgress, cancelled) {
    const lms = generator.landmassesFor(state, realm);
    const ctx = generator.realmCtx(state, realm, lms);
    const px = 1 / generator.RES;
    const w = Math.round(W * generator.RES),
      h = Math.round(H * generator.RES);
    const reportProgress = (f) => onProgress && onProgress(realm, f);
    const key = fieldKey(state, realm);
    const cached = gridCache[realm];
    const reuse = !!cached && cached.key === key && cached.world === A9.world;
    let grid = reuse ? cached.grid : null;
    if (!grid && generator.gridComputer) {
      try {
        grid = await generator.gridComputer(
          state,
          realm,
          { px, w, h, oct: 7 },
          reportProgress,
          cancelled,
        );
      } catch (e) {
        if (!cancelled?.()) {
          console.warn("Grid workers failed; evaluating on the main thread.", e);
        }
      }
    }
    if (cancelled?.()) {
      return null;
    }
    if (!grid) {
      grid = await generator.computeGrid(ctx, 0, 0, px, w, h, 7, {
        onProgress: reportProgress,
        cancelled,
      });
    }
    if (!grid || cancelled?.()) {
      return null;
    }
    if (!reuse) {
      gridCache[realm] = { key, world: A9.world, grid };
    }
    grid = generator.applyTerrainEdits(grid, ctx, state.edits && state.edits[realm]);
    const hyd = generator.hydrology(grid, ctx);
    const territory = A9.rules.topology || realm === "surface"
      ? A9.geography.allocate(grid, lms, hyd, realm)
      : null;
    if (territory) {
      grid = generator.applyTerrainEdits(grid, ctx, state.edits?.[realm]?.filter(s => s.mode === "biome"));
    }
    const stats = generator.stats(grid, ctx);
    return { realm: realm, ctx: ctx, landmasses: lms, grid: grid, hyd: hyd, stats: stats, territory };
  };

  // land mask → distance (px) for water depth; islands of the realm count at their home positions
  generator.depthField = function (R, islands) {
    const g = R.grid;
    const mask = new Uint8Array(g.w * g.h);
    for (let k = 0; k < mask.length; k++) {
      mask[k] = g.F[k] > 0 ? 1 : 0;
    }
    if (islands) {
      islands.forEach((o) => {
        const r = (o.L.size || 10) * 1.05 + (o.drift ? o.drift.A : 0) * 0.5;
        const ci = o.home.x / g.px,
          cj = o.home.y / g.px,
          rr = r / g.px;
        for (let j = Math.floor(cj - rr); j <= Math.ceil(cj + rr); j++) {
          for (let i = Math.floor(ci - rr); i <= Math.ceil(ci + rr); i++) {
            if (i < 0 || j < 0 || i >= g.w || j >= g.h) {
              continue;
            }
            if (Math.hypot(i - ci, j - cj) <= rr) {
              mask[j * g.w + i] = 1;
            }
          }
        }
      });
    }
    return generator.edt(mask, g.w, g.h);
  };
  function landmassIndex(R, id) {
    return R.landmasses.findIndex((L) => L.id === id);
  }
  function riverMouths(R, id) {
    const idx = landmassIndex(R, id);
    const out = [];
    R.hyd.rivers.forEach((r) => {
      const p = r.pts[r.pts.length - 1];
      const s = generator.sampleGrid(R.grid, p[0], p[1]);
      const prev = r.pts[Math.max(0, r.pts.length - 6)];
      const sp = generator.sampleGrid(R.grid, prev[0], prev[1]);
      if (!s || s.F > 0 || !sp || sp.id !== idx) {
        return;
      }
      out.push({ x: p[0], y: p[1], flow: r.flow[r.flow.length - 1] });
    });
    return out.sort((a, b) => b.flow - a.flow);
  }
  function spacedLocations(cands, n, minD, pre) {
    const out = (pre || []).slice();
    for (const c of cands) {
      if (out.length >= n) {
        break;
      }
      if (out.every((o) => Math.hypot(o.x - c.x, o.y - c.y) > minD)) {
        out.push(c);
      }
    }
    return out;
  }
  function coastRing(R, id, cx, cy, rad, n) {
    const idx = landmassIndex(R, id);
    const out = [];
    for (let i = 0; i < n; i++) {
      const t = (i / n) * Math.PI * 2;
      const c = generator.nearestCoast(
        R.grid,
        cx + Math.cos(t) * rad,
        cy + Math.sin(t) * rad,
        idx,
        rad * 1.2,
      );
      if (c) {
        out.push(c);
      }
    }
    return out;
  }
  const biomeIds = (names) => names.map((name) => generator.biomeId(name));

  // ---------- proposed infrastructure ----------
  // Ports of one landmass, from its `ports` rules. A rule says where a port goes (`where`):
  //   coast        river mouths first, then sheltered coast, `count` of them `spacing` apart;
  //                `side: "north"` keeps those north of the anchor
  //   basin-south  the coast south of the landmass's shielded basin
  //   anchor       the coast nearest the anchor (plus an optional dx, dy), within `radius`
  function portsOf(R, def, L) {
    const S = R.stats.byId[def.id];
    const a = A9.anchors.landmass(def.id).anchor;
    const idx = landmassIndex(R, def.id);
    const made = [];
    (def.ports || []).forEach((rule) => {
      const base = {
        state: def.id,
        realm: def.realm,
        label: rule.label || null,
        noun: rule.noun || "port",
      };
      const flags = rule.flags || {};
      switch (rule.where || "coast") {
        case "coast": {
          const keep = rule.side === "north" ? (p) => p.y < a.y - 20 : () => true;
          const candidates = riverMouths(R, def.id)
            .filter(keep)
            .concat(
              coastRing(R, def.id, S.cx, S.cy, Math.max(a.rx || 60, a.ry || 60) * 1.1, 16).filter(
                keep,
              ),
            );
          spacedLocations(candidates, rule.count, rule.spacing).forEach((p, i) =>
            made.push({ ...base, ...flags, id: rule.id + "-" + i, x: p.x, y: p.y, rule: rule.id }),
          );
          break;
        }
        case "basin-south": {
          const site = generator.nearestCoast(
            R.grid,
            L.heart.x,
            L.heart.y + L.heart.r * 1.6,
            idx,
            rule.radius,
          );
          if (site) {
            made.push({ ...base, ...flags, id: rule.id, x: site.x, y: site.y, rule: rule.id });
          }
          break;
        }
        case "anchor": {
          const site = generator.nearestCoast(
            R.grid,
            a.x + (rule.dx || 0),
            a.y + (rule.dy || 0),
            idx,
            rule.radius,
          );
          if (site) {
            made.push({ ...base, ...flags, id: rule.id, x: site.x, y: site.y, rule: rule.id });
          }
          break;
        }
        default:
          throw new Error("Unknown port placement: " + rule.where);
      }
    });
    return made;
  }

  // A line of `count` markers along a landmass's north approaches, down to its divide.
  function outpostsOf(R, def, L) {
    const spec = def.outposts;
    if (spec.edge !== "north") {
      throw new Error("Unknown outpost edge: " + spec.edge);
    }
    const S = R.stats.byId[def.id];
    const idx = landmassIndex(R, def.id);
    const x0 = S.minX + 18,
      x1 = S.maxX - 18;
    const candidates = [];
    for (let i = 0; i < 60; i++) {
      const x = x0 + (x1 - x0) * (i / 59);
      // the first land from the north, then a step inland to sit on the approach
      for (let y = S.minY; y < L.divideY; y += 2) {
        const p = generator.sampleGrid(R.grid, x, y);
        if (p && p.F > 14 && p.id === idx) {
          candidates.push({ x: x, y: y + 10 + 18 * Math.sin(i * 1.7) });
          break;
        }
      }
    }
    const out = [];
    for (let k = 0; k < spec.count && candidates.length; k++) {
      const c = candidates[Math.round((k / (spec.count - 1)) * (candidates.length - 1))];
      const p = generator.sampleGrid(R.grid, c.x, c.y);
      out.push({ id: spec.id + "-" + (k + 1), x: c.x, y: p && p.F > 0 ? c.y : c.y - 8, n: k + 1 });
    }
    return out;
  }

  // Single markers on a landmass, from `markers`: a glyph and name at a place (`at`).
  function markersOf(R, def, L) {
    const out = [];
    (def.markers || []).forEach((marker) => {
      let site;
      switch (marker.at.type) {
        case "basin":
          site = { x: L.heart.x + (marker.at.dx || 0), y: L.heart.y + (marker.at.dy || 0) };
          break;
        case "biome-peak": {
          const peak = generator.biomePeak(
            R.grid,
            R.ctx,
            def.id,
            biomeIds(marker.at.biomes),
            marker.at.radius,
          );
          site = peak && { x: peak.x + (marker.at.dx || 0), y: peak.y + (marker.at.dy || 0) };
          break;
        }
        default:
          throw new Error("Unknown marker placement: " + marker.at.type);
      }
      if (site) {
        out.push({ ...marker, realm: def.realm, landmass: def.id, x: site.x, y: site.y });
      }
    });
    return out;
  }

  // A route end: a port by id, by rule and rank or index, a group's hub, or a Nexus zone.
  function routeEnd(ref, f) {
    switch (ref.type) {
      case "port": {
        if (ref.id) {
          return f.ports.find((p) => p.id === ref.id);
        }
        const ports = f.ports.filter((p) => p.rule === ref.rule);
        if (ref.rank) {
          const sign = ref.rank.dir === "desc" ? -1 : 1;
          return ports.slice().sort((a, b) => sign * (a[ref.rank.by] - b[ref.rank.by]))[
            ref.rank.n
          ];
        }
        return ports.at(ref.index);
      }
      case "hub":
        return f.hubs[ref.group];
      case "nexus":
        return f.nexus[ref.realm][ref.index];
      default:
        throw new Error("Unknown route end: " + ref.type);
    }
  }

  // Where a settlement stands: at a point, on an island of a group, or riding an aerial isle.
  // Land settlements are pulled onto their landmass (`snap: "land"`) or to its coast
  // (`snap: "coast"`) when the coordinates fall in water, so a regenerated coast never
  // strands them; a settlement on an island group or aerial isle is not moved.
  function settlementSite(world, def, spec) {
    const at = spec.at;
    if (Array.isArray(at)) {
      return settlementSnap(world, def, spec, { x: at[0], y: at[1] });
    }
    if (at.aerial) {
      const aerial = world.aerials.find((entry) => entry.id === at.aerial);
      const isle = aerial && aerial.isles[at.isle || 0];
      return isle && { aerial, isle, ...A9.sim.aerialPos(aerial, isle) };
    }
    const islands = world.islands.filter((o) => o.group === at.group);
    const harbour = islands.find((island) => island.harbour === spec.id);
    if (harbour) {
      const across = islands.find((island) => island !== harbour && island.harbour);
      return harbourShore(harbour, across);
    }
    if (at.bearing) {
      const [dx, dy] = at.bearing;
      const projection = (island) => island.home.x * dx + island.home.y * dy;
      islands.sort((a, b) => projection(b) - projection(a));
    }
    const island = islands[at.index || 0];
    return island && settlementSnap(world, def, spec, { x: island.home.x + (at.dx || 0), y: island.home.y + (at.dy || 0) });
  }
  function harbourShore(island, across) {
    if (!across) return island.home;
    const dx = across.home.x - island.home.x;
    const dy = across.home.y - island.home.y;
    const distance = Math.hypot(dx, dy);
    if (!distance) return island.home;
    let shore = island.home;
    for (let reach = 1; reach < island.L.size * 2; reach++) {
      const x = dx * reach / distance;
      const y = dy * reach / distance;
      if (island.L.F(x, y, 5) <= 0) break;
      shore = { x: island.home.x + x, y: island.home.y + y };
    }
    return shore;
  }
  function settlementSnap(world, def, spec, site) {
    const surface = generator.SURFACE_ROLES.includes(def.role);
    const snap = spec.snap || (surface && Array.isArray(spec.at) ? "land" : "none");
    if (snap === "none") {
      return site;
    }
    if (!surface) {
      throw new Error("Settlement " + spec.id + " can only snap to a landmass that draws land");
    }
    const R = world[def.realm];
    const index = landmassIndex(R, def.id);
    switch (snap) {
      case "land": {
        const here = generator.sampleGrid(R.grid, site.x, site.y);
        if (here && here.F > 0 && here.id === index) {
          return site;
        }
        return generator.nearestCoast(R.grid, site.x, site.y, index, 320) || site;
      }
      case "coast":
        return generator.nearestCoast(R.grid, site.x, site.y, index, 320) || site;
      default:
        throw new Error("Unknown settlement snap: " + snap);
    }
  }
  function settlementsOf(world, def) {
    return (def.settlements || [])
      .map((spec) => {
        const manual = Array.isArray(spec.at) && world.placements?.[spec.entity || spec.id];
        const site = manual ? settlementSnap(world, def, spec, manual) : settlementSite(world, def, spec);
        return site && { ...spec, entity: spec.entity || spec.id, realm: def.realm, landmass: def.id, ...site };
      })
      .filter(Boolean);
  }

  generator.drySiteFilter = function (chart, site, realm) {
    const host = landmassIndex(chart, site.landmass);
    const { grid, hyd, territory } = chart;
    const entry = A9.rules.entities[site.entity].entryId;
    const claims = (territory?.footprints || []).filter(region => region.host === site.landmass &&
      A9.rules.topology.facts.some(fact => fact.type === "inside" && fact.subject === entry &&
        fact.object === A9.rules.entities[region.id]?.entryId && A9.geography.appliesTo(fact, realm)));
    return (x, y) => {
      const cell = generator.sampleGrid(grid, x, y);
      if (!cell || cell.F <= 0 || cell.id !== host || generator.lakeCover(hyd, x, y) > 0.5) return false;
      if (claims.length !== 1) return true;
      const i = Math.floor((x - grid.x0) / grid.px) + grid.w * Math.floor((y - grid.y0) / grid.px);
      return territory.footprints[territory.owner[i] - 1] === claims[0];
    };
  };

  function nearestTranslation(step, accepts, limit = 320) {
    // Keep the same search radius as the ordinary coast snap.
    const reach = Math.floor(limit / step) * step;
    let best = limit ** 2, point;
    for (let y = -reach; y <= reach; y += step) {
      if (y * y >= best) continue;
      for (let x = -reach; x <= reach; x += step) {
        const distance = x * x + y * y;
        if (distance >= best || !accepts(x, y)) continue;
        best = distance;
        point = { x, y };
      }
    }
    return point;
  }

  // Translate a measured pair together. Two independent coast snaps can change
  // both the physical distance and the bearing solved before terrain generation.
  function placeMeasuredSites(world, settlements) {
    const fixed = new Set();
    for (const { realm, start, end, fact, rate } of A9.geography.measurements(settlements)) {
      const movable = site => site.snap === "land" && Array.isArray(site.at) &&
        !world.placements?.[site.entity] && !fixed.has(site);
      if (!movable(start) || !movable(end)) continue;
      const chart = world[realm.id];
      const dx = end.at[0] - start.at[0], dy = end.at[1] - start.at[1];
      const length = Math.hypot(dx, dy);
      if (!length) continue;
      const ratio = fact.number / (rate * length);
      const validStart = generator.drySiteFilter(chart, start, realm);
      const validEnd = generator.drySiteFilter(chart, end, realm);
      const [sx, sy] = start.at;
      const ex = sx + dx * ratio, ey = sy + dy * ratio;
      const offset = nearestTranslation(chart.grid.px, (x, y) =>
        validStart(sx + x, sy + y) && validEnd(ex + x, ey + y));
      if (!offset) continue;
      Object.assign(start, { x: sx + offset.x, y: sy + offset.y });
      Object.assign(end, { x: ex + offset.x, y: ey + offset.y });
      fixed.add(start);
      fixed.add(end);
    }
  }

  // A host shift can leave a town on the wrong side of a neighbouring
  // region. Search nearby valid cells for a point meeting all local bearings.
  function refineLocalSites(world, settlements) {
    const towns = new Map(settlements.map(site => [site.entity, site]));
    const constraints = new Map();
    for (const check of A9.rules.canonChecks || []) {
      if (check.type !== "projection" || !check.of || !check.signs || check.second) continue;
      const site = towns.get(check.subject);
      if (!site || !Array.isArray(site.at) || !["coast", "land"].includes(site.snap) ||
        world.placements[site.entity] || site.snapBearing) continue;
      const reference = towns.get(check.of) || world.placements[check.of] || A9.rules.entities[check.of]?.position;
      if (!reference || A9.anchors.landmass(check.of)) continue;
      if (!constraints.has(site)) constraints.set(site, []);
      constraints.get(site).push({ reference, signs: check.signs, key: check.of });
    }
    for (const [site, rules] of constraints) {
      const realm = A9.realms.get(site.realm);
      if (realm.scale) continue;
      const chart = world[site.realm];
      const fits = (x, y) => rules.every(({ reference, signs: [dx, dy] }) =>
        dx || dy ? (!dx || dx * (x - reference.x) > 0) && (!dy || dy * (y - reference.y) > 0)
          : Math.hypot(x - reference.x, y - reference.y) < 0.12 * A9.H);
      if (fits(site.x, site.y)) continue;
      const dry = generator.drySiteFilter(chart, site, realm);
      const acceptable = (x, y) => fits(x, y) && dry(x, y) &&
        !settlements.some(other => other !== site && other.realm === site.realm && Math.hypot(x - other.x, y - other.y) < 10);
      const coast = site.snap === "coast" || chart.landmasses.some(mass =>
        mass.inlandSeas?.some(sea => rules.some(rule => rule.key === sea.id)));
      if (coast) {
        const target = generator.nearestCoast(chart.grid, site.x, site.y, landmassIndex(chart, site.landmass), 120, acceptable);
        if (target) Object.assign(site, target);
        continue;
      }
      const delta = nearestTranslation(chart.grid.px, (x, y) => acceptable(site.x + x, site.y + y), 80);
      if (delta) {
        site.x += delta.x;
        site.y += delta.y;
      }
    }
  }

  function respectSettlementBearings(world, settlements) {
    const byId = new Map(settlements.map((site) => [site.id, site]));
    for (const site of settlements) {
      if (world.placements?.[site.entity] || !site.snapBearing) continue;
      const reference = byId.get(site.snapBearing.reference);
      if (!reference) continue;
      const [dx, dy] = site.snapBearing.direction;
      const inDirection = (x, y) =>
        (dx === 0 || (x - reference.x) * dx > 0) && (dy === 0 || (y - reference.y) * dy > 0);
      if (inDirection(site.x, site.y)) continue;
      const realm = world[site.realm];
      const index = landmassIndex(realm, site.landmass);
      if (index < 0) continue;
      const coast = generator.nearestCoast(realm.grid, site.at[0], site.at[1], index, 320, inDirection);
      if (coast) Object.assign(site, coast);
    }
  }

  // An entrance joins sites in different realms; each end is drawn in its own realm. An end is
  // a settlement (`settlement`) or a point/island of a landmass (`landmass`, `at`, `snap`), and
  // names the rules entity it belongs to (`site`) so that site's inspector can list the entrance.
  function entranceEnd(world, f, end) {
    if (end.settlement) {
      const place = f.settlements.find((entry) => entry.id === end.settlement);
      if (!place) {
        throw new Error("An entrance names a settlement that is not placed: " + end.settlement);
      }
      return { realm: place.realm, x: place.x, y: place.y, site: end.site || place.entity };
    }
    const def = A9.anchors.landmass(end.landmass);
    if (!def) {
      throw new Error("An entrance names an unknown landmass: " + end.landmass);
    }
    const site = settlementSite(world, def, { id: end.landmass, at: end.at, snap: end.snap });
    if (!site) {
      throw new Error("An entrance end could not be placed on " + end.landmass);
    }
    return { realm: def.realm, x: site.x, y: site.y, site: end.site || end.landmass };
  }

  generator.features = function (state, world) {
    const f = {
      settlements: [],
      entrances: [],
      ports: [],
      gates: [],
      outposts: [],
      markers: [],
      volcanoes: [],
      routes: { trade: [], military: [], pirate: [] },
      hubs: {},
      nexus: {},
      cost: {},
    };
    const realmIds = A9.realms.ids();
    A9.anchors.landmasses.forEach((def) => {
      if (!generator.SURFACE_ROLES.includes(def.role)) {
        return;
      }
      const R = world[def.realm];
      const L = R.landmasses[landmassIndex(R, def.id)];
      f.ports.push(...portsOf(R, def, L));
      if (def.outposts) {
        f.outposts.push(...outpostsOf(R, def, L).map((o) => ({ ...o, spec: def.outposts, realm: def.realm })));
      }
      f.markers.push(...markersOf(R, def, L));
      (L.volcanoes || []).forEach((v, i) =>
        f.volcanoes.push({
          id: def.id + "-volcano-" + i,
          landmass: def.id,
          realm: def.realm,
          x: v.x,
          y: v.y,
          active: v.active,
          caldera: v.caldera,
        }),
      );
    });

    if (world.establishedSettlements) {
      f.settlements = structuredClone(world.establishedSettlements);
    } else {
      A9.anchors.landmasses.forEach((def) => f.settlements.push(...settlementsOf(world, def)));
      if (A9.rules.topology) placeMeasuredSites(world, f.settlements);
      respectSettlementBearings(world, f.settlements);
      if (A9.rules.topology) refineLocalSites(world, f.settlements);
    }

    f.entrances = (A9.anchors.entrances || []).map((spec) => ({
      id: spec.id,
      entity: spec.entity || spec.id,
      ends: spec.ends.map((end) => entranceEnd(world, f, end)),
    }));

    // gates: proposed sites, snapped to a landmass's coast or pulled toward an island group
    (A9.anchors.gates || []).forEach((g) => {
      let site;
      switch (g.snap.type) {
        case "coast": {
          const R = world[g.realm];
          site = generator.nearestCoast(R.grid, g.near[0], g.near[1], landmassIndex(R, g.snap.landmass), 260);
          break;
        }
        case "group": {
          const island = world.islands.find((o) => o.group === g.snap.group);
          site = island && {
            x: island.home.x + (g.near[0] - island.home.x) * 0.35,
            y: island.home.y + (g.near[1] - island.home.y) * 0.35,
          };
          break;
        }
        default:
          throw new Error("Unknown gate snap: " + g.snap.type);
      }
      site = site || { x: g.near[0], y: g.near[1] };
      f.gates.push({ id: g.id, name: g.name, state: g.snap.landmass || g.snap.group, realm: g.realm, x: site.x, y: site.y });
    });

    // hubs: where a group's trade arrives, just off its largest island
    A9.anchors.landmasses
      .filter((def) => def.hub)
      .forEach((def) => {
        const island = world.islands.find((o) => o.group === def.id);
        f.hubs[def.id] = island
          ? {
              id: def.id,
              realm: def.realm,
              x: island.home.x + (island.L.size || 10) * 1.6,
              y: island.home.y + (island.L.size || 10) * 1.2,
            }
          : null;
      });
    realmIds.forEach((realm) => {
      f.nexus[realm] = A9.anchors
        .nexusZones(realm)
        .map((z, i) => ({ id: "nexus-" + realm + "-" + i, x: z.x, y: z.y }));
    });

    // sea lanes: A* over each realm's open water between proposed ports and hubs
    realmIds.forEach((realm) => {
      const R = world[realm];
      f.cost[realm] = generator.costGrid(
        world.depth[realm],
        R.grid.w,
        R.grid.h,
        R.grid.px,
        null,
        world.medium.vortices,
      );
    });
    (A9.anchors.routes || []).forEach((route) => {
      const a = routeEnd(route.from, f),
        b = routeEnd(route.to, f);
      if (!a || !b) {
        return;
      }
      const lane = generator.astar(f.cost[route.realm], a.x, a.y, b.x, b.y);
      if (lane) {
        f.routes[route.kind].push({
          realm: route.realm,
          pts: lane.pts,
          label: route.label,
          entity: route.entity,
          wraps: lane.wraps,
          from: a.id,
          to: b.id,
        });
      }
    });
    return f;
  };

  // ---------- full build ----------
  // depth fields of every realm; islands of a realm count in its own water depth
  function depthFields(world) {
    world.depth = {};
    world.depthRender = {};
    A9.realms.ids().forEach((realm) => {
      const here = world.islands.filter((o) => o.realm === realm);
      world.depth[realm] = generator.depthField(world[realm], here);
      // islands carry their own shelves, so the raster reads the field without them
      world.depthRender[realm] = here.length ? generator.depthField(world[realm]) : world.depth[realm];
    });
  }
  function mediumAndFeatures(state, world) {
    const ids = A9.realms.ids();
    const g = world[ids[0]].grid;
    // A shared water mask would place vortices using land from unrelated spaces.
    world.medium = A9.rules.topology ? { vortices: [], currents: [], basins: [] } : generator.medium(
      state,
      ids.map((realm) => world.depth[realm]),
      g.w,
      g.h,
      g.px,
      A9.realms.mediumId(),
    );
    // A correction belongs to one projection of a place. Never mutate the accepted definition.
    world.placements = structuredClone(state.placements || {});
    world.chartAreas = Object.fromEntries(A9.realms.list().map(({ id, chartAreas }) => [
      id, chartAreas?.map(area => ({ ...area, ...world.placements[area.id] })),
    ]));
    world.features = generator.features(state, world);
    if (A9.rules.topology) {
      // Local landmarks follow the town after its shoreline or distance snap.
      const towns = new Map(world.features.settlements.map(town => [town.id, town]));
      for (const [id, { localSite }] of Object.entries(A9.rules.entities)) {
        if (!localSite || world.placements[id]) continue;
        const { host, bearing: [dx, dy] } = localSite;
        const town = towns.get(host) || world.placements[host] || A9.rules.entities[host]?.position;
        if (town) world.placements[id] = { x: town.x + dx * 4, y: town.y + dy * 4 };
      }
      world.passages = chartPassages(A9, world);
    }
    if (A9.rules.geography) A9.geography.placeFeatures(world);
  }

  generator.finishWorld = function (state, world) {
    depthFields(world);
    mediumAndFeatures(state, world);
  };

  generator.buildWorld = async function (state, onProgress, cancelled) {
    const t0 = performance.now();
    const world = { seed: state.seed, built: Date.now() };
    const ids = A9.realms.ids();
    let built;
    if (generator.gridComputer) {
      // every realm's grid is evaluated in parallel off the main thread
      built = await Promise.all(ids.map((realm) => generator.buildRealm(state, realm, onProgress, cancelled)));
    } else {
      built = [];
      for (const realm of ids) {
        const R = await generator.buildRealm(state, realm, onProgress, cancelled);
        if (!R || cancelled?.()) {
          return null;
        }
        built.push(R);
      }
    }
    if (built.some((R) => !R) || cancelled?.()) {
      return null;
    }
    ids.forEach((realm, i) => {
      world[realm] = built[i];
    });
    world.islands = generator.buildIslands(state);
    world.aerials = generator.buildAerials(state);
    onProgress && onProgress("sprites", 0);
    generator.finishWorld(state, world);
    world.timing = performance.now() - t0;
    return world;
  };

  // Recompute one realm (after paint/erase or a region regen) into a new world object.
  // The displayed world is never modified: a superseded build that finishes late must not
  // overwrite geography a newer build has already published. The unchanged realm's data is
  // shared with the previous world, not copied.
  generator.rebuildRealm = async function (state, previousWorld, realm, onProgress, cancelled) {
    const world = Object.assign({}, previousWorld, { built: Date.now() });
    world[realm] = await generator.buildRealm(state, realm, onProgress, cancelled);
    if (!world[realm] || cancelled?.()) {
      return null;
    }
    world.islands = generator.buildIslands(state);
    world.aerials = generator.buildAerials(state);
    depthFields(world);
    mediumAndFeatures(state, world);
    return world;
  };
})((window.A9 = window.A9 || {}));
