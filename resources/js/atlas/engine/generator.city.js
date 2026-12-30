/* generator.city — a walled city generated from a seed and a few settings.
 *
 * Wards are Voronoi cells over seeded points, denser towards the centre. Cells within the
 * city's radius form the city; the wall follows their outer edges, with towers and gates.
 * Wards group into districts (a market at the centre, a citadel, a temple, docks on the
 * water, and named quarters); streets are the edges between wards, main roads run from
 * each gate to the market along those edges (with bridges over the river), and buildings
 * come from repeatedly splitting each ward into lots. A river and/or a coast are optional.
 * The layout comes from the seed and settings; a district's streets and buildings re-roll
 * with its own counter, so a locked district keeps them. Needs A9.Delaunay (d3-delaunay). */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const { clamp, lerp } = A9;
  const city = {};

  const DEFAULT_SETTINGS = { size: 2, walls: 1, water: 1, districts: 7 };
  city.settings = function (state) {
    const fromWorld = (A9.world && A9.world.city) || {};
    const fromState = (state.params && state.params.world) || {};
    const s = Object.assign({}, DEFAULT_SETTINGS, fromWorld, fromState);
    return {
      size: clamp(Math.round(s.size), 1, 3),
      walls: s.walls ? 1 : 0,
      water: clamp(Math.round(s.water), 0, 3),
      districts: clamp(Math.round(s.districts), 3, 12),
      // set by a map built from the world's records, never by the editor's settings
      coast: shoreSide(fromWorld.coast),
      // a city drawn from a settlement's records names only what the records name
      fromRecords: fromWorld.settlement != null,
      places: Array.isArray(fromWorld.places) ? fromWorld.places : [],
    };
  };

  function shoreSide(side) {
    switch (side) {
      case undefined:
      case null:
      case "south":
        return "south";
      case "north":
        return "north";
      default:
        throw new Error("A city's coast can lie north or south of it, not " + side + ".");
    }
  }

  const SIDES = {
    north: [0, -1],
    northeast: [Math.SQRT1_2, -Math.SQRT1_2],
    east: [1, 0],
    southeast: [Math.SQRT1_2, Math.SQRT1_2],
    south: [0, 1],
    southwest: [-Math.SQRT1_2, Math.SQRT1_2],
    west: [-1, 0],
    northwest: [-Math.SQRT1_2, -Math.SQRT1_2],
  };

  const compass = (angle) =>
    ["East", "South", "West", "North"][
      Math.round((((angle % (Math.PI * 2)) + Math.PI * 2) % (Math.PI * 2)) / (Math.PI / 2)) % 4
    ];

  // what each kind of district is, and how its wards are built up
  city.DISTRICTS = {
    market: { label: "market square", colour: "#8c8166", lot: [0, 0] },
    citadel: { label: "citadel", colour: "#a88e6a", lot: [500, 900] },
    temple: { label: "temple ward", colour: "#b7a98c", lot: [700, 1200] },
    docks: { label: "docks", colour: "#7f8c8c", lot: [260, 520] },
    merchants: { label: "merchants’ quarter", colour: "#c8b48c", lot: [180, 360] },
    patrician: { label: "patrician quarter", colour: "#d1bf98", lot: [320, 620] },
    craftsmen: { label: "craftsmen’s quarter", colour: "#b9a17c", lot: [130, 260] },
    residential: { label: "residential ward", colour: "#c2ad86", lot: [110, 230] },
    gardens: { label: "gardens", colour: "#62775a", lot: [0, 0] },
    suburb: { label: "suburb", colour: "#a99572", lot: [160, 320] },
  };
  const QUARTER_SUFFIX = {
    merchants: "Row",
    patrician: "Heights",
    craftsmen: "Quarter",
    residential: "Ward",
    gardens: "Gardens",
  };

  // ---------------- geometry ----------------
  // shoelace area: positive when the interior lies to the left of each edge
  function signedArea(poly) {
    let a = 0;
    for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      a += poly[j][0] * poly[i][1] - poly[i][0] * poly[j][1];
    }
    return a / 2;
  }
  const area = (poly) => Math.abs(signedArea(poly));
  function centroid(poly) {
    let x = 0,
      y = 0;
    poly.forEach((p) => {
      x += p[0];
      y += p[1];
    });
    return [x / poly.length, y / poly.length];
  }
  // keep the part of a convex polygon where (p - o) · n >= 0
  function clip(poly, ox, oy, nx, ny) {
    const out = [];
    for (let i = 0; i < poly.length; i++) {
      const a = poly[i],
        b = poly[(i + 1) % poly.length];
      const da = (a[0] - ox) * nx + (a[1] - oy) * ny,
        db = (b[0] - ox) * nx + (b[1] - oy) * ny;
      if (da >= 0) {
        out.push(a);
      }
      if (da * db < 0) {
        const t = da / (da - db);
        out.push([a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t]);
      }
    }
    return out;
  }
  // a convex polygon shrunk by d: clip by every edge moved inward
  function inset(poly, d) {
    const orientation = signedArea(poly) > 0 ? 1 : -1;
    let out = poly;
    for (let i = 0; i < poly.length && out.length >= 3; i++) {
      const a = poly[i],
        b = poly[(i + 1) % poly.length];
      const len = Math.hypot(b[0] - a[0], b[1] - a[1]);
      if (len < 1e-6) {
        continue;
      }
      // the left normal points inward for a positive polygon
      const nx = (-(b[1] - a[1]) / len) * orientation,
        ny = ((b[0] - a[0]) / len) * orientation;
      out = clip(out, a[0] + nx * d, a[1] + ny * d, nx, ny);
    }
    return out.length >= 3 && area(out) > 1 ? out : null;
  }
  function longestEdge(poly) {
    let best = 0,
      bestLen = -1;
    for (let i = 0; i < poly.length; i++) {
      const a = poly[i],
        b = poly[(i + 1) % poly.length];
      const len = Math.hypot(b[0] - a[0], b[1] - a[1]);
      if (len > bestLen) {
        bestLen = len;
        best = i;
      }
    }
    return best;
  }
  // lots: split across the longest edge until each piece is small enough
  function splitLots(R, poly, minArea, maxArea, depth, out) {
    const a = area(poly);
    if (a < lerp(minArea, maxArea, R.next()) || depth > 9) {
      out.push(poly);
      return;
    }
    const i = longestEdge(poly);
    const p = poly[i],
      q = poly[(i + 1) % poly.length];
    const t = R.range(0.38, 0.62);
    const mx = p[0] + (q[0] - p[0]) * t,
      my = p[1] + (q[1] - p[1]) * t;
    const dx = q[0] - p[0],
      dy = q[1] - p[1];
    const left = clip(poly, mx, my, dx, dy),
      right = clip(poly, mx, my, -dx, -dy);
    if (left.length < 3 || right.length < 3) {
      out.push(poly);
      return;
    }
    splitLots(R, left, minArea, maxArea, depth + 1, out);
    splitLots(R, right, minArea, maxArea, depth + 1, out);
  }
  function distToSegment(px, py, a, b) {
    const dx = b[0] - a[0],
      dy = b[1] - a[1];
    const L = dx * dx + dy * dy;
    const t = L > 0 ? clamp(((px - a[0]) * dx + (py - a[1]) * dy) / L, 0, 1) : 0;
    return Math.hypot(a[0] + t * dx - px, a[1] + t * dy - py);
  }
  function distToPolyline(px, py, pts) {
    let d = Infinity;
    for (let i = 1; i < pts.length; i++) {
      d = Math.min(d, distToSegment(px, py, pts[i - 1], pts[i]));
    }
    return d;
  }
  const key = (p) => Math.round(p[0] * 4) + "," + Math.round(p[1] * 4);

  // ---------------- water ----------------
  function waterModel(state, settings, centre, radius) {
    const R = A9.Rand([state.seed, "city", "water", settings.water]);
    const noise = new A9.Noise(A9.hashStr(state.seed + "|city-water"));
    const hasRiver = settings.water === 1 || settings.water === 3;
    const hasCoast = settings.water >= 2;
    const coastY = hasCoast
      ? (x) =>
          centre.y +
          radius * 0.82 +
          70 * noise.fbm(x / 420, 3.1, 3) +
          25 * noise.fbm(x / 90, 7.7, 2)
      : null;
    let river = null;
    if (hasRiver) {
      const width = R.range(20, 30);
      const pts = [];
      if (hasCoast) {
        // from the north down to the sea, through the city
        const x0 = centre.x + R.range(-radius * 0.9, radius * 0.9);
        const x1 = centre.x + R.range(-radius * 0.3, radius * 0.3);
        for (let i = 0; i <= 8; i++) {
          const t = i / 8;
          const y = lerp(-60, coastY(centre.x) + 40, t);
          pts.push([lerp(x0, x1, t) + 60 * noise.fbm(y / 260, 1.3, 2), y]);
        }
      } else {
        const y0 = centre.y + R.range(-radius * 0.9, radius * 0.9),
          y1 = centre.y + R.range(-radius * 0.9, radius * 0.9);
        const bend = R.range(-40, 40);
        for (let i = 0; i <= 10; i++) {
          const t = i / 10;
          const x = lerp(-60, W + 60, t);
          const pull = Math.exp(-(((x - centre.x) / (radius * 1.3)) ** 2));
          const y = lerp(lerp(y0, y1, t), centre.y + bend, pull * 0.6);
          pts.push([x, y + 55 * noise.fbm(x / 300, 4.2, 2)]);
        }
      }
      river = { pts: A9.catmull(pts, false, 8), width };
    }
    const inWater = (x, y, margin) =>
      (coastY && y > coastY(x) - (margin || 0)) ||
      (river && distToPolyline(x, y, river.pts) < river.width / 2 + (margin || 0));
    return { river, coastY, inWater };
  }

  // ---------------- layout (fixed by the seed and settings) ----------------
  city.layout = function (state) {
    const settings = city.settings(state);
    const R = A9.Rand([state.seed, "city", "layout", settings.size, settings.water]);
    const radius = [0, 240, 340, 460][settings.size];
    const centre = { x: W / 2 + R.range(-90, 90), y: H / 2 + R.range(-40, 40) };
    if (settings.water >= 2) {
      // a harbour city sits on the coast, with the sea as a margin below it
      centre.y += radius * 0.12;
    }
    const water = waterModel(state, settings, centre, radius);
    // seeded points: dense in the city, sparse in the countryside
    const points = [];
    const cell = 20;
    const grid = new Map();
    const spacingAt = (d) =>
      d < radius
        ? lerp(22, 40, d / radius)
        : lerp(58, 150, clamp((d - radius) / (radius * 1.8), 0, 1));
    const near = (x, y, s) => {
      const gi = Math.floor(x / cell),
        gj = Math.floor(y / cell),
        span = Math.ceil(s / cell);
      for (let j = gj - span; j <= gj + span; j++) {
        for (let i = gi - span; i <= gi + span; i++) {
          const list = grid.get(i + "," + j);
          if (list && list.some((p) => Math.hypot(p[0] - x, p[1] - y) < s)) {
            return true;
          }
        }
      }
      return false;
    };
    for (let attempt = 0; attempt < 26000; attempt++) {
      const x = R.range(-60, W + 60),
        y = R.range(-60, H + 60);
      const d = Math.hypot(x - centre.x, y - centre.y);
      const s = spacingAt(d);
      if (!near(x, y, s)) {
        points.push([x, y]);
        const k = Math.floor(x / cell) + "," + Math.floor(y / cell);
        if (!grid.has(k)) {
          grid.set(k, []);
        }
        grid.get(k).push([x, y]);
      }
    }
    const delaunay = A9.Delaunay.from(points);
    const voronoi = delaunay.voronoi([-80, -80, W + 80, H + 80]);
    const patches = points.map((site, i) => {
      const polygon = voronoi.cellPolygon(i);
      const poly = polygon ? polygon.slice(0, -1) : [];
      const d = Math.hypot(site[0] - centre.x, site[1] - centre.y);
      return { index: i, site, poly, d, water: !!water.inWater(site[0], site[1]), inCity: false };
    });
    const neighbours = (i) => Array.from(delaunay.neighbors(i));
    // the city: wards within the radius, connected to the centre, on dry land
    const start = patches.filter((p) => !p.water).sort((a, b) => a.d - b.d)[0];
    const queue = [start.index];
    start.inCity = true;
    while (queue.length) {
      const i = queue.shift();
      neighbours(i).forEach((j) => {
        const p = patches[j];
        if (!p.inCity && !p.water && p.d < radius && p.poly.length >= 3) {
          p.inCity = true;
          queue.push(j);
        }
      });
    }
    return { settings, centre, radius, water, patches, neighbours };
  };

  // ---------------- districts ----------------
  function assignDistricts(state, layout) {
    const { patches, neighbours, radius, settings } = layout;
    const R = A9.Rand([state.seed, "city", "districts", settings.districts]);
    const nextName = A9.gen.planet.namer(state.seed + "|city");
    const inner = patches.filter((p) => p.inCity);
    const districts = [];
    const claim = (patch, district) => {
      patch.district = district.id;
      district.patches.push(patch.index);
    };
    const invents = !settings.fromRecords;
    const make = (type, name) => {
      // a district keeps its use either way; only an invented city gives it an invented name
      const district = { id: "district-" + (districts.length + 1), type, name: invents ? name : null, patches: [] };
      districts.push(district);
      return district;
    };
    const market = inner.slice().sort((a, b) => a.d - b.d)[0];
    claim(market, make("market", "the Market"));
    const dryInner = (p) => !p.district && !neighbours(p.index).some((j) => patches[j].water);
    const citadelSites = inner
      .filter((p) => dryInner(p) && p.d > radius * 0.45 && p.d < radius * 0.85)
      .sort((a, b) => a.d - b.d);
    const citadelSite = citadelSites[Math.floor(R.next() * Math.min(4, citadelSites.length))];
    if (invents && citadelSite) {
      const citadel = make("citadel", "the Citadel");
      claim(citadelSite, citadel);
      // a citadel usually spans its ward and one neighbour
      const extra = neighbours(citadelSite.index)
        .map((j) => patches[j])
        .find((p) => p.inCity && dryInner(p));
      if (extra) {
        claim(extra, citadel);
      }
    }
    const templeSites = inner.filter(
      (p) => !p.district && p.d > radius * 0.15 && p.d < radius * 0.5,
    );
    const templeSite = templeSites[Math.floor(R.next() * Math.min(3, templeSites.length))];
    if (invents && templeSite) {
      claim(templeSite, make("temple", "Temple of " + nextName()));
    }
    const docks = inner.filter(
      (p) => !p.district && neighbours(p.index).some((j) => patches[j].water),
    );
    if (docks.length) {
      const district = make("docks", "the Docks");
      docks.forEach((p) => claim(p, district));
    }
    // the rest grow outward from spread-out seeds into named quarters
    const seedPatches = [];
    // A named district grows from a ward on its recorded side. Streets and
    // building lots still use the same procedural city and lock counters.
    for (const place of settings.places) {
      if (!["region", "territory"].includes(place.kind)) continue;
      const direction = SIDES[place.side] || [0, 0];
      const x = layout.centre.x + direction[0] * radius * 0.58;
      const y = layout.centre.y + direction[1] * radius * (settings.coast === "north" ? -0.58 : 0.58);
      const distance = p => Math.hypot(p.site[0] - x, p.site[1] - y);
      const site = inner.filter(p => !p.district && !p.water).sort((a, b) => distance(a) - distance(b))[0];
      if (!site) continue;
      const district = make("residential", place.name);
      district.name = place.name;
      district.entry = place.entry;
      claim(site, district);
      seedPatches.push(site);
    }
    const quarterCount = Math.max(seedPatches.length ? 0 : 1, settings.districts - districts.length);
    for (let k = 0; k < quarterCount; k++) {
      const candidates = inner
        .filter((p) => !p.district)
        .map((p) => ({
          p,
          score:
            Math.min(
              1e9,
              ...seedPatches.map((s) => Math.hypot(s.site[0] - p.site[0], s.site[1] - p.site[1])),
            ) + R.range(0, 30),
        }))
        .sort((a, b) => b.score - a.score);
      if (!candidates.length) {
        break;
      }
      const seed = candidates[0].p;
      const ring = seed.d / radius;
      // at most one gardens ward; the rest are quarters that grow
      const hasGardens = districts.some((d) => d.type === "gardens");
      const type =
        ring < 0.4
          ? R.pick(["merchants", "patrician", "merchants"])
          : ring < 0.7
            ? R.pick(["craftsmen", "residential", "patrician"])
            : R.pick(
                ["residential", "craftsmen", "residential"].concat(hasGardens ? [] : ["gardens"]),
              );
      claim(seed, make(type, nextName() + " " + QUARTER_SUFFIX[type]));
      seedPatches.push(seed);
    }
    // only the named quarters grow; docks stay on the waterfront and gardens stay small
    const growable = (district) =>
      !["market", "temple", "citadel", "docks", "gardens"].includes(district.type);
    const byId = (id) => districts.find((d) => d.id === id);
    let frontier = districts.filter(growable).flatMap((d) => d.patches);
    while (frontier.length) {
      const next = [];
      frontier.forEach((i) => {
        const owner = byId(patches[i].district);
        neighbours(i).forEach((j) => {
          const p = patches[j];
          if (p.inCity && !p.district) {
            claim(p, owner);
            next.push(j);
          }
        });
      });
      frontier = next;
    }
    // anything still unclaimed (cut off by the special wards) joins the first quarter
    const fallback = districts.find((d) => QUARTER_SUFFIX[d.type]) || districts[0];
    inner.filter((p) => !p.district).forEach((p) => claim(p, fallback));
    districts.forEach((d) => {
      const sites = d.patches.map((i) => patches[i].site);
      d.centre = {
        x: sites.reduce((s, p) => s + p[0], 0) / sites.length,
        y: sites.reduce((s, p) => s + p[1], 0) / sites.length,
      };
    });
    return districts.filter((d) => d.patches.length);
  }

  // ---------------- edges: streets, wall, roads ----------------
  function buildEdges(patches) {
    const edges = new Map();
    patches.forEach((p) => {
      for (let k = 0; k < p.poly.length; k++) {
        const a = p.poly[k],
          b = p.poly[(k + 1) % p.poly.length];
        const ka = key(a),
          kb = key(b);
        if (ka === kb) {
          continue;
        }
        const id = ka < kb ? ka + "|" + kb : kb + "|" + ka;
        if (!edges.has(id)) {
          edges.set(id, { a, b, ka, kb, patches: [] });
        }
        edges.get(id).patches.push(p.index);
      }
    });
    return Array.from(edges.values());
  }
  // joins edges that share endpoints into polylines
  function chain(segments) {
    const byKey = new Map();
    segments.forEach((s) => {
      [s.ka, s.kb].forEach((k) => {
        if (!byKey.has(k)) {
          byKey.set(k, []);
        }
        byKey.get(k).push(s);
      });
    });
    const used = new Set();
    const lines = [];
    segments.forEach((s) => {
      if (used.has(s)) {
        return;
      }
      used.add(s);
      const line = [s.a, s.b];
      let endKey = s.kb;
      for (let guard = 0; guard < 5000; guard++) {
        const next = (byKey.get(endKey) || []).find((t) => !used.has(t));
        if (!next) {
          break;
        }
        used.add(next);
        const forward = next.ka === endKey;
        line.push(forward ? next.b : next.a);
        endKey = forward ? next.kb : next.ka;
      }
      lines.push(line);
    });
    return lines;
  }
  // Dijkstra over ward-edge vertices; returns the edges along the cheapest path
  function shortestPath(graph, from, to) {
    const dist = new Map([[from, 0]]);
    const prev = new Map();
    const done = new Set();
    const open = [[0, from]];
    while (open.length) {
      let best = 0;
      for (let i = 1; i < open.length; i++) {
        if (open[i][0] < open[best][0]) {
          best = i;
        }
      }
      const [d, k] = open.splice(best, 1)[0];
      if (done.has(k)) {
        continue;
      }
      done.add(k);
      if (k === to) {
        break;
      }
      (graph.get(k) || []).forEach((arc) => {
        const nd = d + arc.cost;
        if (nd < (dist.has(arc.to) ? dist.get(arc.to) : Infinity)) {
          dist.set(arc.to, nd);
          prev.set(arc.to, { from: k, arc });
          open.push([nd, arc.to]);
        }
      });
    }
    if (!prev.has(to)) {
      return null;
    }
    const path = [];
    for (let k = to; prev.has(k); k = prev.get(k).from) {
      path.unshift(prev.get(k).arc.e);
    }
    return path;
  }

  // ---------------- places from the records ----------------
  // The ward nearest the stated side, at about half the city's radius, that no other place has
  // taken. `mirrored` is true while laying out a city that will be turned over to face north.
  function wardOnSide(layout, market, place, taken, mirrored) {
    const { patches, centre, radius } = layout;
    let target;
    switch (place.side) {
      case "centre":
        target = [market.centre.x, market.centre.y];
        break;
      case null:
      case undefined: {
        // the records give no side: a spot fixed by the place's own entry
        const angle = ((A9.hashStr(String(place.entry)) % 360) * Math.PI) / 180;
        target = [centre.x + Math.cos(angle) * radius * 0.45, centre.y + Math.sin(angle) * radius * 0.45];
        break;
      }
      default: {
        const towards = SIDES[place.side];
        if (!towards) {
          throw new Error("Unknown side for " + place.name + ": " + place.side + ".");
        }
        const dy = mirrored ? -towards[1] : towards[1];
        target = [centre.x + towards[0] * radius * 0.55, centre.y + dy * radius * 0.55];
      }
    }
    const distance = (patch) => Math.hypot(patch.site[0] - target[0], patch.site[1] - target[1]);
    return (
      patches
        .filter((p) => p.inCity && !p.water && !taken.has(p.index))
        .sort((a, b) => distance(a) - distance(b))[0] || null
    );
  }

  // ---------------- facing north ----------------
  // The layout always puts the sea to the south. A harbour that faces north is the same city
  // turned over top to bottom, so the finished city is mirrored once, part by part. (A district
  // lists its wards by number, so a blind walk over every pair of numbers would corrupt it.)
  function facingNorth(world) {
    const point = (p) => [p[0], H - p[1]];
    const points = (list) => list.map(point);
    const xy = (o) => ({ ...o, y: H - o.y });
    const gates = world.gates.map((g) => ({ ...xy(g), angle: -g.angle }));
    const gateAngle = new Map(gates.map((g) => [g.id, g.angle]));
    return {
      ...world,
      centre: xy(world.centre),
      water: {
        river: world.water.river && { ...world.water.river, pts: points(world.water.river.pts) },
        coast: world.water.coast && points(world.water.coast),
        sea: world.water.sea && points(world.water.sea),
      },
      patches: world.patches.map((p) => ({ ...p, poly: points(p.poly) })),
      districts: world.districts.map((d) => ({ ...d, centre: xy(d.centre) })),
      wall: { lines: world.wall.lines.map(points), towers: points(world.wall.towers) },
      gates,
      roads: world.roads.map((road) => road.map(points)),
      bridges: world.bridges.map(points),
      streets: world.streets.map(points),
      buildings: world.buildings.map((b) => ({ ...b, poly: points(b.poly) })),
      fields: world.fields.map((f) => ({ ...f, poly: points(f.poly), angle: -f.angle })),
      landmarks: world.landmarks.map((l) =>
        l.type === "gate" ? { ...xy(l), name: compass(gateAngle.get(l.id)) + " Gate" } : xy(l),
      ),
    };
  }

  // ---------------- the world ----------------
  city.buildWorld = function (state) {
    const north = city.settings(state).coast === "north";
    const world = buildCity(state, north);
    return north ? facingNorth(world) : world;
  };

  function buildCity(state, mirrored) {
    const t0 = performance.now();
    const layout = city.layout(state);
    const { patches, centre, radius, water, settings } = layout;
    const districts = assignDistricts(state, layout);
    const edges = buildEdges(patches);
    const isCity = (i) => patches[i] && patches[i].inCity;
    const dry = (x, y, margin) => !water.inWater(x, y, margin);
    // the wall: city edges that face dry land outside
    const wallEdges = new Set();
    if (settings.walls) {
      edges.forEach((e) => {
        const inside = e.patches.filter(isCity);
        const outside = e.patches.filter((i) => !isCity(i));
        if (inside.length === 1 && outside.length === 1 && !patches[outside[0]].water) {
          wallEdges.add(e);
        }
      });
    }
    const wallLines = chain(Array.from(wallEdges));
    // road graph over ward edges: water edges are costly (bridges), the wall nearly closed
    const graph = new Map();
    const vertices = new Map();
    const addArc = (from, to, cost, e) => {
      if (!graph.has(from)) {
        graph.set(from, []);
      }
      graph.get(from).push({ to, cost, e });
    };
    edges.forEach((e) => {
      const len = Math.hypot(e.b[0] - e.a[0], e.b[1] - e.a[1]);
      const mid = [(e.a[0] + e.b[0]) / 2, (e.a[1] + e.b[1]) / 2];
      const wet = !dry(mid[0], mid[1], 2);
      const cost =
        len * (wet ? 7 : 1) * (wallEdges.has(e) ? 50 : 1) * (e.patches.some(isCity) ? 1 : 1.4);
      addArc(e.ka, e.kb, cost, e);
      addArc(e.kb, e.ka, cost, e);
      vertices.set(e.ka, e.a);
      vertices.set(e.kb, e.b);
    });
    const vertexNear = (pt, accept) => {
      let best = null,
        bestD = Infinity;
      vertices.forEach((p, k) => {
        const d = Math.hypot(p[0] - pt[0], p[1] - pt[1]);
        if (d < bestD && (!accept || accept(p))) {
          bestD = d;
          best = k;
        }
      });
      return best;
    };
    const marketDistrict = districts.find((d) => d.type === "market");
    const marketVertex = vertexNear([marketDistrict.centre.x, marketDistrict.centre.y]);
    // gates: wall vertices facing several directions, on dry ground
    const R = A9.Rand([state.seed, "city", "gates", settings.size]);
    const gateCount = settings.size + 1;
    const gates = [];
    const gateVertices = settings.walls ? wallLines.flat() : null;
    for (let g = 0; g < gateCount; g++) {
      const angle = (g / gateCount) * Math.PI * 2 + R.range(-0.3, 0.3);
      const target = [centre.x + Math.cos(angle) * radius, centre.y + Math.sin(angle) * radius];
      let k;
      if (gateVertices) {
        const v = gateVertices
          .filter((p) => dry(p[0], p[1], 14))
          .sort(
            (a, b) =>
              Math.hypot(a[0] - target[0], a[1] - target[1]) -
              Math.hypot(b[0] - target[0], b[1] - target[1]),
          )[0];
        k = v ? key(v) : null;
      } else {
        k = vertexNear(target, (p) => dry(p[0], p[1], 14));
      }
      const p = k && vertices.get(k);
      if (p && gates.every((q) => Math.hypot(q.x - p[0], q.y - p[1]) > radius * 0.5)) {
        gates.push({
          id: "gate-" + (gates.length + 1),
          x: p[0],
          y: p[1],
          angle,
          key: k,
          open: !settings.walls,
        });
      }
    }
    // main roads: gate → market, and gate → out across the country
    const roadEdges = new Set();
    const roads = [];
    gates.forEach((gate) => {
      const inbound = shortestPath(graph, gate.key, marketVertex);
      const reach = Math.max(W, H);
      const edgePoint = [
        clamp(gate.x + Math.cos(gate.angle) * reach, -70, W + 70),
        clamp(gate.y + Math.sin(gate.angle) * reach, -70, H + 70),
      ];
      const outbound = shortestPath(
        graph,
        gate.key,
        vertexNear(edgePoint, (p) => dry(p[0], p[1], 4)),
      );
      [inbound, outbound].forEach((path) => {
        if (path) {
          path.forEach((e) => roadEdges.add(e));
          roads.push(path.map((e) => [e.a, e.b]));
        }
      });
    });
    const bridges = [];
    roadEdges.forEach((e) => {
      const mid = [(e.a[0] + e.b[0]) / 2, (e.a[1] + e.b[1]) / 2];
      const inSea = water.coastY && mid[1] > water.coastY(mid[0]);
      if (water.river && !dry(mid[0], mid[1], 0) && !inSea) {
        bridges.push([e.a, e.b]);
      }
    });
    // streets: every other edge touching the city on dry ground
    const streets = [];
    edges.forEach((e) => {
      if (roadEdges.has(e) || wallEdges.has(e)) {
        return;
      }
      if (e.patches.some(isCity) && e.patches.every((i) => !patches[i].water)) {
        streets.push([e.a, e.b]);
      }
    });
    // buildings, lot by lot
    const nearWall = (x, y) => wallLines.some((line) => distToPolyline(x, y, line) < 7);
    const buildings = [];
    districts.forEach((district) => {
      const info = city.DISTRICTS[district.type];
      const g = (state.gen && state.gen[district.id]) || { coast: 0, terrain: 0 };
      const DR = A9.Rand([state.seed, district.id, "streets", g.terrain]);
      district.buildingCount = 0;
      district.patches.forEach((i) => {
        const patch = patches[i];
        if (!info.lot[1] || patch.poly.length < 3) {
          return;
        }
        const block = inset(patch.poly, 3.4);
        if (!block) {
          return;
        }
        const lots = [];
        if (district.type === "temple") {
          lots.push(inset(block, Math.sqrt(area(block)) * 0.18) || block);
        } else {
          splitLots(DR, block, info.lot[0], info.lot[1], 0, lots);
        }
        lots.forEach((lot) => {
          if (DR.next() < (district.type === "patrician" ? 0.16 : 0.06)) {
            return; // courtyards and yards
          }
          const building = inset(lot, district.type === "patrician" ? 1.6 : 0.9);
          if (!building || area(building) < 22) {
            return;
          }
          const [cx, cy] = centroid(building);
          if (!dry(cx, cy, 3) || nearWall(cx, cy)) {
            return;
          }
          buildings.push({ poly: building, district: district.id, type: district.type });
          district.buildingCount++;
        });
      });
    });
    // suburbs along the roads outside the wall, and fields beyond
    const suburbs = [];
    const fields = [];
    const roadPatchSet = new Set();
    roadEdges.forEach((e) => e.patches.forEach((i) => roadPatchSet.add(i)));
    patches.forEach((p) => {
      if (p.inCity || p.water || p.poly.length < 3) {
        return;
      }
      if (p.d < radius * 1.45 && roadPatchSet.has(p.index)) {
        suburbs.push(p.index);
        const block = inset(p.poly, 3.4);
        if (block) {
          const lots = [];
          splitLots(A9.Rand([state.seed, p.index, "suburb"]), block, 180, 360, 0, lots);
          lots
            .filter((_, k) => k % 2 === 0)
            .forEach((lot) => {
              const building = inset(lot, 1.2);
              if (building && area(building) > 26 && dry(...centroid(building), 3)) {
                buildings.push({ poly: building, district: null, type: "suburb" });
              }
            });
        }
      } else if (p.d < radius * 2.6) {
        fields.push({
          poly: p.poly,
          angle: A9.Rand([state.seed, p.index, "field"]).range(0, Math.PI),
          shade: (p.index * 7919) % 5,
        });
      }
    });
    const towers = [];
    wallLines.forEach((line) => {
      let run = 0;
      for (let i = 0; i < line.length; i++) {
        run += i ? Math.hypot(line[i][0] - line[i - 1][0], line[i][1] - line[i - 1][1]) : 0;
        if (i === 0 || run > 46) {
          run = 0;
          if (!gates.some((g) => Math.hypot(g.x - line[i][0], g.y - line[i][1]) < 10)) {
            towers.push(line[i]);
          }
        }
      }
    });
    // the square the main roads meet at is drawn either way, but named only in an invented city
    const landmarks = (
      settings.fromRecords
        ? []
        : [
            {
              id: "market",
              name: "the Market",
              type: "market",
              x: marketDistrict.centre.x,
              y: marketDistrict.centre.y,
            },
          ]
    )
      .concat(
        districts
          .filter((d) => d.type === "citadel" || d.type === "temple")
          .map((d) => ({ id: d.id, name: d.name, type: d.type, x: d.centre.x, y: d.centre.y })),
      )
      .concat(
        gates.map((g) => ({
          id: g.id,
          name: compass(g.angle) + " Gate",
          type: "gate",
          x: g.x,
          y: g.y,
        })),
      );
    // places the records put inside the city, each in a ward on its stated side, clear of the market
    const taken = new Set(marketDistrict.patches);
    settings.places.forEach((place) => {
      if (districts.some(d => d.entry === place.entry)) return;
      const ward = wardOnSide(layout, marketDistrict, place, taken, mirrored);
      if (ward) {
        taken.add(ward.index);
        landmarks.push({
          id: "place-" + place.entry,
          name: place.name,
          type: "place",
          entry: place.entry,
          x: ward.site[0],
          y: ward.site[1],
        });
      }
    });
    const coast = water.coastY
      ? Array.from({ length: 80 }, (_, i) => {
          const x = -80 + (i / 79) * (W + 160);
          return [x, water.coastY(x)];
        })
      : null;
    // the sea as a shape of its own, so a city turned to face north still fills the right side
    const sea = coast && coast.concat([[W + 80, H + 80], [-80, H + 80]]);
    return {
      kind: "city",
      seed: state.seed,
      built: Date.now(),
      centre,
      radius,
      settings,
      water: { river: water.river, coast, sea },
      patches: patches.map((p) => ({
        poly: p.poly,
        district: p.district || null,
        inCity: p.inCity,
        water: p.water,
      })),
      districts,
      wall: { lines: wallLines, towers },
      gates,
      roads,
      bridges,
      streets,
      buildings,
      suburbs,
      fields,
      landmarks,
      timing: performance.now() - t0,
    };
  }

  city.geometry = { area, centroid, inset, clip };
  A9.gen.city = city;
})((window.A9 = window.A9 || {}));
