/* generator.landmass — surface landmasses built from their definitions.
 *
 * A landmass definition (anchors.landmasses) has a role. This file builds the roles that
 * draw land onto a realm's grid:
 *   supercontinent, continent   lobes + promontories + gulfs, with relief and a climate
 *   island                      one small capsule island
 *   fragments                   a disk shattered into tilted slabs (Voronoi cells)
 *   polar-band                  a band along the north or south edge of the map
 *   seam-continent              one continent that wraps across the top and bottom edges
 * Island families, landmarks and aerial isles are built in generator.islands.js.
 *
 * A continent may list `bridges: [{from: [x, y], to: [x, y], width}]`: narrow necks of its own land
 * that reach toward another landmass.
 *
 * Shape is data (`shape`: a named preset plus overrides), relief is data (`relief`:
 * mountain ranges, hand-placed ridges, plateaus, a shielded basin, volcano belts, a ring of ridges) and
 * biomes are data (`climate`, see generator.climate.js). Nothing here names a world. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const { clamp, smooth, lerp } = A9;
  const generator = A9.gen;
  const {
    Landmass,
    SegList,
    buildContinent,
    mkRange,
    walkInside,
    samplePointInside,
    computeBBox,
    promontory,
    polyDist,
    seeds,
  } = generator.parts;

  const span = (R, value) => (Array.isArray(value) ? R.range(value[0], value[1]) : value);
  const spanInt = (R, value) => (Array.isArray(value) ? R.int(value[0], value[1]) : value);

  // ---------------- shape ----------------
  // Named starting points for a continent's skeleton; a definition overrides any field.
  const SHAPE_PRESETS = {
    supercontinent: {
      lobes: 9,
      lobeSpreadX: 1,
      lobeSpreadY: 1,
      lobeR: [160, 250],
      spineR: 200,
      prom: 8,
      promLen: [200, 420],
      promR: [75, 120],
      gulfs: 6,
      gulfR: [70, 150],
      rifts: 1,
      coastAmp: 34,
      warpAmp: 62,
      coastScale: 165,
      warpScale: 300,
      baseElev: 0.15,
      hillAmp: 0.13,
      inland: 180,
      cliffBias: 0.18,
    },
    continent: {
      lobes: 6,
      lobeSpreadX: 1,
      lobeSpreadY: 0.8,
      lobeR: [60, 90],
      spineR: 78,
      prom: 6,
      promLen: [90, 170],
      promR: [30, 46],
      gulfs: 4,
      gulfR: [40, 85],
      rifts: 0,
      coastAmp: 26,
      warpAmp: 42,
      coastScale: 110,
      warpScale: 210,
      baseElev: 0.12,
      hillAmp: 0.12,
      inland: 120,
      cliffBias: 0.42,
    },
    island: {
      reach: [16, 18],
      radii: [0.75, 0.5],
      bite: 12,
      coastAmp: 7,
      warpAmp: 10,
      coastScale: 30,
      warpScale: 60,
      baseElev: 0.15,
      hillAmp: 0.2,
      inland: 30,
      cliffBias: 0.6,
    },
    seam: {
      lobes: 9,
      lobeJitter: 25,
      lobeY: 45,
      extraDisks: 6,
      promontories: 8,
      inlets: 26,
      coastAmp: 26,
      warpAmp: 48,
      coastScale: 120,
      warpScale: 240,
      baseElev: 0.16,
      hillAmp: 0.14,
      inland: 130,
      cliffBias: 0.55,
    },
  };
  function resolveShape(shape, fallbackPreset) {
    const spec = shape || {};
    const preset = SHAPE_PRESETS[spec.preset || fallbackPreset];
    if (!preset) {
      throw new Error("Unknown shape preset: " + spec.preset);
    }
    const cfg = Object.assign({}, preset, spec);
    cfg.coastFreq = 1 / cfg.coastScale;
    cfg.warpFreq = 1 / cfg.warpScale;
    return cfg;
  }
  generator.shapePresets = Object.keys(SHAPE_PRESETS);

  // ---------------- relief ----------------
  function buildRanges(L, groups) {
    const R = L.Rt,
      a = L.anchor,
      rel = L.params.relief;
    const out = [];
    groups.forEach((group) => {
      const count = spanInt(R, group.count);
      const start = group.start || { type: "inside", within: 0.8 };
      for (let i = 0; i < count; i++) {
        let from;
        let heading;
        switch (start.type) {
          case "inside": {
            from = samplePointInside(
              R,
              L,
              a.x,
              a.y,
              a.rx * start.within,
              a.ry * start.within,
              group.startInside === undefined ? 90 : group.startInside,
            );
            heading = R.range(0, Math.PI * 2);
            break;
          }
          case "band": {
            from = [
              a.x + R.range(start.x[0], start.x[1]) * a.halfSpanX,
              R.range(start.y[0], start.y[1]),
            ];
            heading = R.range(-0.5, 0.5) + (R.next() < 0.5 ? Math.PI : 0);
            break;
          }
          default:
            throw new Error("Unknown range start: " + start.type);
        }
        const points = walkInside(
          R,
          L,
          from,
          heading,
          spanInt(R, group.steps),
          span(R, group.stepLen),
          group.minInside === undefined ? 60 : group.minInside,
        );
        if (points.length >= 3) {
          out.push(
            mkRange(
              points,
              span(R, group.width),
              span(R, group.height) * rel,
              span(R, group.scale),
            ),
          );
        }
      }
    });
    return out;
  }

  function buildPlateaus(L, plateaus) {
    const R = L.Rt,
      a = L.anchor,
      rel = L.params.relief;
    return plateaus.map((plateau) => {
      const at = samplePointInside(
        R,
        L,
        a.x,
        a.y,
        a.rx * plateau.within,
        a.ry * plateau.within,
        plateau.minInside,
      );
      return {
        x: at[0],
        y: at[1],
        r: span(R, plateau.radius),
        h: plateau.height * rel,
        terrace: !!plateau.terrace,
      };
    });
  }

  // A basin in the south of a continent shielded on its north side by a horseshoe of mountains.
  // The divide runs just north of it; hills north of the divide are damped.
  function buildBasin(L, basin) {
    const R = L.Rt,
      a = L.anchor,
      rel = L.params.relief;
    const heart = {
      x: a.x + R.range(-basin.jitterX, basin.jitterX),
      y: a.y + a.ry * basin.at,
      r: span(R, basin.radius),
    };
    L.heart = heart;
    const shield = basin.shield;
    const arc = [];
    const from = (span(R, shield.from) * Math.PI) / 180,
      to = (span(R, shield.to) * Math.PI) / 180;
    for (let i = 0; i <= 10; i++) {
      const t = from + (to - from) * (i / 10);
      const radius = heart.r * R.range(0.95, 1.1) + 22;
      arc.push([heart.x + Math.cos(t) * radius * 1.3, heart.y + Math.sin(t) * radius]);
    }
    const ranges = [
      mkRange(arc, span(R, shield.width), span(R, shield.height) * rel, shield.scale),
    ];
    if (shield.spur) {
      const spur = walkInside(R, L, arc[1], Math.PI * 0.9, 4, 45, 30);
      if (spur.length > 2) {
        ranges.push(mkRange(spur, shield.spur.width, shield.spur.height * rel, shield.spur.scale));
      }
    }
    L.ranges = L.ranges.concat(ranges);
    L.divideY = heart.y - heart.r - 40;
    const damp = basin.damp === undefined ? 1 : basin.damp;
    L.hillScale = (y) => (y < L.divideY ? damp : 1);
  }

  // Belts of volcanoes: each belt is a ridge with cones along it. The influence of the cones
  // is baked onto a coarse grid (it is expensive per pixel) for the climate to read.
  function buildVolcanoBelts(L, spec) {
    const R = L.Rt,
      a = L.anchor,
      rel = L.params.relief;
    const belts = [];
    const volcanoes = [];
    spec.belts.forEach((belt, b) => {
      // the identity of a volcanic landmass is canon, so retry with relaxed constraints
      // rather than ever skip a belt
      let points = [];
      for (let tries = 0; tries < 16 && points.length < 3; tries++) {
        const reach = 0.15 + tries * 0.05;
        const start = samplePointInside(
          R,
          L,
          a.x + belt.at[0] * a.rx * (1 - tries / 20),
          a.y + belt.at[1] * a.ry * (1 - tries / 20),
          a.rx * reach,
          a.ry * reach,
          Math.max(8, 30 - tries * 2),
        );
        points = walkInside(
          R,
          L,
          start,
          R.range(belt.heading[0], belt.heading[1]) + tries * 0.7,
          spanInt(R, spec.steps),
          span(R, spec.stepLen),
          Math.max(6, 30 - tries * 2),
        );
      }
      if (points.length < 3) {
        const c = samplePointInside(R, L, a.x, a.y, a.rx * 0.4, a.ry * 0.4, 20);
        const side = b ? 1 : -1;
        points = [
          [c[0] - 50, c[1] + side * 20],
          [c[0], c[1] + side * 30],
          [c[0] + 50, c[1] + side * 20],
        ];
      }
      belts.push(
        mkRange(points, span(R, spec.width), span(R, spec.height) * rel, spec.scale),
      );
      const smoothed = A9.catmull(points, false, 6);
      const cones = spanInt(R, spec.cones);
      for (let i = 0; i < cones; i++) {
        const p = A9.pointAlong(smoothed, (i + 0.5) / cones + R.range(-0.06, 0.06), false);
        const big = i === 1 && R.next() < spec.bigChance;
        volcanoes.push({
          x: p.x + R.range(-10, 10),
          y: p.y + R.range(-10, 10),
          r: big ? R.range(36, 46) : R.range(18, 32),
          h: (big ? R.range(0.55, 0.7) : R.range(0.5, 0.82)) * rel,
          cr: 0,
          cd: 0,
          gullies: R.int(9, 15),
          active: R.next() < spec.activeChance,
          caldera: big,
        });
      }
    });
    volcanoes.forEach((v) => {
      if (v.caldera) {
        v.cr = v.r * 0.42;
        v.cd = 0.7;
      } else if (R.next() < spec.craterChance) {
        v.cr = v.r * 0.18;
        v.cd = 0.45;
      }
    });
    L.ranges = L.ranges.concat(belts);
    L.volcanoes = volcanoes;
    L.belts = belts;
    const bb = L.bbox,
      cell = 4;
    const gw = Math.ceil((bb[2] - bb[0]) / cell) + 2,
      gh = Math.ceil((bb[3] - bb[1]) / cell) + 2;
    const influence = new Float32Array(gw * gh),
      active = new Float32Array(gw * gh);
    for (let j = 0; j < gh; j++) {
      for (let i = 0; i < gw; i++) {
        const x = bb[0] + i * cell,
          y = bb[1] + j * cell;
        let strongest = 0,
          activest = 0;
        for (const v of volcanoes) {
          const d = Math.hypot(x - v.x, y - v.y);
          strongest = Math.max(strongest, Math.exp(-(d / (v.r * 1.25)) * (d / (v.r * 1.25))));
          if (v.active) {
            activest = Math.max(activest, Math.exp(-(d / (v.r * 0.9)) * (d / (v.r * 0.9))));
          }
        }
        for (const belt of belts) {
          const d = polyDist(x, y, belt.seg);
          strongest = Math.max(strongest, 0.75 * Math.exp(-(d / 34) * (d / 34)));
        }
        influence[j * gw + i] = strongest;
        active[j * gw + i] = activest;
      }
    }
    L.vgrid = { x0: bb[0], y0: bb[1], cell: cell, w: gw, h: gh, v: influence, a: active };
  }

  // Hand-placed ridges: each is a polyline of map points with its own width and height.
  function buildRidges(L, ridges) {
    const rel = L.params.relief;
    return ridges.map((ridge) =>
      mkRange(ridge.path, ridge.width, ridge.height * rel, ridge.scale || 70),
    );
  }

  // Seas inside a continent: elliptical water bodies carved out of the landmass's field.
  // The shore is roughened by noise from the landmass's own seed, so a regeneration moves it.
  function carveInlandSeas(L, seas) {
    const baseField = L.F;
    const noise = L.nC;
    L.F = function (x, y, oct) {
      let f = baseField.call(this, x, y, oct);
      for (let k = 0; k < seas.length; k++) {
        const sea = seas[k];
        const roughness = 1 + sea.shore * noise.fbm(x / 70 + k * 7, y / 70, 2);
        const e = Math.hypot((x - sea.at[0]) / sea.rx, (y - sea.at[1]) / sea.ry) * roughness;
        const size = Math.min(sea.rx, sea.ry);
        const water = (e - 1) * size;
        // An inland sea needs an unbroken shore even when the procedural coastline recedes.
        if (sea.enclosed && e < 1.24) {
          f = Math.max(f, (1.24 - e) * size);
        }
        if (water < f) {
          f = water;
        }
      }
      return f;
    };
    L.inlandSeas = seas;
  }

  function applyRelief(L, relief) {
    L.ranges = [];
    if (relief.ranges) {
      L.ranges = buildRanges(L, relief.ranges);
    }
    if (relief.ridges) {
      L.ranges = L.ranges.concat(buildRidges(L, relief.ridges));
    }
    if (relief.plateaus) {
      L.plateaus = buildPlateaus(L, relief.plateaus);
      L.terraceZone = L.plateaus.find((plateau) => plateau.terrace);
    }
    if (relief.basin) {
      buildBasin(L, relief.basin);
    }
    if (relief.volcanoBelts) {
      buildVolcanoBelts(L, relief.volcanoBelts);
    }
  }

  // ---------------- climate setup ----------------
  // The dry side of a continent (and the wet side opposite it), then the biome rules.
  function applyClimate(L, climate) {
    const R = L.Rt,
      a = L.anchor;
    if (climate.arid) {
      const bearing = span(R, climate.arid.bearing) * Math.PI;
      L.arid = {
        x: a.x + Math.cos(bearing) * a.rx * 0.95,
        y: a.y + Math.sin(bearing) * a.ry * 0.95,
        r: climate.arid.reach,
      };
      L.wetSide = {
        x: a.x + Math.cos(bearing + Math.PI) * a.rx,
        y: a.y + Math.sin(bearing + Math.PI) * a.ry,
      };
    }
    generator.climate.compile(L, climate);
  }

  // ---------------- roles ----------------
  // A high divide and its shorter offshoots leave connected lowlands between
  // the ranges. Hand-drawn relief retains its position and its own seed stream.
  function naturalRelief(L) {
    const { x, y, rx, ry } = L.anchor;
    const width = Math.min(rx, ry);
    const R = L.Rt;
    const angle = (rx > ry ? 0 : Math.PI / 2) + R.range(-0.9, 0.9);
    const length = Math.min(1.13 * width, Math.max(rx, ry) * 0.84);
    const across = R.range(-0.29, 0.29);
    const spine = [];
    for (let i = -4; i <= 4; i++) {
      const along = length * i / 4;
      const offset = width * (across + R.range(-0.135, 0.135));
      spine.push([
        x + Math.cos(angle) * along - Math.sin(angle) * offset,
        y + Math.sin(angle) * along + Math.cos(angle) * offset,
      ]);
    }
    const relief = L.params.relief;
    const scale = clamp(width * 0.115, 11, 43);
    L.ranges.push(mkRange(spine, scale, 0.62 * relief, scale * 2.2));
    for (let i = 1; i < spine.length - 1; i++) {
      const heading = angle + R.sign() * R.range(0.52, 1.45);
      const branch = walkInside(R, L, spine[i], heading, 5, scale * 0.82, 9);
      if (branch.length > 2) {
        L.ranges.push(mkRange(branch, scale * 0.47, R.range(0.18, 0.44) * relief, scale * 1.32));
      }
    }
    L.naturalRelief = true;
    const base = L.elev.bind(L);
    L.elev = (px, py, F, oct) => {
      const altitude = base(px, py, F, oct);
      const crags = L.nT.ridged(px / 39, py / 39, Math.min(5, oct));
      const undulation = L.nT.fbm(px / 93, py / 101, 3);
      const folds = 0.12 * undulation + (0.08 + altitude * 0.21) * (crags - 0.46);
      return Math.max(0.005, altitude + smooth(0, 21, F) * folds * relief);
    };
    // F is still the same signed field used by placement, editing and picking.
    // Shorter waves add rocky outcrops only near the coast. Protected cores,
    // sea entrances and explicitly enclosed lakes are applied afterwards.
    const coast = L.F.bind(L);
    L.F = (px, py, oct) => {
      const f = coast(px, py, oct);
      if (Math.abs(f) > 22) return f;
      const rough = L.nW.n2(px / 96, py / 109);
      const reach = Math.min(13, width * 0.065) * (1 + 0.56 * rough);
      return f + reach * smooth(22, 3, Math.abs(f)) * L.nC.fbm(px / 35, py / 31, Math.min(oct, 5));
    };
  }

  function buildContinentRole(state, def) {
    const L = buildContinent(
      state,
      def.id,
      Object.assign(resolveShape(def.shape, def.role), { bridges: def.bridges, terrainRegions: def.terrainRegions }),
      A9.anchors.get(state, def.id),
      def.realm,
    );
    L.role = def.role;
    applyRelief(L, def.relief || {});
    if (def.naturalRelief && L.role === "continent") naturalRelief(L);
    applyClimate(L, def.climate);
    if (def.inlandSeas) {
      carveInlandSeas(
        L,
        def.inlandSeas.map((sea) => ({ shore: 0.12, ...sea })),
      );
    }
    return L;
  }

  function buildIslandRole(state, def) {
    const a = A9.anchors.get(state, def.id);
    const cfg = resolveShape(def.shape, "island");
    const sd = seeds(state, def.region || def.id);
    const R = A9.Rand([state.seed, def.id, "coast", sd.coast]);
    const segs = new SegList();
    if (def.role === "cavern") {
      for (const {at: [cx, cy], r} of def.footprints) {
        for (let arm = 0; arm < 6; arm++) {
          const angle = arm * Math.PI / 3 + R.range(-0.35, 0.35);
          const reach = r * R.range(0.46, 0.91);
          segs.cap(cx, cy, r * 0.57, cx + Math.cos(angle) * reach,
            cy + Math.sin(angle) * reach * 0.8, r * R.range(0.19, 0.4));
        }
      }
    } else {
      const heading = R.range(0, Math.PI);
      segs.cap(
        a.x - Math.cos(heading) * cfg.reach[0],
        a.y - Math.sin(heading) * cfg.reach[0],
        a.r * cfg.radii[0],
        a.x + Math.cos(heading) * cfg.reach[1],
        a.y + Math.sin(heading) * cfg.reach[1],
        a.r * cfg.radii[1],
      );
    }
    const L = new Landmass({
      id: def.id,
      realm: def.realm,
      kind: def.id,
      role: def.role,
      segs: segs.f32(),
      cuts: new Float32Array([a.x + R.range(-8, 8), a.y + a.r * 0.7, cfg.bite, 1]),
      coastAmp: cfg.coastAmp,
      warpAmp: cfg.warpAmp,
      coastFreq: cfg.coastFreq,
      warpFreq: cfg.warpFreq,
      nW: new A9.Noise(A9.hashStr(state.seed + def.id + "W" + sd.coast)),
      nC: new A9.Noise(A9.hashStr(state.seed + def.id + "C" + sd.coast)),
      nT: new A9.Noise(A9.hashStr(state.seed + def.id + "T")),
      baseElev: cfg.baseElev,
      hillAmp: cfg.hillAmp,
      inland: cfg.inland,
      cliffBias: cfg.cliffBias,
      anchor: a,
      params: sd.p,
    });
    L.bbox = computeBBox(L, 20);
    L.bake(def.role === "cavern" ? 7 : 3);
    L.Rt = R;
    L.ranges = [];
    if (def.inlandSeas) carveInlandSeas(L, def.inlandSeas.map(sea => ({shore: 0.12, ...sea})));
    generator.climate.compile(L, def.climate);
    return L;
  }

  // Voronoi cells of a disk, each inset, rotated and pushed outward: a landmass that broke up.
  function buildFragmentsRole(state, def) {
    const a = A9.anchors.get(state, def.id);
    const sd = seeds(state, def.id);
    const spec = Object.assign(
      {
        pieces: 24,
        spacing: 0.26,
        rimWobble: 0.14,
        scatter: [5, 22],
        scatterJitter: 8,
        rotation: 0.22,
        inset: [2.5, 5.5],
        debris: 34,
        strata: 14,
      },
      def.fragments,
    );
    const R = A9.Rand([state.seed, def.id, "coast", sd.coast]);
    const Rt = A9.Rand([state.seed, def.id, "terrain", sd.terrain]);
    const nC = new A9.Noise(A9.hashStr(state.seed + def.id + "C" + sd.coast));
    const nT = new A9.Noise(A9.hashStr(state.seed + def.id + "T" + sd.terrain));
    const radius = a.r;
    const rim = [];
    for (let i = 0; i < 48; i++) {
      const t = (i / 48) * Math.PI * 2;
      const rr = radius * (0.92 + spec.rimWobble * nC.fbm(Math.cos(t) * 2, Math.sin(t) * 2, 3));
      rim.push([Math.cos(t) * rr, Math.sin(t) * rr]);
    }
    const sites = [];
    for (let tries = 0; tries < 900 && sites.length < spec.pieces; tries++) {
      const t = R.range(0, Math.PI * 2),
        rr = radius * Math.sqrt(R.next()) * 0.96;
      const p = [Math.cos(t) * rr, Math.sin(t) * rr];
      if (sites.every((q) => Math.hypot(q[0] - p[0], q[1] - p[1]) > radius * spec.spacing)) {
        sites.push(p);
      }
    }
    // keep the half-plane n·p <= c of a polygon
    function clip(poly, nx, ny, c) {
      const out = [];
      for (let i = 0; i < poly.length; i++) {
        const P = poly[i],
          Q = poly[(i + 1) % poly.length];
        const dp = nx * P[0] + ny * P[1] - c,
          dq = nx * Q[0] + ny * Q[1] - c;
        if (dp <= 0) {
          out.push(P);
        }
        if (dp < 0 !== dq < 0) {
          const t = dp / (dp - dq);
          out.push([P[0] + (Q[0] - P[0]) * t, P[1] + (Q[1] - P[1]) * t]);
        }
      }
      return out;
    }
    const frags = [];
    sites.forEach((p, i) => {
      let poly = rim.slice();
      sites.forEach((q, j) => {
        if (i === j) {
          return;
        }
        const nx = q[0] - p[0],
          ny = q[1] - p[1];
        const mx = (p[0] + q[0]) / 2,
          my = (p[1] + q[1]) / 2;
        poly = clip(poly, nx, ny, nx * mx + ny * my);
      });
      if (poly.length < 3) {
        return;
      }
      const cx = poly.reduce((s, v) => s + v[0], 0) / poly.length,
        cy = poly.reduce((s, v) => s + v[1], 0) / poly.length;
      const dist = Math.hypot(cx, cy);
      // pieces scatter outward and rotate: the signature of a break-up
      const push = spec.scatter[0] + spec.scatter[1] * (dist / radius) + R.range(0, spec.scatterJitter);
      const ux = dist > 0 ? cx / dist : 0,
        uy = dist > 0 ? cy / dist : 0;
      const rot = R.range(-spec.rotation, spec.rotation);
      const tx = a.x + cx + ux * push,
        ty = a.y + cy + uy * push;
      const cr = Math.cos(rot),
        sr = Math.sin(rot);
      const worldPoly = poly.map((v) => {
        const lx = v[0] - cx,
          ly = v[1] - cy;
        return [tx + lx * cr - ly * sr, ty + lx * sr + ly * cr];
      });
      const tilt = Rt.range(0, Math.PI * 2);
      frags.push({
        poly: worldPoly,
        c: [tx, ty],
        inset: R.range(spec.inset[0], spec.inset[1]),
        tiltX: Math.cos(tilt),
        tiltY: Math.sin(tilt),
        tiltH: Rt.range(0.12, 0.34),
        base: Rt.range(0.05, 0.14),
      });
    });
    const debris = [];
    for (let i = 0; i < spec.debris; i++) {
      const t = R.range(0, Math.PI * 2),
        rr = radius * R.range(1.05, 1.75);
      debris.push([a.x + Math.cos(t) * rr, a.y + Math.sin(t) * rr, R.range(1.2, 3.6)]);
    }
    // edge normals for the signed distance, and a padded box per piece
    frags.forEach((f) => {
      const edges = [];
      const P = f.poly;
      let area = 0;
      for (let i = 0; i < P.length; i++) {
        const p = P[i],
          q = P[(i + 1) % P.length];
        area += p[0] * q[1] - q[0] * p[1];
      }
      const sign = area > 0 ? 1 : -1;
      for (let i = 0; i < P.length; i++) {
        const p = P[i],
          q = P[(i + 1) % P.length];
        let nx = (q[1] - p[1]) * sign,
          ny = -(q[0] - p[0]) * sign;
        const length = Math.hypot(nx, ny) || 1;
        nx /= length;
        ny /= length;
        edges.push(nx, ny, nx * p[0] + ny * p[1]);
      }
      f.edges = new Float32Array(edges);
      let x0 = 1e9,
        y0 = 1e9,
        x1 = -1e9,
        y1 = -1e9;
      P.forEach((v) => {
        x0 = Math.min(x0, v[0]);
        y0 = Math.min(y0, v[1]);
        x1 = Math.max(x1, v[0]);
        y1 = Math.max(y1, v[1]);
      });
      f.bb = [x0 - 12, y0 - 12, x1 + 12, y1 + 12];
    });
    const L = new Landmass({
      id: def.id,
      realm: def.realm,
      kind: def.id,
      role: def.role,
      nC: nC,
      nT: nT,
      anchor: a,
      params: sd.p,
      coastAmp: 4,
      warpAmp: 0,
    });
    L.frags = frags;
    L.debris = debris;
    L.rim = rim.map((v) => [a.x + v[0], a.y + v[1]]);
    L.ranges = [];
    const reach = radius * 2.1 + 40;
    L.bbox = [a.x - reach, a.y - reach, a.x + reach, a.y + reach];
    // the signed distance to the nearest piece edge, over pieces whose box holds the point
    const nearestPiece = (x, y, pad) => {
      let best = null,
        bestValue = -1e9;
      for (let k = 0; k < frags.length; k++) {
        const f = frags[k];
        if (x < f.bb[0] - pad || x > f.bb[2] + pad || y < f.bb[1] - pad || y > f.bb[3] + pad) {
          continue;
        }
        const edges = f.edges;
        let sd2 = -1e9;
        for (let j = 0; j < edges.length; j += 3) {
          const v = edges[j] * x + edges[j + 1] * y - edges[j + 2];
          if (v > sd2) {
            sd2 = v;
          }
        }
        const value = -sd2 - (pad ? f.inset : 0);
        if (value > bestValue) {
          bestValue = value;
          best = f;
        }
      }
      return { piece: best, value: bestValue };
    };
    L.fieldFn = function (x, y, oct) {
      let { value: best } = nearestPiece(x, y, 30);
      for (let k = 0; k < debris.length; k++) {
        const d = debris[k];
        const v = d[2] - Math.hypot(x - d[0], y - d[1]);
        if (v > best) {
          best = v;
        }
      }
      if (best < -60) {
        return Math.max(best, -400);
      }
      return best + 2.2 * nC.fbm(x / 9, y / 9, Math.min(oct, 6) - 1);
    };
    L.elevFn = function (x, y, F) {
      const { piece: f } = nearestPiece(x, y, 0);
      if (!f) {
        return 0.08 * smooth(0, 2, F);
      }
      const lx = (x - f.c[0]) / radius,
        ly = (y - f.c[1]) / radius;
      const tilt = clamp(0.5 + (lx * f.tiltX + ly * f.tiltY) * 1.6, 0, 1);
      let h = f.base + f.tiltH * tilt + 0.05 * nT.fbm(x / 14, y / 14, 4);
      // strata steps on the up-tilted side
      h = lerp(h, Math.floor(h * spec.strata) / spec.strata, 0.35);
      return h * smooth(0, 2.2 + 3 * (1 - tilt), F);
    };
    generator.climate.compile(L, def.climate);
    return L;
  }

  // A band along the north or south edge of the map, with its own coast character.
  function buildPolarRole(state, def) {
    const north = def.edge === "north";
    if (!north && def.edge !== "south") {
      throw new Error("Polar band " + def.id + " needs an edge of north or south.");
    }
    const a = A9.anchors.get(state, def.id);
    const sd = seeds(state, def.id);
    const nC = new A9.Noise(A9.hashStr([state.seed, def.id, "cn", sd.coast].join("|")));
    const nW = new A9.Noise(A9.hashStr([state.seed, def.id, "warp", sd.coast].join("|")));
    const nT = new A9.Noise(A9.hashStr([state.seed, def.id, "tn", sd.terrain].join("|")));
    const polar = def.polar;
    const depth = a.depth;
    const rough = sd.p.roughness;
    const L = new Landmass({
      id: def.id,
      realm: def.realm,
      kind: def.id,
      role: def.role,
      nC: nC,
      nW: nW,
      nT: nT,
      anchor: a,
      params: sd.p,
    });
    L.ranges = [];
    L.bbox = north
      ? [-10, -10, W + 10, depth * 1.6 + 170]
      : [-10, H - depth * 1.6 - 170, W + 10, H + 10];
    const maxReach = depth * 1.6 + 60 + 50 + 40 * rough;
    L.fieldFn = function (x, y, oct) {
      const edgeDist = north ? y : H - y;
      if (edgeDist > maxReach) {
        return maxReach - edgeDist;
      }
      const wx = x + polar.warp * nW.fbm(x / 170, y / 170, 3),
        wy = edgeDist + polar.warp * nW.fbm(x / 170 + 9, y / 170, 3);
      const local = depth * (1 + 0.55 * nC.fbm(wx / 520, 3.3, 3)) + polar.wobble * nC.fbm(wx / 160, 7.1, 3);
      const v = local - wy;
      if (v < -150) {
        return v;
      }
      const amp = polar.amp * rough;
      // estuaries shred the edge; without them the shore is long and smooth
      const shredded = polar.estuaries
        ? 22 * Math.max(0, nC.ridged(wx / 90, wy / 90, 3) - 0.55) * 3
        : 0;
      return v + amp * nC.fbm(wx / polar.scale, wy / polar.scale, oct) - shredded;
    };
    const relief = def.elevation;
    L.elevFn = function (x, y, F) {
      let h = relief.base + relief.variation * (0.5 + 0.5 * nT.fbm(x / relief.scale, y / relief.scale, relief.oct));
      if (relief.mesas) {
        const m = nT.fbm(x / relief.mesas.scale + relief.mesas.off[0], y / relief.mesas.scale, 3);
        if (m > relief.mesas.threshold) {
          h +=
            relief.mesas.rise * smooth(relief.mesas.threshold, relief.mesas.threshold + 0.08, m) +
            0.04 * nT.fbm(x / 20, y / 20, 2);
        }
      }
      return h * smooth(0, relief.fade, F);
    };
    generator.climate.compile(L, def.climate);
    return L;
  }

  // Inlet geometry lives in signed distance from the seam. Each cut has its
  // own meandering centreline, chamber and throat. Reserving the spine and
  // a strip between chambers keeps the enclosing land connected.
  function cutInlets(L, spec, random) {
    const { x: centre, halfSpanX, depth } = L.anchor;
    const side = spec.edge === "north" ? 1 : -1;
    const spacing = 2 * halfSpanX / spec.count;
    const reach = Math.min(depth, spacing);
    // Broad roots at the divides taper into independently hooked promontories.
    const arms = new SegList();
    const tips = [];
    for (let i = 0; i <= spec.count; i++) {
      const base = centre - halfSpanX + i * spacing;
      const hook = random.range(-0.23, 0.23) * reach;
      const length = random.range(0.86, 1.18) * depth;
      const path = [
        [base, depth * 0.36, reach * 0.38],
        [base - hook * 0.46, depth * 0.63, reach * 0.32],
        [base + hook * 0.12, depth * 0.71, reach * 0.34],
        [base + hook, length * 0.89, reach * 0.125],
        [base + hook * 0.7, length, reach * 0.035],
      ];
      arms.chain(path);
      tips.push(path);
    }
    const capes = new Landmass({ segs: arms.f32() });
    capes.bbox = [centre - halfSpanX - depth, -1, centre + halfSpanX + depth, depth * 1.4];
    capes.bake(4);
    const mouths = [];
    for (let i = 0; i < spec.count; i++) {
      const inlet = {
        x: centre + spacing * (i + 0.5 - spec.count / 2),
        bend: random.range(-0.165, 0.165) * spacing,
        sweep: random.range(-0.13, 0.13) * spacing,
        throat: random.range(0.047, 0.072) * spacing * (spec.narrow ? 1 : 1.8),
        width: random.range(0.19, 0.285) * spacing,
        head: random.range(0.14, 0.3) * depth,
        waist: random.range(0.43, 0.63) * depth,
        lean: random.range(-0.35, 0.35),
      };
      mouths.push(inlet);
      if (spec.ridges) {
        for (const bank of [-1, 1]) {
          const shore = inlet.x + bank * spacing * random.range(0.33, 0.41);
          const tip = tips[bank < 0 ? i : i + 1];
          const arm = [
            [shore - bank * spacing * 0.16 + inlet.bend, side * inlet.head * 0.66],
            [shore + inlet.bend * 0.58, side * depth * 0.38],
            [shore + bank * spacing * 0.035, side * inlet.waist],
            [shore - bank * spacing * 0.13, side * depth * 0.74],
            [tip[3][0] - bank * reach * 0.045, side * tip[3][1]],
            [tip[4][0], side * tip[4][1]],
          ];
          L.ranges.push(mkRange(arm, Math.min(spacing * 0.12, depth * 0.1),
            random.range(1, 1.48) * L.params.relief, spacing * 0.24));
        }
      }
    }
    const coast = L.F.bind(L);
    const opposite = (x, d, oct) => {
      const wrapped = side * d / 0.78;
      if (Math.abs(wrapped) >= H / 2) return -Math.abs(d);
      return coast(x, wrapped < 0 ? H + wrapped : wrapped, oct);
    };
    L.wrapBand = Math.min(H / 2, Math.max(L.wrapBand + L.warpAmp, depth * 1.3));
    L.F = function (x, y, oct) {
      const d = side * L.fy(y);
      if (d < -depth * 0.3) return opposite(x, d, oct);
      const offset = x - centre;
      const shoulder = Math.abs(offset) - halfSpanX;
      if (shoulder > depth * 0.45) return -shoulder;

      const weathering = L.nC.fbm(x / 72, d / 64, oct);
      const bend = L.nW.fbm(x / 141, d / 127, 3);
      const end = Math.max(0, shoulder) / (depth * 0.39);
      // The shore closes across the chamber before the arms taper away.
      // A lower, more broken shoreline leaves unenclosed cuts as open bays.
      const front = spec.enclosed
        ? depth * (0.83 + 0.12 * bend + 0.08 * weathering)
        : depth * (0.61 + 0.15 * bend + 0.105 * weathering);
      const taper = depth * end * end;
      const flank = halfSpanX + depth * 0.39 - Math.abs(offset) + 14 * weathering;
      const body = A9.smin(flank, front - d - taper, depth * 0.25);
      if (d < 0) {
        const spine = A9.smin(flank, depth * 0.3 + d, depth * 0.18);
        const ordinary = A9.smax(spine, opposite(x, d, oct), depth * 0.08);
        return lerp(body, ordinary, smooth(0, depth * 0.3, -d));
      }

      const arms = capes.shapeFast(x + 0.046 * reach * bend, d + 0.05 * depth * bend);
      const land = A9.smax(body, arms + 0.049 * reach * weathering, reach * 0.085);
      const index = Math.floor((offset + halfSpanX) / spacing);
      const inlet = mouths[index];
      if (!inlet) return land;
      const progress = smooth(inlet.head, depth * 0.81, d);
      const axis = inlet.x + inlet.bend * (1 - progress) + inlet.sweep * Math.sin(progress * Math.PI) + spacing * 0.07 * bend;
      const neck = smooth(inlet.waist, depth * 0.7, d);
      const spread = spec.enclosed ? lerp(inlet.width, inlet.throat, neck) : inlet.width;
      const width = spread * (1 + 0.42 * weathering) + Math.max(0, d - 0.88 * depth) * 0.45;
      // Round the blind end without pinching off the water on the way out.
      const back = d - inlet.head + 0.055 * depth * weathering + (x - axis) * inlet.lean;
      const channel = A9.smin(back, width - Math.abs(x - axis), Math.min(width, depth * 0.22));
      const divide = Math.abs(x - inlet.x) / spacing;
      const influence = smooth(0, inlet.head * 0.8, d) * smooth(0.5, 0.445, divide);
      return lerp(land, A9.smin(land, -channel, reach * 0.055), influence);
    };
  }

  // One continent across the seam: the field is evaluated in wrapped y so the top and bottom
  // edges are one coast. The body runs along the seam (y' = 0) with lobes bulging both ways.
  function buildSeamRole(state, def) {
    const a = A9.anchors.get(state, def.id);
    const cfg = resolveShape(def.shape, "seam");
    const sd = seeds(state, def.id);
    const R = A9.Rand([state.seed, def.id, "coast", sd.coast]);
    const Rt = A9.Rand([state.seed, def.id, "terrain", sd.terrain]);
    const segs = new SegList();
    const n = cfg.lobes;
    const body = [];
    for (let i = 0; i < n; i++) {
      const t = i / (n - 1);
      const x = a.x - a.halfSpanX + 2 * a.halfSpanX * t + R.range(-cfg.lobeJitter, cfg.lobeJitter);
      const y = R.range(-cfg.lobeY, cfg.lobeY);
      const r = a.depth * (0.55 + 0.55 * Math.sin(Math.PI * t)) * R.range(0.85, 1.12);
      body.push([x, y, r]);
    }
    segs.chain(body);
    for (let i = 0; i < cfg.extraDisks; i++) {
      const b = body[R.int(1, n - 2)];
      segs.disk(b[0] + R.range(-60, 60), R.range(-90, 90), R.range(90, 150));
    }
    for (let i = 0; i < Math.round(cfg.promontories * sd.p.promontories); i++) {
      const b = body[R.int(0, n - 1)];
      const side = i % 2 ? 1 : -1;
      const heading = side * (Math.PI / 2) + R.range(-0.9, 0.9);
      promontory(
        R,
        segs,
        b[0],
        side * b[2] * 0.6,
        heading,
        R.range(120, 230),
        R.range(34, 55),
        R.range(8, 16),
        [80, -480, W - 80, 480],
        0,
      );
    }
    // scalloped bites along both coasts
    const cuts = [];
    for (let i = 0; i < cfg.inlets; i++) {
      const t = R.next();
      const x = a.x - a.halfSpanX * 1.05 + 2.1 * a.halfSpanX * t;
      const side = R.sign();
      const r = R.range(26, 62);
      const bodyR = a.depth * (0.55 + 0.55 * Math.sin(Math.PI * clamp(t, 0, 1)));
      cuts.push(x, side * (bodyR * R.range(0.75, 1.05) + r * 0.35), r, 1);
    }
    const L = new Landmass({
      id: def.id,
      realm: def.realm,
      kind: def.id,
      role: def.role,
      wrapY: true,
      segs: segs.f32(),
      cuts: new Float32Array(cuts),
      coastAmp: cfg.coastAmp * sd.p.roughness,
      warpAmp: cfg.warpAmp,
      coastFreq: cfg.coastFreq,
      warpFreq: cfg.warpFreq,
      nW: new A9.Noise(A9.hashStr(state.seed + def.id + "W" + sd.coast)),
      nC: new A9.Noise(A9.hashStr(state.seed + def.id + "C" + sd.coast)),
      nT: new A9.Noise(A9.hashStr(state.seed + def.id + "T" + sd.terrain)),
      baseElev: cfg.baseElev,
      hillAmp: cfg.hillAmp * sd.p.relief,
      inland: cfg.inland,
      cliffBias: cfg.cliffBias,
      anchor: a,
      params: sd.p,
    });
    // the box spans the wrapped space, so it covers the top and bottom bands
    L.bbox = [0, -1, W, H + 1];
    L.wrapBand = 420;
    L.bake(6);
    L.Rt = Rt;
    L.ranges = [];
    if (def.inlets?.count > 0) cutInlets(L, def.inlets, R);
    const relief = def.relief || {};
    // a ring of ridges around the central hollow, then free-running ranges
    if (relief.ring) {
      const ringR = span(Rt, relief.ring.radius);
      const ring = [];
      for (let i = 0; i <= 14; i++) {
        const t = (i / 14) * Math.PI * 2;
        ring.push([a.x + Math.cos(t) * ringR * 1.5, Math.sin(t) * ringR]);
      }
      L.ranges.push(
        mkRange(ring, relief.ring.width, relief.ring.height * sd.p.relief, relief.ring.scale),
      );
      L.hollow = { x: a.x, y: 0, r: ringR * 0.8, test: ringR * 0.75 };
      L.plateaus = [{ x: a.x, y: 0, r: ringR * 0.85, h: -relief.ring.sink, terrace: false }];
    }
    if (relief.ranges) {
      L.ranges = L.ranges.concat(buildRanges(L, relief.ranges));
    }
    generator.climate.compile(L, def.climate);
    return L;
  }

  // Work in local coordinates aligned with the seaward bearing. Build two
  // connected headlands first, then cut the basin and its outlet together.
  // The island retains its own shoreline, climate, identity and edit target.
  function shelterIsland(mainland, island) {
    const { x, y, r } = island.anchor;
    const dx = x - mainland.anchor.x, dy = y - mainland.anchor.y;
    const reach = Math.hypot(dx, dy);
    if (reach < 3 * r) return;
    const ux = dx / reach, uy = dy / reach;
    const shores = new SegList();
    for (const side of [-1, 1]) {
      const arm = side > 0 ? 1.85 : 2.35;
      shores.chain([
        [-reach, 0, r * 1.65],
        [-2.3 * r, side * 1.85 * r, r * 1.88],
        [-0.47 * r, side * 2.83 * r, r * 1.52],
        [1.22 * r, side * 2.74 * r, r * 1.15],
        [arm * r, side * 1.95 * r, r * 0.61],
      ]);
    }
    const banks = new Landmass({ segs: shores.f32() });
    banks.bbox = [-reach - 3 * r, -6 * r, 4 * r, 6 * r];
    banks.bake(Math.max(1, r / 8));
    const land = mainland.F.bind(mainland);
    mainland.bbox = [
      Math.min(mainland.bbox[0], x - 6*r), Math.min(mainland.bbox[1], y - 6*r),
      Math.max(mainland.bbox[2], x + 6*r), Math.max(mainland.bbox[3], y + 6*r),
    ];
    mainland.F = function (px, py, oct) {
      const original = land(px, py, oct);
      const along = (px-x)*ux + (py-y)*uy;
      const across = (py-y)*ux - (px-x)*uy;
      if (Math.abs(across) > 6*r || along < -reach-2*r) return original;
      const weather = this.nC.fbm(px/r, py/r, oct);
      const turn = this.nW.fbm(px/(2*r), py/(2*r), 3);
      const bank = banks.shapeFast(along, across + 0.42*r*turn) + 0.5*r*weather;
      const coast = A9.smax(original, bank, 0.55*r);
      const basin = r * (2.32 + 0.26*weather) - Math.hypot(along*1.07, across);
      const channel = Math.min(along, r*(0.86 + 0.18*weather) - Math.abs(across - 0.48*r*turn));
      return A9.smin(coast, -A9.smax(basin, channel, 0.6*r), 0.25*r);
    };
    // The default capsule has a fixed reach. Bound its tips relative to the
    // basin and retain a connected centre even on a heavily eroded seed.
    const shore = island.F.bind(island);
    island.F = function (px, py, oct) {
      const d = Math.hypot(px-x, py-y);
      const contour = r * (1 + 0.22*this.nC.fbm(px/r, py/r, oct));
      const core = 0.74*contour - d;
      return A9.smin(A9.smax(shore(px,py,oct), core, r*0.36), 1.42*contour-d, r*0.25);
    };
  }

  // ---------------- entry points ----------------
  function buildSurfaceLandmass(state, def) {
    switch (def.role) {
      case "supercontinent":
      case "continent":
        return buildContinentRole(state, def);
      case "cavern":
      case "island":
        return buildIslandRole(state, def);
      case "fragments":
        return buildFragmentsRole(state, def);
      case "polar-band":
        return buildPolarRole(state, def);
      case "seam-continent":
        return buildSeamRole(state, def);
      default:
        throw new Error("Role " + def.role + " does not draw land onto a realm grid.");
    }
  }
  generator.SURFACE_ROLES = [
    "supercontinent",
    "continent",
    "island",
    "cavern",
    "fragments",
    "polar-band",
    "seam-continent",
  ];
  // The landmasses drawn onto a realm's grid, in the order the definition lists them.
  generator.buildSurface = function (state, realm) {
    const defs = A9.anchors
      .inRealm(realm)
      .filter((def) => generator.SURFACE_ROLES.includes(def.role));
    const masses = defs.map((def) => buildSurfaceLandmass(state, def));
    for (let i = 0; i < defs.length; i++) {
      for (const id of defs[i].bays || []) {
        shelterIsland(masses[i], masses.find(mass => mass.id === id));
      }
    }
    if (defs.some(def => def.role === "cavern")) {
      // Overlapping depth projections must not fill another cavern's sea.
      const seas = masses.flatMap(m => m.inlandSeas || []);
      for (const mass of masses) {
        const field = mass.F;
        const def = A9.anchors.landmass(mass.id);
        if (!def.footprints) continue;
        mass.F = function (x, y, oct) {
          for (const sea of seas) {
            if (this.inlandSeas?.includes(sea)) continue;
            if (Math.abs(x - sea.at[0]) < sea.rx * 1.2 && Math.abs(y - sea.at[1]) < sea.ry * 1.2 &&
              Math.hypot((x - sea.at[0])/sea.rx, (y - sea.at[1])/sea.ry) < 1.18) return -999;
          }
          const strength = field.call(this, x, y, oct);
          if (strength <= 0) return strength;
          // Smaller chambers remain visible over broad lower-depth projections.
          return strength * (def.uncharted ? 0.08 : 100 / def.anchor.r);
        };
      }
    }
    return generator.bakeRanges(masses);
  };
})((window.A9 = window.A9 || {}));
