/* labels.world — the captions and symbols of a multi-realm world, read from its anchors.
 * A landmass lists its `labels` (text, class, size, priority and an `at` placement) and
 * the features the generator proposed for it (gates, ports, outposts, markers, volcanoes)
 * become symbols. Nothing here names a world: the placements are a closed vocabulary.
 *
 * `at` placements: edge, centroid, upper, centre, anchor, anchor-x, point, zone, island,
 * positions, aerial, islands-north, islands-south, biome-peak, relief. A label whose
 * place does not exist in this build (no such biome, no such relief) is left out. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const clampAngle = (stat, limit) => A9.clamp(stat.angle || 0, -limit, limit);

  // "continent tone" -> "lbl-continent lbl-tone-violet": a `tone` token takes its realm's tone
  function classOf(tokens, realm) {
    return tokens
      .split(" ")
      .map((token) =>
        token === "tone" ? "lbl-tone-" + A9.realms.tone(realm) : "lbl-" + token,
      )
      .join(" ");
  }
  // "The Sea" -> "T H E   S E A"
  const spaced = (name) =>
    name
      .toUpperCase()
      .split(" ")
      .map((word) => word.split("").join(" "))
      .join(" \u00a0\u00a0 ");

  function zoneCentre(zone) {
    const x = zone.reduce((sum, p) => sum + p[0], 0) / zone.length,
      y = zone.reduce((sum, p) => sum + p[1], 0) / zone.length;
    return { x: x, y: y, ymax: Math.max(...zone.map((p) => p[1])) };
  }

  // Where a label goes. Returns {x, y, angle?} or null; `ctx` is the landmass being labelled.
  function place(at, ctx) {
    const { world, def, stat, L, realm } = ctx;
    const dx = at.dx || 0,
      dy = at.dy || 0;
    switch (at.type) {
      case "edge":
        return { x: W * 0.5, y: at.edge === "north" ? at.inset : H - at.inset };
      case "centroid":
        return { x: stat.bx + dx, y: stat.by + dy, angle: clampAngle(stat, 0.25) };
      case "upper":
        return {
          x: stat.cx,
          y: stat.minY + (stat.maxY - stat.minY) * at.fraction,
          angle: clampAngle(stat, 0.2),
        };
      case "centre":
        return { x: stat.cx + dx, y: stat.cy + dy, angle: clampAngle(stat, 0.2) };
      case "anchor":
        return { x: ctx.anchor.x + dx, y: ctx.anchor.y + dy };
      case "anchor-x":
        return { x: ctx.anchor.x + dx, y: at.y };
      case "point":
        return { x: at.x, y: at.y };
      case "open-water":
        return A9.gen.openWaterLabel(world[realm], at);
      case "zone": {
        const zone = world.zones && world.zones[def.id];
        if (!zone) {
          return null;
        }
        const c = zoneCentre(zone);
        return { x: c.x, y: c.ymax + dy };
      }
      case "island": {
        const island = world.islands.find((o) => o.group === def.id);
        return island && { x: island.home.x, y: island.home.y + dy };
      }
      case "islands-north":
      case "islands-south": {
        const key = at.tag ? "tag" : "family";
        const isles = world.islands.filter((o) => o[key] === (at.tag || at.family));
        if (!isles.length) {
          return null;
        }
        const x = isles.reduce((sum, o) => sum + o.home.x, 0) / isles.length;
        const ys = isles.map((o) => o.home.y);
        return {
          x: x,
          y: at.type === "islands-north" ? Math.min(...ys) + dy : Math.max(...ys) + dy,
        };
      }
      case "biome-peak": {
        const peak = A9.gen.biomePeak(
          world[realm].grid,
          world[realm].ctx,
          def.id,
          at.biomes.map(A9.gen.biomeId),
          at.radius,
        );
        return peak && { x: peak.x + dx, y: peak.y + dy };
      }
      case "relief":
        return reliefSite(at, L);
      default:
        throw new Error("Unknown label placement: " + at.type);
    }
  }

  function reliefSite(at, L) {
    const dx = at.dx || 0,
      dy = at.dy || 0;
    switch (at.feature) {
      case "terrace":
        return L.terraceZone && { x: L.terraceZone.x + dx, y: L.terraceZone.y + dy };
      case "basin":
        return L.heart && { x: L.heart.x + dx, y: L.heart.y + dy };
      case "range":
      case "belt": {
        const list = at.feature === "range" ? L.ranges : L.belts;
        const found = list && list[at.index];
        if (!found) {
          return null;
        }
        const m = A9.pointAlong(found.pts, at.t, false);
        const angle =
          at.feature === "range"
            ? A9.clamp(Math.atan2(Math.sin(m.ang), Math.abs(Math.cos(m.ang)) || 0.001), -0.5, 0.5)
            : 0;
        return { x: m.x + dx, y: m.y + dy, angle: angle };
      }
      default:
        throw new Error("Unknown relief feature: " + at.feature);
    }
  }

  // The captions listed on a landmass or island group.
  function landmassLabels(def, world, api) {
    const realm = def.realm;
    const surface = A9.gen.SURFACE_ROLES.includes(def.role);
    const R = world[realm];
    const ctx = {
      world: world,
      def: def,
      realm: realm,
      stat: surface ? R.stats.byId[def.id] : null,
      L: surface ? R.landmasses.find((landmass) => landmass.id === def.id) : null,
      anchor: def.anchor || {},
    };
    const roll = A9.realms.isWrapped(realm);
    (def.labels || []).forEach((spec) => {
      const base = {
        id: spec.id,
        key: spec.entity || def.id,
        cls: classOf(spec.class, realm),
        size: spec.size,
        pri: spec.pri,
        realm: realm,
        roll: roll,
      };
      ["spacing", "minS", "layer", "offsets"].forEach((field) => {
        if (spec[field] !== undefined) {
          base[field] = spec[field];
        }
      });
      if (A9.rules.geography && (realm !== "surface" || A9.rules.geography.territories.some(t => t.id === spec.entity))) {
        base.offsets = [...(base.offsets || [[0, 0]]), ...alternatives];
      }
      if (spec.at.type === "positions") {
        positionLabels(def, spec, base, world, api);
        return;
      }
      if (spec.at.type === "aerial") {
        aerialLabel(def, spec, base, world, api);
        return;
      }
      const site = place(spec.at, ctx);
      if (!site) {
        return;
      }
      api.add({ ...base, text: spec.text, x: site.x, y: site.y, angle: site.angle || 0 });
      if (spec.sub) {
        api.add({
          ...base,
          id: spec.id + "-s",
          text: spec.sub.text,
          cls: "lbl-sub",
          size: spec.sub.size,
          pri: spec.sub.pri,
          spacing: undefined,
          x: site.x,
          y: site.y + spec.sub.dy,
          angle: site.angle || 0,
        });
      }
    });
  }

  // one label under each position of an alternating island: "A", "B"
  function positionLabels(def, spec, base, world, api) {
    const island = world.islands.find((o) => o.group === def.id);
    if (!island) {
      return;
    }
    island.positions.forEach((p, i) =>
      api.add({
        ...base,
        id: spec.id + i,
        text: spec.text.replace("{letter}", p.label || String.fromCharCode(65 + i % 26) + (i < 26 ? "" : Math.floor(i / 26) + 1)),
        x: p.x,
        y: p.y + island.L.size * 2.1 + (spec.at.dy || 0),
      }),
    );
  }

  // a label that rides the first isle of an aerial migration
  function aerialLabel(def, spec, base, world, api) {
    const aerial = world.aerials.find((entry) => entry.id === def.id);
    const isle = aerial && aerial.isles[0];
    if (!isle) {
      return;
    }
    api.add({
      ...base,
      text: spec.text,
      dyn: () => A9.sim.aerialPos(aerial, isle),
    });
  }

  // Symbols for what the generator proposed: gates, ports, outposts, markers, volcanoes.
  function featureSymbols(world, api) {
    const features = world.features;
    features.gates.forEach((gate) => {
      const roll = A9.realms.isWrapped(gate.realm);
      api.glyph({
        id: gate.id,
        kind: "gate",
        key: "gate",
        ref: gate,
        x: gate.x,
        y: gate.y,
        realm: gate.realm,
        layer: "gates",
        roll: roll,
        label: gate.name,
      });
      api.add({
        id: "l-" + gate.id,
        text: gate.name,
        key: "gate",
        ref: gate,
        x: gate.x,
        y: gate.y,
        cls: "lbl-feature",
        size: 10,
        pri: 45,
        realm: gate.realm,
        layer: "gates",
        offsets: [
          [0, 18],
          [14, 4],
          [-14, 4],
          [0, -14],
        ],
        anchorGlyph: true,
        roll: roll,
      });
    });
    features.ports.forEach((port) =>
      api.glyph({
        id: port.id,
        kind: "port",
        key: "port",
        ref: port,
        x: port.x,
        y: port.y,
        realm: port.realm,
        layer: "ports",
        minS: 1.6,
        label: port.label || "Port (proposed site)",
      }),
    );
    outpostSymbols(features.outposts, api);
    features.markers.forEach((marker) => markerSymbols(marker, api));
    settlementSymbols(features.settlements, api, world);
    entranceSymbols(features.entrances, api);
    features.volcanoes.forEach((volcano) =>
      api.glyph({
        id: volcano.id,
        kind: "volcano",
        key: volcano.landmass,
        x: volcano.x,
        y: volcano.y,
        realm: volcano.realm,
        active: volcano.active,
        minS: 1.3,
        label:
          (volcano.caldera ? "Caldera" : "Volcano") + (volcano.active ? " · active" : "") + " (generated)",
      }),
    );
  }

  // What each kind of settlement draws as: its glyph, the zoom from which it shows (so the
  // whole map is not a field of symbols at the overview) and its label priority. A capital
  // shows at every zoom. Landmarks listed on a settlement are labels at a high zoom only.
  const SETTLEMENT_STYLE = {
    capital: { glyph: "star", minS: 0, pri: 82 },
    city: { glyph: "city", minS: 1.1, pri: 66 },
    town: { glyph: "town", minS: 1.6, pri: 56 },
    port: { glyph: "port", minS: 1.4, pri: 60 },
    fortress: { glyph: "fort", minS: 1.4, pri: 58 },
    sanctuary: { glyph: "sanctuary", minS: 1.4, pri: 58 },
    "sky-city": { glyph: "skycity", minS: 0.9, pri: 70 },
    "underground-city": { glyph: "undercity", minS: 0.9, pri: 70 },
    tribal: { glyph: "tribal", minS: 1.5, pri: 54 },
    ruin: { glyph: "ruin", minS: 1.6, pri: 50 },
  };
  const LANDMARK_ZOOM = 3;
  A9.settlementStyle = (kind) => {
    const style = SETTLEMENT_STYLE[kind];
    if (!style) {
      throw new Error("Unknown settlement kind: " + kind);
    }
    return style;
  };
  A9.LANDMARK_ZOOM = LANDMARK_ZOOM;

  function settlementSymbols(settlements, api, world) {
    const density = new Map();
    for (const place of settlements) density.set(place.realm, (density.get(place.realm) || 0) + 1);
    settlements.forEach((place) => {
      const style = A9.settlementStyle(place.kind);
      const name = (A9.rules.entities[place.entity] || {}).name || place.id;
      const sparse = A9.rules.topology && density.get(place.realm) <= 10;
      const minS = place.minS ?? (sparse ? 0 : style.minS);
      const where = place.aerial ? { dyn: () => A9.sim.aerialPos(place.aerial, place.isle) } : {};
      api.glyph({
        id: "g-" + place.id,
        kind: style.glyph,
        key: place.entity,
        x: place.x,
        y: place.y,
        realm: place.realm,
        minS: minS,
        label: name,
        ...where,
      });
      api.add({
        id: "l-" + place.id,
        text: name,
        site: true,
        key: place.entity,
        x: place.x,
        y: place.y,
        cls: "lbl-settlement" + (place.kind === "capital" ? " lbl-strong" : ""),
        size: place.kind === "capital" ? 11.5 : 10,
        pri: place.pri || style.pri,
        realm: place.realm,
        minS: minS,
        offsets: [[0, 15], [0, -15], [44, 0], [-44, 0]],
        ...where,
      });
      (place.landmarks || []).forEach((landmark, i) =>
        api.add({
          id: "l-" + place.id + "-" + landmark,
          text: (A9.rules.entities[landmark] || {}).name || landmark,
          key: landmark,
          x: world.placements?.[landmark]?.x ?? place.x,
          y: world.placements?.[landmark]?.y ?? place.y,
          cls: "lbl-landmark",
          size: 9.5,
          pri: 40,
          realm: place.realm,
          minS: LANDMARK_ZOOM,
          offsets: [[0, 28 + i * 13], [0, -(28 + i * 13)]],
          ...where,
        }),
      );
    });
  }

  // Each end of an entrance is a glyph in its own realm, all sharing the entrance's entity.
  function entranceSymbols(entrances, api) {
    entrances.forEach((entrance) => {
      const name = (A9.rules.entities[entrance.entity] || {}).name || entrance.id;
      entrance.ends.forEach((end, i) => {
        api.glyph({
          id: "g-" + entrance.id + "-" + i,
          kind: "entrance",
          key: entrance.entity,
          x: end.x,
          y: end.y,
          realm: end.realm,
          minS: 1.4,
          label: name,
        });
        api.add({
          id: "l-" + entrance.id + "-" + i,
          text: name,
          key: entrance.entity,
          x: end.x,
          y: end.y,
          cls: "lbl-landmark",
          size: 9.5,
          pri: 44,
          realm: end.realm,
          minS: 2.2,
          offsets: [[0, 15], [0, -15]],
        });
      });
    });
  }

  function outpostSymbols(outposts, api) {
    if (!outposts.length) {
      return;
    }
    const spec = outposts[0].spec;
    outposts.forEach((o) =>
      api.glyph({
        id: o.id,
        kind: spec.glyph,
        key: spec.entity,
        x: o.x,
        y: o.y,
        realm: o.realm,
        layer: spec.layer,
        minS: spec.minS,
        label: spec.label.replace("{n}", o.n).replace("{count}", outposts.length),
      }),
    );
    const middle = outposts[Math.floor(outposts.length / 2)];
    api.add({
      id: "l-" + spec.id + "s",
      text: spec.caption,
      key: spec.entity,
      x: middle.x,
      y: middle.y - 16,
      cls: "lbl-feature",
      size: 10,
      pri: 62,
      realm: middle.realm,
      layer: spec.layer,
      minS: spec.minS,
    });
  }

  function markerSymbols(marker, api) {
    api.glyph({
      id: "g-" + marker.id,
      kind: marker.glyph,
      key: marker.entity,
      x: marker.x,
      y: marker.y,
      realm: marker.realm,
      layer: marker.layer || null,
      minS: marker.minS || 0,
      label: marker.label,
    });
    if (!marker.caption) {
      return;
    }
    api.add({
      id: "l-" + marker.id,
      text: marker.label,
      key: marker.entity,
      x: marker.x,
      y: marker.y,
      cls: classOf(marker.caption.class, marker.realm),
      size: marker.caption.size,
      pri: marker.caption.pri,
      realm: marker.realm,
      offsets: marker.caption.offsets,
    });
  }

  // Symbols that belong to a landmass or group definition, not to a generated feature.
  function landmassSymbols(def, world, api) {
    const realm = def.realm;
    const roll = A9.realms.isWrapped(realm);
    if (def.centre) {
      // a centre on the seam of a wrapped realm shows at both edges
      [14, H - 14].forEach((y, i) =>
        api.glyph({
          id: "g-" + def.centre.entity + i,
          kind: def.centre.glyph,
          key: def.centre.entity,
          x: def.anchor.x,
          y: y,
          realm: realm,
          roll: roll,
          label: def.centre.label,
        }),
      );
      api.add({
        id: "l-" + def.centre.entity,
        text: def.centre.caption,
        key: def.centre.entity,
        x: def.anchor.x,
        y: 40,
        cls: "lbl-feature lbl-strong",
        size: 10.5,
        pri: 95,
        realm: realm,
        roll: roll,
      });
    }
    if (def.glyph) {
      const island = world.islands.find((o) => o.group === def.id);
      if (!island) {
        return;
      }
      api.glyph({
        id: "g-" + def.id,
        kind: def.glyph.kind,
        key: def.id,
        realm: realm,
        roll: roll,
        cls: def.role === "alternating-island" ? "glyph-alt" : null,
        label: def.glyph.label,
        dyn: () => {
          const p = A9.sim.islandPos(island, A9.sim.time);
          return { x: p.x, y: p.y + (def.glyph.dy || 0), alpha: p.alpha };
        },
      });
    }
    (def.members || []).forEach((member) => {
      if (!member.glyph) {
        return;
      }
      world.islands
        .filter((o) => o.group === def.id && o.family === member.family)
        .forEach((o) =>
          api.glyph({
            id: "g-" + o.id,
            kind: member.glyph.kind,
            key: member.glyph.layer,
            ref: o,
            realm: realm,
            roll: roll,
            cls: "glyph-unstable",
            minS: member.glyph.minS,
            layer: member.glyph.layer,
            dyn: () => {
              const p = A9.sim.islandPos(o, A9.sim.time);
              return { x: p.x, y: p.y - (o.L.size || 10) - 6, alpha: p.alpha };
            },
            label: member.glyph.label,
          }),
        );
    });
  }

  // Captions of the deepest open water of a realm: n spots at least 600 apart.
  function seaSpots(world, realm, n) {
    const g = world[realm].grid,
      d = world.depth[realm];
    const spots = [];
    for (let t = 0; t < n; t++) {
      let best = -1,
        bx = 0,
        by = 0;
      for (let j = Math.floor(g.h * 0.2); j < g.h * 0.8; j += 8) {
        for (let i = Math.floor(g.w * 0.12); i < g.w * 0.88; i += 8) {
          const x = (i + 0.5) * g.px,
            y = (j + 0.5) * g.px;
          if (spots.some((o) => Math.hypot(o.x - x, o.y - y) < 600)) {
            continue;
          }
          if (d[j * g.w + i] > best) {
            best = d[j * g.w + i];
            bx = x;
            by = y;
          }
        }
      }
      spots.push({ x: bx, y: by });
    }
    return spots;
  }

  // The shared medium: its name over open water, vortices, Nexus zones and the bridge.
  function mediumSymbols(world, api) {
    const medium = A9.realms.medium();
    if (medium) {
      A9.realms.ids().forEach((realm) =>
        seaSpots(world, realm, 3).forEach((p, i) =>
          api.add({
            id: "l-sea-" + realm + i,
            text: spaced(medium.name),
            key: medium.id,
            x: p.x,
            y: p.y,
            cls: "lbl-sea",
            size: 13,
            pri: 40,
            realm: realm,
            roll: A9.realms.isWrapped(realm),
          }),
        ),
      );
      world.medium.vortices.forEach((v, i) =>
        api.glyph({
          id: "g-vortex" + i,
          kind: "vortex",
          key: "vortex",
          x: v.x,
          y: v.y,
          realm: medium.id,
          label: "Standing vortex (proposed)",
        }),
      );
    }
    A9.realms.ids().forEach((realm) =>
      A9.anchors.nexusZones(realm).forEach((z, i) => {
        const roll = A9.realms.isWrapped(realm);
        api.glyph({
          id: "g-nx-" + realm + i,
          kind: "nexus",
          key: "nexus",
          x: z.x,
          y: z.y,
          realm: realm,
          layer: "nexus",
          roll: roll,
          label: "Nexus activity zone (" + realm + ", proposed)",
        });
        api.add({
          id: "l-nx-" + realm + i,
          text: "Nexus activity",
          key: "nexus",
          x: z.x,
          y: z.y + z.r + 12,
          cls: "lbl-feature lbl-red",
          size: 10,
          pri: 44,
          realm: realm,
          layer: "nexus",
          roll: roll,
        });
      }),
    );
    const bridge = A9.anchors.bridge;
    if (!bridge) {
      return;
    }
    api.add({
      id: "l-bridge",
      text: bridge.caption,
      key: bridge.entity,
      cls: "lbl-bridge",
      size: 13,
      pri: 89,
      realm: "both",
      layer: bridge.layer,
      spacing: 0.3,
      dyn: () => {
        const b = A9.sim.bridge();
        return b ? { x: b.x, y: b.y - 6 } : null;
      },
    });
    api.add({
      id: "l-bridge-s",
      text: "",
      key: bridge.entity,
      cls: "lbl-sub",
      size: 10.5,
      pri: 88,
      realm: "both",
      layer: bridge.layer,
      dyn: () => {
        const b = A9.sim.bridge();
        return b ? { x: b.x, y: b.y + 12, text: "Bridge · now: " + b.topo + " (illustrative)" } : null;
      },
    });
  }

  const alternatives = [20, 40, 60, 80].flatMap(d => [[0, -d], [0, d], [-d, 0], [d, 0]]);

  function geographyLabels(world, api) {
    const { networks } = A9.rules.geography;
    function caption(key, realm, [x, y], text, pri = 45) {
      api.add({ id: key + "-" + x + "-" + y, key, realm, x, y, text, pri,
        cls: "lbl-feature", size: 11, offsets: [[0, 0], ...alternatives] });
    }
    for (const {id, realm, nodes} of networks) {
      if (realm === "sky" && nodes[id]) caption(id, realm, nodes[id], A9.rules.entities[id].name, 80);
    }
    for (const def of A9.anchors.landmasses) {
      const {id, realm, anchor, footprints, chartReference} = def;
      if (footprints && !networks.some(n => n.id === id)) {
        for (const part of footprints.slice(1)) {
          if (!part.city && part.host) caption(id, realm, part.at, A9.rules.entities[id].name, 65);
        }
      }
      if (footprints && (def.depth || def.uncharted)) {
        caption(id, realm, [anchor.x, anchor.y + anchor.r * .7],
          [def.depth, def.uncharted ? "uncharted" : ""].filter(Boolean).join(" · "));
      }
      if (chartReference) caption(id, realm, [chartReference[0], chartReference[1] + anchor.r + 35], "Mobile · chart position");
    }
    for (const site of world.sites) {
      const kind = site.kind === "embedded" ? "cavern" : "submerged";
      caption(site.id, site.realm, site.at, A9.rules.entities[site.id].name + " · " + kind, 65);
    }
  }

  A9.worldLabels = function (world, api) {
    if (A9.rules.geography) geographyLabels(world, api);
    for (const { id, layer, labels, landings } of A9.realms.list()) {
      if (layer === "Surface") {
        for (const { key, at } of landings || []) {
          const point = world.placements?.[key] || at;
          api.add({ id: "landing-" + key, key, realm: id, layer: "projection", x: point.x, y: point.y,
            text: A9.rules.entities[key].name + " · possible landing", cls: "lbl-feature",
            pri: 76, size: 13, offsets: [[0, 25], [0, -25]] });
        }
      }
      for (const spec of labels || []) {
        const text = spec.text || A9.rules.entities[spec.entity].name;
        const route = world.passages?.find(r => (r.land || r.air) && r.id === spec.entity);
        if (route?.land && !route.line) continue;
        const mid = route?.line?.[Math.floor(route.line.length / 2)];
        const point = mid ? { x: mid[0], y: mid[1] } : world.placements?.[spec.entity] || spec.at;
        const site = { key: spec.entity, realm: id, x: point.x, y: point.y };
        // A place assigned to a particular moving member travels with it.
        const local = A9.rules.entities[spec.entity]?.localSite;
        const host = local && !A9.app?.state?.placements?.[spec.entity] && A9.rules.entities[local.host]?.position;
        const home = host ? world.placements?.[local.host] || host : point;
        const carrier = world.islands.find(isle => isle.realm === id && isle.orbit
          && Math.hypot(home.x - isle.home.x, home.y - isle.home.y) < 0.15);
        if (carrier) site.dyn = () => {
          const pos = A9.sim.islandPos(carrier, A9.sim.time);
          return { x: pos.x + point.x - home.x, y: pos.y + point.y - home.y };
        };
        api.glyph({ ...site, id: "g-" + spec.entity, kind: "site", layer: "labels", label: text });
        api.add({
          ...site,
          id: spec.id || spec.entity,
          site: true,
          text,
          cls: classOf(spec.class || "feature", id) + " lbl-site",
          size: Math.max(spec.size ?? 12, 14),
          pri: spec.pri ?? 50,
          offsets: spec.offsets || (local ? [[0, 28], [0, -28]] : []),
        });
        const entity = A9.rules.entities[spec.entity];
        if (entity?.type && A9.rules.topology) {
          api.add({ ...site, id: "type-" + spec.entity, text: entity.type, cls: "lbl-feature",
            size: 11, minS: 2.4, pri: 15, offsets: [[0, 34], [0, -34]] });
        }
      }
    }
    A9.anchors.landmasses.forEach((def) => {
      landmassLabels(def, world, api);
      landmassSymbols(def, world, api);
    });
    featureSymbols(world, api);
    mediumSymbols(world, api);
  };
})((window.A9 = window.A9 || {}));
