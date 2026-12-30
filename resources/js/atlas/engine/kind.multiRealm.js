/* kind.multiRealm — a world of one to three surface realms and an optional shared medium,
 * read entirely from its definition (see worldFormat.js and docs/WORLD_ATLAS.md).
 * The kind supplies the hooks the shell asks every kind for: build, raster, regions,
 * labels, picking, search, inspector facts and the journey explainer. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const CONTINENTAL_ROLES = ["supercontinent", "continent", "seam-continent", "polar-band"];
  const SLIDER_ROLES = ["fragments", "archipelago-nation", "frontier-family"];
  const entityName = (key, fallback) => (A9.rules.entities[key] || { name: fallback }).name;
  const isSurface = (def) => A9.gen.SURFACE_ROLES.includes(def.role);
  const mediumId = () => A9.realms.mediumId();

  // the landmass or group a selection key belongs to, for editing: a marker or outpost
  // belongs to its landmass, a centre to its continent, an origin to its aerial
  function definitionOf(key) {
    const direct = A9.anchors.landmass(key);
    if (direct) {
      return direct;
    }
    return (
      A9.anchors.landmasses.find(
        (def) =>
          (def.markers || []).some((marker) => marker.entity === key) ||
          (def.outposts && def.outposts.entity === key) ||
          (def.centre && def.centre.entity === key) ||
          (def.origin && def.origin.entity === key),
      ) || null
    );
  }
  function regionOf(key) {
    const def = definitionOf(key);
    if (!def) {
      return null;
    }
    if (A9.anchors.landmass(key) === null && def.origin && def.origin.entity === key) {
      return def.origin.aerial;
    }
    return def.region || def.id;
  }
  // what the inspector may change about a region
  function tunableOf(key) {
    const def = A9.anchors.landmass(key);
    if (!def) {
      return { sliders: false };
    }
    const continental = CONTINENTAL_ROLES.includes(def.role);
    const sliders = continental || (SLIDER_ROLES.includes(def.role) && def.behaviour !== "frozen");
    return {
      promontories: continental,
      sliders: sliders,
      moisture: !!(def.params && def.params.moisture),
    };
  }

  const gridRef = (x, y) => A9.ix.gridRef(x, y);

  // ---------------- picking ----------------
  // the realms whose map a view shows: its own, or every realm in the overlap and medium views
  const shownRealms = (view) => (A9.realms.has(view) ? [view] : A9.realms.ids());

  function pickIsland(world, w, view) {
    const t = A9.sim.time;
    for (const o of world.islands) {
      if (!shownRealms(view).includes(o.realm)) {
        continue;
      }
      const p = A9.sim.islandPos(o, t);
      if (p.alpha < 0.3) {
        continue;
      }
      const wy = A9.render.unroll(o.realm, w[1]);
      if (Math.hypot(w[0] - p.x, wy - p.y) < (o.L.size || 8) * 1.25 + 3 / A9.render.view.s) {
        return {
          key: o.group,
          island: o,
          title: entityName(o.group, o.group),
          sub: islandSummary(o),
        };
      }
    }
    return null;
  }
  function islandSummary(o) {
    switch (o.behaviour) {
      case "phase":
        return "unstable phase isle";
      case "frozen":
        return "time-frozen island";
      case "alternate":
        return "alternating island";
      case "fixed":
        return "fixed island";
      case "orbit":
        return "orbiting island";
      case "drift":
        return (o.family || "island") + " · drifting";
      default:
        throw new Error("Unknown island behaviour: " + o.behaviour);
    }
  }
  function pickLandmass(world, w, realm) {
    const wy = A9.render.unroll(realm, w[1]);
    const s = A9.gen.sampleGrid(world[realm].grid, w[0], wy);
    if (!s || s.F <= 0) {
      return null;
    }
    const L = world[realm].landmasses[s.id];
    if (!L) {
      return null;
    }
    return {
      key: L.id,
      realm: realm,
      landmass: true,
      title: entityName(L.id, L.id),
      sub: A9.gen.BIOMES[s.bio][0] + (A9.gen.lakeAt(world[realm].hyd, w[0], wy) ? " · lake" : ""),
    };
  }
  function pickZone(world, w, view) {
    for (const key in world.zones || {}) {
      const info = world.zoneInfo[key];
      if (!shownRealms(view).includes(info.realm)) {
        continue;
      }
      if (A9.pointInPoly(w[0], A9.render.unroll(info.realm, w[1]), world.zones[key])) {
        return { key: info.entity, zone: key, title: entityName(info.entity, key), sub: "drift zone" };
      }
    }
    return null;
  }
  function pickNexus(w, view) {
    for (const realm of shownRealms(view)) {
      for (const z of A9.anchors.nexusZones(realm)) {
        if (Math.hypot(w[0] - z.x, A9.render.unroll(realm, w[1]) - z.y) < z.r) {
          return { key: "nexus", title: "Nexus activity zone", sub: realm };
        }
      }
    }
    return null;
  }
  function pick(w) {
    const world = A9.app.world;
    const view = A9.render.view.realm;
    const layers = A9.app.state.layers;
    const bridge = A9.anchors.bridge;
    const island = pickIsland(world, w, view);
    if (island) {
      return island;
    }
    const b = bridge && A9.sim.bridge();
    if (b && layers[bridge.layer] && A9.pointInPoly(w[0], w[1], b.pts)) {
      return { key: bridge.entity, title: bridge.title, sub: "Bridge · " + b.topo };
    }
    for (const aerial of world.aerials) {
      if (view !== aerial.realm && view !== "overlap") {
        continue;
      }
      for (const isle of aerial.isles) {
        const p = A9.sim.aerialPos(aerial, isle);
        if (Math.hypot(w[0] - p.x, w[1] - p.y) < isle.L.size * 1.3) {
          return { key: aerial.id, title: entityName(aerial.id, aerial.id), sub: "aerial" };
        }
      }
    }
    for (const realm of shownRealms(view)) {
      const land = pickLandmass(world, w, realm);
      if (land) {
        return land;
      }
    }
    const zone = pickZone(world, w, view);
    if (zone) {
      return zone;
    }
    const nexus = pickNexus(w, view);
    if (nexus) {
      return nexus;
    }
    for (const v of world.medium.vortices) {
      if (Math.hypot(w[0] - v.x, w[1] - v.y) < v.r) {
        return { key: "vortex", title: "Standing vortex", sub: "proposed" };
      }
    }
    const medium = A9.realms.medium();
    if (medium && w[0] >= 0 && w[1] >= 0 && w[0] <= W && w[1] <= H) {
      return { key: medium.id, title: medium.name, sub: "all open water" };
    }
    return null;
  }

  // ---------------- search ----------------
  const mean = (list, field) => list.reduce((sum, o) => sum + o.home[field], 0) / list.length;
  function searchIndex(world) {
    const list = [];
    const add = (key, name, realm, x, y, extra) =>
      list.push({ key, name, realm, x, y, ...(extra || {}) });
    A9.anchors.landmasses.forEach((def) => searchLandmass(world, def, add));
    world.features.settlements.forEach((place) => {
      const where = place.aerial ? { dyn: () => A9.sim.aerialPos(place.aerial, place.isle) } : {};
      add(place.entity, entityName(place.entity, place.id), place.realm, place.x, place.y, where);
      (place.landmarks || []).forEach((landmark) =>
        add(
          landmark,
          entityName(landmark, landmark) + " (" + entityName(place.entity, place.id) + ")",
          place.realm,
          place.x,
          place.y,
          { ...where, zoomRel: A9.LANDMARK_ZOOM + 0.5 },
        ),
      );
    });
    world.aerials.forEach((aerial) => {
      const isle = aerial.isles[0];
      if (isle) {
        add(aerial.id, entityName(aerial.id, aerial.id), aerial.realm, 0, 0, {
          dyn: () => A9.sim.aerialPos(aerial, isle),
        });
      }
    });
    world.features.gates.forEach((g) => add("gate", g.name, g.realm, g.x, g.y, { ref: g }));
    const medium = A9.realms.medium();
    const bridge = A9.anchors.bridge;
    if (bridge) {
      add(bridge.entity, bridge.title + " (current)", mediumId(), 0, 0, {
        dyn: () => A9.sim.bridge(),
      });
    }
    Object.entries(A9.rules.entities).forEach(([key, entity]) => searchEntity(world, key, entity, add));
    searchRoutes(world, add);
    searchEntrances(world, add);
    world.medium.vortices.forEach((v, i) =>
      add("vortex", "Standing vortex " + (i + 1), mediumId(), v.x, v.y),
    );
    searchLabelled(list);
    return list;
  }
  // An entity says where to find it when the map draws it nowhere else: `search.at` "centre" of
  // the medium, a point `[x, y]` in `search.realm`, or the `search.seat` settlement it is
  // governed from.
  function searchEntity(world, key, entity, add) {
    const spec = entity.search;
    if (!spec) {
      return;
    }
    const name = spec.name || entity.name;
    if (spec.seat) {
      const place = world.features.settlements.find((entry) => entry.id === spec.seat);
      place && add(key, name, place.realm, place.x, place.y);
      return;
    }
    if (Array.isArray(spec.at)) {
      const corrected = world.placements?.[key];
      add(key, name, spec.realm, corrected?.x ?? spec.at[0], corrected?.y ?? spec.at[1]);
      return;
    }
    const medium = A9.realms.medium();
    medium && add(key, name, medium.id, W / 2, H / 2);
  }
  // a route is found by the middle of its line
  function searchRoutes(world, add) {
    const found = new Set();
    Object.values(world.features.routes).forEach((routes) =>
      routes.forEach((route) => {
        const key = route.entity;
        const middle = route.pts[Math.floor(route.pts.length / 2)];
        if (!key || !middle || found.has(key)) {
          return;
        }
        found.add(key);
        add(key, entityName(key, route.label), route.realm, middle[0], middle[1]);
      }),
    );
  }
  function searchEntrances(world, add) {
    world.features.entrances.forEach((entrance) => {
      const end = entrance.ends[0];
      add(entrance.entity, entityName(entrance.entity, entrance.id), end.realm, end.x, end.y);
    });
  }
  // everything the map prints a rules name for is a place: whatever the specific searches missed
  // is found at its label
  function searchLabelled(list) {
    const found = new Set(list.map((item) => item.key + "|" + item.realm));
    A9.labels.all().forEach((label) => {
      const mark = label.key + "|" + label.realm;
      if (!label.key || !A9.rules.entities[label.key] || !A9.realms.has(label.realm) || found.has(mark)) {
        return;
      }
      found.add(mark);
      list.push({ key: label.key, name: entityName(label.key, label.text), realm: label.realm, x: label.x, y: label.y, dyn: label.dyn });
    });
  }
  function searchLandmass(world, def, add) {
    const aliases = (A9.rules.entities[def.id] || {}).aliases;
    const name = entityName(def.id, def.id);
    if (isSurface(def)) {
      const stat = world[def.realm].stats.byId[def.id];
      if (def.role === "seam-continent") {
        add(def.id, name + " (north edge)", def.realm, def.anchor.x, 120);
        add(def.id, name + " (south edge)", def.realm, def.anchor.x, H - 120);
      } else if (def.role === "fragments") {
        add(def.id, name, def.realm, def.anchor.x, def.anchor.y, { aliases });
      } else if (stat) {
        add(def.id, name, def.realm, stat.bx, stat.by, { aliases });
      }
      (def.markers || []).forEach((marker) => {
        const site = world.features.markers.find((m) => m.id === marker.id);
        if (site) {
          add(marker.entity, entityName(marker.entity, marker.label), def.realm, site.x, site.y);
        }
      });
      const outpost = def.outposts && world.features.outposts[0];
      if (outpost) {
        add(def.outposts.entity, entityName(def.outposts.entity, "Outposts"), def.realm, outpost.x, outpost.y);
      }
      if (def.centre) {
        add(def.centre.entity, entityName(def.centre.entity, def.centre.label), def.realm, def.anchor.x, 30);
      }
      if (def.origin) {
        const entity = def.origin.entity;
        add(entity, entityName(entity, entity) + " (historical)", def.realm, def.anchor.x, def.anchor.y);
      }
      return;
    }
    searchGroup(world, def, name, aliases, add);
  }
  function searchGroup(world, def, name, aliases, add) {
    const isles = world.islands.filter((o) => o.group === def.id);
    if (!isles.length) {
      return;
    }
    switch (def.role) {
      case "alternating-island":
        isles[0].positions.forEach((p, i) =>
          add(def.id, name + " · " + (p.label || "Position " + (i + 1)), def.realm, p.x, p.y),
        );
        break;
      case "archipelago-nation":
      case "landmark":
      case "frontier-family":
      case "phase-isles":
        add(def.id, name, def.realm, mean(isles, "x"), mean(isles, "y"), { aliases });
        break;
      default:
        break;
    }
    (def.members || [])
      .filter((member) => member.search)
      .forEach((member) => {
        const part = isles.filter((o) => o.tag === member.tag);
        if (part.length) {
          add(def.id, member.search, def.realm, mean(part, "x"), mean(part, "y"));
        }
      });
  }

  // ---------------- selection ----------------
  // how the map outlines a selection: a landmass outline, a drift zone, or nothing
  function selectionFor(hit) {
    const def = A9.anchors.landmass(hit.key);
    if (hit.landmass || (def && isSurface(def))) {
      return { kind: "landmass", realm: hit.realm || def.realm, id: hit.key };
    }
    if (hit.zone || (def && def.zone)) {
      return { kind: "zone", id: hit.zone || def.id };
    }
    return null;
  }

  // ---------------- inspector ----------------
  function biomeMix(stat) {
    return Object.entries(stat.bio)
      .sort((a, b) => b[1] - a[1])
      .slice(0, 5)
      .map(([biome, cells]) => A9.gen.BIOMES[biome][0] + " " + Math.round((cells / stat.cells) * 100) + "%");
  }
  function islandFacts(island) {
    const facts = [
      "Behaviour: " + island.behaviour + (island.family ? " · " + island.family : "") + (island.tag ? " · " + island.tag + " group (proposed split)" : ""),
    ];
    switch (island.behaviour) {
      case "orbit":
        facts.push("Follows a closed route. The path and speed illustrate the movement.");
        break;
      case "drift":
        facts.push(
          "Drifts within its zone (bounded amplitude about " + island.drift.A.toFixed(0) + " map units, illustrative)",
        );
        break;
      case "phase": {
        const last = A9.sim.lastCharted(island);
        facts.push(
          "Can phase anywhere in its open water. Last charted site shown dashed" +
            (last ? " (grid " + gridRef(last.x, last.y) + ")" : "") +
            ", so charts go stale.",
        );
        break;
      }
      case "alternate":
        facts.push("Currently at position " + (A9.sim.alternateIndex(island) + 1) + " of " + island.positions.length + ".");
        break;
      case "frozen":
      case "fixed":
        break;
      default:
        throw new Error("Unknown island behaviour: " + island.behaviour);
    }
    return facts;
  }
  function landmassFacts(world, def) {
    const R = world[def.realm];
    const stat = R.stats.byId[def.id];
    const L = R.landmasses.find((landmass) => landmass.id === def.id);
    const facts = [];
    const largest = Object.values(R.stats.byId).sort((a, b) => b.area - a.area)[0];
    if (largest && largest !== stat && stat.area) {
      const biggest = A9.anchors.inRealm(def.realm).find((d) => R.stats.byId[d.id] === largest);
      facts.push(
        "Draft size: " + ((stat.area / largest.area) * 100).toFixed(0) + "% of " +
          entityName(biggest.id, biggest.id) +
          " (relative to this draft only, not a canonical measurement)",
      );
    }
    if (CONTINENTAL_ROLES.includes(def.role) && L && L.ranges) {
      const rivers = R.hyd.rivers.filter((river) => {
        const s = A9.gen.sampleGrid(R.grid, river.pts[0][0], river.pts[0][1]);
        return s && R.landmasses[s.id] && R.landmasses[s.id].id === def.id;
      }).length;
      facts.push(
        (L.promPts ? L.promPts.length + " promontory systems · " : "") +
          L.ranges.length + " mountain belts · " + rivers + " river systems",
      );
    }
    if (CONTINENTAL_ROLES.includes(def.role) && stat && stat.bio) {
      facts.push("Biome mix: " + biomeMix(stat).join(" · "));
    }
    return facts;
  }
  // the entrances an entity is, or is a site of, as sentences for the inspector
  function entranceLinks(world, key) {
    const realmName = (realm) => (A9.rules.realms[realm] || {}).name || realm;
    const endText = (end) =>
      entityName(end.site, end.site) + ", " + realmName(end.realm) + " " + gridRef(end.x, end.y);
    const out = [];
    world.features.entrances.forEach((entrance) => {
      const name = entityName(entrance.entity, entrance.id);
      if (entrance.entity === key) {
        out.push("Joins " + entrance.ends.map(endText).join(" and "));
        return;
      }
      const here = entrance.ends.filter((end) => end.site === key);
      const there = entrance.ends.filter((end) => end.site !== key);
      here.length && out.push(name + " leads to " + (there.map(endText).join(" and ") || "the same site"));
    });
    return out;
  }
  function inspect(hit, world) {
    const def = definitionOf(hit.key);
    const entity = A9.rules.entities[hit.key] || {};
    const details = [];
    if (entity.proposedNote) {
      details.push(entity.proposedNote);
    }
    if (def && isSurface(def) && A9.anchors.landmass(hit.key)) {
      details.push(...landmassFacts(world, def));
    }
    if (hit.island) {
      details.push(...islandFacts(hit.island));
    }
    const bridge = A9.anchors.bridge;
    if (bridge && hit.key === bridge.entity && A9.sim.bridge()) {
      const b = A9.sim.bridge();
      details.push(
        "Current topography: " + b.topo + ". Manifestation key: moons in phase and solar dormancy (" +
          (b.key.split("|").slice(0, 2).join(" · ") || "none") + "). Change the sky and it moves.",
      );
    }
    if (hit.key === "nexus") {
      details.push(
        "Tears are simulated within the tracked zone at illustrative intervals; compare with the soft aurora of ordinary phasing.",
      );
    }
    if (hit.ref && hit.ref.x !== undefined) {
      details.push("Grid " + gridRef(hit.ref.x, hit.ref.y));
    }
    return {
      type: entity.type || hit.sub || "",
      entrances: entranceLinks(world, hit.key),
      details,
      region: regionOf(hit.key),
      tunable: tunableOf(regionOf(hit.key) || hit.key),
      actions: actionsFor(hit, def),
    };
  }
  // buttons the inspector offers for a selection
  function actionsFor(hit, def) {
    const actions = [];
    if (def && def.role === "alternating-island") {
      const event = (A9.world.events || []).find((e) => e.action === "alternate");
      actions.push({
        id: "alternate",
        label: event ? event.label + " now" : "Shift now",
        run: () => A9.app.shiftAlternating(),
      });
    }
    const seamOwner = A9.app.seamContinent();
    if (seamOwner && def && def.id === seamOwner.id) {
      actions.push({
        id: "roll",
        label: A9.render.view.roll ? "Show flat edges" : "Seam-centred view",
        run: () => A9.app.toggleRoll(),
      });
    }
    return actions;
  }

  // ---------------- journeys ----------------
  const portNoun = (port) => (port.noun === "port" ? "port" : port.noun);
  function journeyPlaces() {
    const world = A9.app.world;
    const spec = A9.anchors.journey;
    const from = world.features.ports
      .filter((p) => p.realm === spec.from)
      .map((p) => ({
        id: p.id,
        name: entityName(p.state, p.state) + " " + portNoun(p) + " · " + gridRef(p.x, p.y),
        x: p.x,
        y: p.y,
      }));
    const to = Object.entries(world.features.hubs)
      .filter(([, hub]) => hub && hub.realm === spec.to)
      .map(([id, hub]) => ({ id, name: entityName(id, id), x: hub.x, y: hub.y }));
    return { from, to };
  }
  const fill = (text, values) =>
    Object.entries(values).reduce((out, [key, value]) => out.replaceAll("{" + key + "}", value), text);
  function journey(fromId, toId) {
    const world = A9.app.world;
    const spec = A9.anchors.journey;
    const places = journeyPlaces();
    const a = places.from.find((p) => p.id === fromId),
      b = places.to.find((p) => p.id === toId);
    if (!a || !b) {
      return null;
    }
    const costA = world.features.cost[spec.from],
      costB = world.features.cost[spec.to];
    const leg = (cost, p, q) => {
      const route = A9.gen.astar(cost, p.x, p.y, q.x, q.y);
      return route ? route.pts : [[p.x, p.y], [q.x, q.y]];
    };
    const near = (list, p) =>
      list.slice().sort((u, v) => Math.hypot(u.x - p.x, u.y - p.y) - Math.hypot(v.x - p.x, v.y - p.y))[0];
    const out = [];
    const gate = near(world.features.gates.filter((g) => g.realm === spec.from), a);
    if (gate) {
      out.push({
        mode: "gate",
        name: "Gate",
        pts: leg(costA, a, gate).concat(leg(costB, gate, b)),
        cross: [gate.x, gate.y],
        steps: spec.gate.steps.map((step) => fill(step, { gate: gate.name })),
        rule: spec.gate.rule,
      });
    }
    const bridge = A9.sim.bridge();
    if (bridge) {
      out.push({
        mode: "bridge",
        name: "Bridge (" + A9.anchors.bridge.title + ")",
        pts: leg(costA, a, bridge).concat(leg(costB, bridge, b)),
        cross: [bridge.x, bridge.y],
        steps: spec.bridge.steps.map((step) => fill(step, { topo: bridge.topo })),
        rule: spec.bridge.rule,
      });
    }
    const zone = near(A9.anchors.nexusZones(spec.from), a);
    if (zone) {
      out.push({
        mode: "nexus",
        name: "Nexus",
        pts: leg(costA, a, zone).concat(leg(costB, zone, b)),
        cross: [zone.x, zone.y],
        steps: spec.nexus.steps,
        rule: spec.nexus.rule,
      });
    }
    const edgeX = a.x > W / 2 ? W - 4 : 4;
    out.push({
      mode: "barrier",
      name: "Barrier (long way around)",
      pts: leg(costA, a, { x: edgeX, y: a.y }),
      pts2: leg(costB, { x: W - edgeX, y: b.y }, b),
      steps: spec.barrier.steps,
      rule: spec.barrier.rule,
    });
    return out;
  }

  A9.kinds["multi-realm"] = {
    simulates: true,
    regions: () =>
      A9.anchors.landmasses
        .filter((def) => !def.region)
        .map((def) => def.id)
        .concat(mediumId() ? [mediumId()] : []),
    realmOfRegion(region) {
      const def = A9.anchors.landmass(region);
      return def ? def.realm : "both";
    },
    buildWorld: (state, onProgress, cancelled) => A9.foundation?.attached()
      ? A9.foundation.openAttached()
      : A9.gen.buildWorld(state, onProgress, cancelled),
    rebuildRealm: (state, world, realm, onProgress, cancelled) =>
      world.frozen ? A9.foundation.openAttached() : A9.gen.rebuildRealm(state, world, realm, onProgress, cancelled),
    labels: (world, api) => A9.worldLabels(world, api),
    overlay: (world) => A9.render.buildWorldOverlay(world),
    pick,
    searchIndex,
    selectionFor,
    inspect,
    journeyPlaces,
    journey,
    vectorCoastlines(world, view) {
      const realm = A9.realms.has(view.realm) ? view.realm : A9.realms.first();
      return {
        realm,
        paths: world[realm].landmasses.map(({ id }) => ({
          id,
          outline: A9.render.outlineLandmass(world, realm, id, view.roll),
        })),
      };
    },
    // rasters for a build; a realm the build did not touch keeps its previous raster
    async rasterize(world, previousRasters, scope, isStale) {
      const rasters = {};
      for (const realm of A9.realms.ids()) {
        const keep = scope !== "all" && scope !== realm && previousRasters[realm];
        rasters[realm] = keep ? previousRasters[realm] : await A9.raster.renderRealm(world, realm);
        if (isStale()) {
          return null;
        }
      }
      rasters.medium = await A9.raster.renderMedium(world);
      return isStale() ? null : rasters;
    },
    // keep sprites of islands whose shape did not change (same landmass seed)
    async carryOver(previousWorld, world) {
      if (previousWorld && previousWorld.islands) {
        world.islands.forEach((island) => {
          const previousIsland = previousWorld.islands.find((candidate) => candidate.id === island.id);
          if (previousIsland && previousIsland.sprite && previousIsland.L.nseedKey === island.L.nseedKey) {
            island.sprite = previousIsland.sprite;
          }
        });
      }
      await A9.raster.renderAerials(world);
    },
    // island sprites finish in the background so the first map appears quickly
    afterDisplay: (world, onProgress, isStale) => A9.raster.renderIslands(world, onProgress, isStale),
    backgroundLabel: "shaping islands",
  };
})((window.A9 = window.A9 || {}));
