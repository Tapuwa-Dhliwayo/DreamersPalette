/* generator — seeded, repeatable geography.
 *
 * Model: every landmass is a continuous signed field F(x, y) in world units
 * (F > 0 land, F < 0 open water; |F| ≈ distance to coast). Fields are built from
 *   • a skeleton of tapered capsules (core lobes + branching promontories),
 *   • subtractive cuts (gulfs, bays, inlets, rift gashes),
 *   • domain warping + multi-octave coastline noise whose amplitude itself
 *     varies regionally (rugged ria coasts vs smooth desert shores).
 * Because F is continuous, the renderer can re-evaluate it at any zoom with
 * more octaves — coastlines gain genuine detail instead of being upscaled.
 *
 * This file holds the shared pieces: the Landmass field, the biome table and the
 * skeleton helpers. How a landmass role is built from data lives in generator.landmass.js
 * (continents, islands, fragments, polar bands, seam continents) and generator.islands.js
 * (island archetypes and groups, aerial isles); biomes come from generator.climate.js.
 *
 * Seeds: rng(seed, regionId, 'coast'|'terrain', counter). Canon (identity, realm,
 * placement, hierarchy, topology) comes from anchors and is never randomised. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const { clamp, smooth, lerp, smin, smax } = A9;
  const generator = {};
  generator.RES = 0.5; // overview raster: px per world unit
  generator.SPRITE_RES = 1.25; // island sprites: px per world unit
  // Hydrology thresholds were tuned at 0.75 px per unit; cellScale keeps them the same
  // map distances and areas at any resolution.
  generator.cellScale = () => generator.RES / 0.75;
  generator.HYDRO_DOWN = 2; // hydrology grid = overview / 2

  // ---------------- biome table ----------------
  generator.BIOMES = [
    ["water", "#1b2529"],
    ["lake", "#4d7f86"],
    ["beach", "#d6c59a"],
    ["grazing belt", "#a7ad6f"],
    ["forest", "#4f6c47"],
    ["hills", "#8c915f"],
    ["mountains", "#877c6b"],
    ["high peaks", "#b3a793"],
    ["desert", "#d1ae78"],
    ["dune sea", "#dab47c"],
    ["open plains", "#bcb47b"],
    ["wildlands", "#8b9160"],
    ["heartland", "#6a985a"],
    ["basalt fields", "#5a4e48"],
    ["active lava", "#b4492b"],
    ["farmland", "#a9aa5f"],
    ["pastoral hills", "#93a263"],
    ["marsh", "#4f6d4c"],
    ["bog pools", "#2e4c47"],
    ["salt pan", "#e2dac6"],
    ["mesa country", "#ad7550"],
    ["Mountain-Mover terraces", "#a69b72"],
    ["fragment meadow", "#93a276"],
    ["fracture cliffs", "#9a8e7b"],
    ["heath", "#887a92"],
    ["violet forest", "#4c6667"],
    ["pale stone", "#b8adbf"],
    ["jungle", "#3e6c4b"],
    ["volcanic slopes", "#4d4747"],
    ["coral sand", "#e7d5b6"],
    ["chalk", "#d8cdae"],
    ["obsidian", "#2f2932"],
    ["lagoon", "#5db3ae"],
    ["tower stone", "#d7d1c1"],
    ["rose limestone", "#c4a396"],
    ["caldera lake", "#3f6f7a"],
    ["crystal ridge", "#c7b7db"],
    ["sage downs", "#8ea489"],
    ["ash plain", "#7d746c"],
    ["reef", "#8fc7bd"],
    // climate biomes for generated planets
    ["tundra", "#9aa592"],
    ["ice", "#e3ebee"],
    ["taiga", "#40594a"],
    ["savanna", "#c0b26c"],
  ];
  generator.BIO_RGB = generator.BIOMES.map((b) => A9.hexToRgb(b[1]));
  const BIOME = {
    WATER: 0,
    LAKE: 1,
    BEACH: 2,
    GRAZE: 3,
    FOREST: 4,
    HILLS: 5,
    MOUNT: 6,
    PEAK: 7,
    DESERT: 8,
    DUNES: 9,
    PLAINS: 10,
    WILD: 11,
    HEART: 12,
    BASALT: 13,
    LAVA: 14,
    FARM: 15,
    PASTORAL: 16,
    MARSH: 17,
    BOG: 18,
    SALT: 19,
    MESA: 20,
    TERRACE: 21,
    FRAG: 22,
    FCLIFF: 23,
    HEATH: 24,
    VFOREST: 25,
    PSTONE: 26,
    JUNGLE: 27,
    VSLOPE: 28,
    CORAL: 29,
    CHALK: 30,
    OBSID: 31,
    LAGOON: 32,
    TOWER: 33,
    ROSE: 34,
    CALDERA: 35,
    CRYSTAL: 36,
    SAGE: 37,
    ASH: 38,
    REEF: 39,
    TUNDRA: 40,
    ICE: 41,
    TAIGA: 42,
    SAVANNA: 43,
  };
  generator.BIO = BIOME;

  // ---------------- landmass ----------------
  function Landmass(o) {
    Object.assign(
      this,
      {
        wrapY: false,
        local: false,
        coastAmp: 30,
        warpAmp: 40,
        warpFreq: 1 / 260,
        coastFreq: 1 / 150,
        ruggedFreq: 1 / 750,
        baseElev: 0.16,
        hillAmp: 0.12,
        inland: 140,
        ranges: [],
        volcanoes: [],
        cliffBias: 0.25,
        segs: new Float32Array(0),
        cuts: new Float32Array(0),
        plateaus: [],
      },
      o,
    );
    this.nseg = this.segs.length / 6;
    this.ncut = this.cuts.length / 4;
  }
  Landmass.prototype.shape = function (x, y) {
    const s = this.segs;
    let v = -1e6;
    for (let k = 0; k < s.length; k += 6) {
      const ax = s[k],
        ay = s[k + 1],
        dx = s[k + 2] - ax,
        dy = s[k + 3] - ay;
      const L = dx * dx + dy * dy;
      let t = L > 0 ? ((x - ax) * dx + (y - ay) * dy) / L : 0;
      t = t < 0 ? 0 : t > 1 ? 1 : t;
      const qx = ax + t * dx - x,
        qy = ay + t * dy - y;
      const r = s[k + 4] + (s[k + 5] - s[k + 4]) * t;
      const val = r - Math.sqrt(qx * qx + qy * qy);
      if (val > v - 40) {
        v = smax(v, val, 26);
      }
    }
    const c = this.cuts;
    for (let k = 0; k < c.length; k += 4) {
      const ddx = x - c[k],
        ddy = y - c[k + 1];
      const dc = Math.sqrt(ddx * ddx + ddy * ddy) - c[k + 2];
      if (dc < v + 40) {
        v = smin(v, dc * c[k + 3], 24);
      }
    }
    return v;
  };

  // y in landmass frame (seam-wrapped for a seam continent)
  Landmass.prototype.fy = function (y) {
    if (!this.wrapY) {
      return y;
    }
    return y < H / 2 ? y : y - H;
  };

  // Bake the skeleton field onto a coarse grid: shape() is ~1-Lipschitz and smooth, so
  // bilinear sampling costs ~nothing and loses < 1 world unit; fine detail comes from noise.
  Landmass.prototype.bake = function (cell) {
    cell = cell || 5;
    const bb = this.bbox;
    const y0 = this.wrapY ? -this.wrapBand - 60 : bb[1],
      y1 = this.wrapY ? this.wrapBand + 60 : bb[3];
    const x0 = bb[0] - 60,
      x1 = bb[2] + 60;
    const w = Math.ceil((x1 - x0) / cell) + 2,
      h = Math.ceil((y1 - y0 - 0) / cell) + 2;
    const a = new Float32Array(w * h);
    for (let j = 0; j < h; j++) {
      for (let i = 0; i < w; i++) {
        a[j * w + i] = this.shape(x0 + i * cell, y0 + j * cell);
      }
    }
    this.sg = { x0: x0, y0: y0 - 60 * 0, cell: cell, w: w, h: h, a: a };
  };
  Landmass.prototype.shapeFast = function (x, y) {
    const g = this.sg;
    if (!g) {
      return this.shape(x, y);
    }
    const fx = (x - g.x0) / g.cell,
      fy = (y - g.y0) / g.cell;
    const i = Math.floor(fx),
      j = Math.floor(fy);
    if (i < 0 || j < 0 || i >= g.w - 1 || j >= g.h - 1) {
      return -1e6;
    }
    const tx = fx - i,
      ty = fy - j,
      a = g.a,
      w = g.w,
      k = j * w + i;
    return (
      (a[k] * (1 - tx) + a[k + 1] * tx) * (1 - ty) + (a[k + w] * (1 - tx) + a[k + w + 1] * tx) * ty
    );
  };
  Landmass.prototype.F = function (x, y0, oct) {
    if (this.fieldFn) {
      return this.fieldFn(x, y0, oct);
    }
    const y = this.fy(y0);
    const amp = this.coastAmp;
    // cheap reject: warping moves the sample by at most ~1.5 warpAmp
    const v0 = this.shapeFast(x, y);
    const reach = this.warpAmp * 1.5 + amp * 2.6 + 8;
    if (v0 < -reach) {
      return v0 + this.warpAmp * 0.5;
    }
    const nW = this.nW,
      wf = this.warpFreq;
    const wx = x + this.warpAmp * nW.fbm(x * wf, y * wf, 3);
    const wy = y + this.warpAmp * nW.fbm(x * wf + 19.1, y * wf - 7.3, 3);
    const v = this.shapeFast(wx, wy);
    // coastline noise fades out smoothly deep inland / far offshore (no seams)
    const wgt = v > 0 ? smooth(amp * 2.8, amp * 1.6, v) : smooth(-amp * 2.6, -amp * 1.6, v);
    if (wgt <= 0) {
      return v;
    }
    const rug =
      0.35 + 1.05 * (0.5 + 0.5 * this.nC.fbm(x * this.ruggedFreq, y * this.ruggedFreq, 2));
    return v + wgt * amp * rug * this.nC.fbm(wx * this.coastFreq, wy * this.coastFreq, oct);
  };
  function polyDist(px, py, seg) {
    let best = 1e9;
    for (let k = 0; k < seg.length; k += 4) {
      const ax = seg[k],
        ay = seg[k + 1],
        dx = seg[k + 2] - ax,
        dy = seg[k + 3] - ay;
      const L = dx * dx + dy * dy;
      let t = L > 0 ? ((px - ax) * dx + (py - ay) * dy) / L : 0;
      t = t < 0 ? 0 : t > 1 ? 1 : t;
      const qx = ax + t * dx - px,
        qy = ay + t * dy - py;
      const d = qx * qx + qy * qy;
      if (d < best) {
        best = d;
      }
    }
    return Math.sqrt(best);
  }
  generator.polyDist = polyDist;

  // Range distance baked onto a coarse grid (distance is 1-Lipschitz, so bilinear error < 1 unit)
  function bakeRange(r, cell) {
    cell = cell || 5;
    const bb = r.bb;
    const w = Math.ceil((bb[2] - bb[0]) / cell) + 2,
      h = Math.ceil((bb[3] - bb[1]) / cell) + 2;
    const a = new Float32Array(w * h);
    for (let j = 0; j < h; j++) {
      for (let i = 0; i < w; i++) {
        a[j * w + i] = polyDist(bb[0] + i * cell, bb[1] + j * cell, r.seg);
      }
    }
    r.dg = { x0: bb[0], y0: bb[1], cell: cell, w: w, h: h, a: a };
  }
  function rangeDist(r, x, y) {
    const g = r.dg;
    if (!g) {
      return polyDist(x, y, r.seg);
    }
    const fx = (x - g.x0) / g.cell,
      fy = (y - g.y0) / g.cell;
    const i = Math.floor(fx),
      j = Math.floor(fy);
    if (i < 0 || j < 0 || i >= g.w - 1 || j >= g.h - 1) {
      return polyDist(x, y, r.seg);
    }
    const tx = fx - i,
      ty = fy - j,
      a = g.a,
      w = g.w,
      k = j * w + i;
    return (
      (a[k] * (1 - tx) + a[k + 1] * tx) * (1 - ty) + (a[k + w] * (1 - tx) + a[k + w + 1] * tx) * ty
    );
  }
  generator.bakeRanges = function (lms) {
    lms.forEach((L) =>
      (L.ranges || []).forEach((r) => {
        if (!r.dg) {
          bakeRange(r, 5);
        }
      }),
    );
    return lms;
  };
  function flattenPolyline(pts) {
    const a = new Float32Array((pts.length - 1) * 4);
    for (let i = 0; i < pts.length - 1; i++) {
      a[i * 4] = pts[i][0];
      a[i * 4 + 1] = pts[i][1];
      a[i * 4 + 2] = pts[i + 1][0];
      a[i * 4 + 3] = pts[i + 1][1];
    }
    return a;
  }
  function polyBBox(pts, pad) {
    let x0 = 1e9,
      y0 = 1e9,
      x1 = -1e9,
      y1 = -1e9;
    for (const p of pts) {
      x0 = Math.min(x0, p[0]);
      y0 = Math.min(y0, p[1]);
      x1 = Math.max(x1, p[0]);
      y1 = Math.max(y1, p[1]);
    }
    return [x0 - pad, y0 - pad, x1 + pad, y1 + pad];
  }
  Landmass.prototype.elev = function (x, y0, F, oct) {
    if (this.elevFn) {
      return this.elevFn(x, y0, F, oct);
    }
    const y = this.fy(y0);
    const nT = this.nT;
    const inl = 1 - Math.exp(-Math.max(F, 0) / this.inland);
    let h =
      this.baseElev * inl +
      this.hillAmp *
        (this.hillScale ? this.hillScale(y) : 1) *
        inl *
        (0.5 + 0.5 * nT.fbm(x / 230, y / 230, Math.min(oct, 6)));
    const rangeFade = smooth(0, 34, F);
    let qwx = 0,
      qwy = 0,
      qw = false;
    for (let i = 0; i < this.ranges.length; i++) {
      const r = this.ranges[i];
      if (x < r.bb[0] || x > r.bb[2] || y < r.bb[1] || y > r.bb[3]) {
        continue;
      }
      // warp the query point so crest lines meander (one warp shared by all ranges)
      if (!qw) {
        qwx = nT.fbm(x / 120 + 7, y / 120, 3);
        qwy = nT.fbm(x / 120, y / 120 + 3, 3);
        qw = true;
      }
      // strong meander so a range is a massif of spurs, not a straight tent
      const qx = x + r.w * 1.15 * qwx;
      const qy = y + r.w * 1.15 * qwy;
      const d = rangeDist(r, qx, qy);
      if (d > r.w * 7) {
        continue;
      } // foothill term is ~0 here: no hillshade seams
      const foot = Math.exp(-(d / (r.w * 2.6)) * (d / (r.w * 2.6)));
      const m = d < r.w * 2.6 ? Math.exp(-(d / r.w) * (d / r.w)) - 0.0012 : 0; // continuous at the cutoff
      let crest = 0;
      if (m > 0) {
        const ridge = nT.ridged(x / r.sc, y / r.sc, Math.min(6, oct - 1));
        const fine = nT.ridged(x / (r.sc * 0.36) + 5.3, y / (r.sc * 0.36), Math.min(5, oct - 2));
        crest = m * (0.1 + 0.62 * ridge + 0.28 * ridge * fine);
      }
      h += r.h * rangeFade * (crest + 0.2 * foot);
    }
    for (let i = 0; i < this.volcanoes.length; i++) {
      const v = this.volcanoes[i];
      const dx = x - v.x,
        dy = y - v.y;
      const d = Math.sqrt(dx * dx + dy * dy);
      if (d > v.r * 3) {
        continue;
      }
      const cone = Math.max(0, 1 - d / v.r);
      h +=
        v.h * Math.pow(cone, 1.6) + 0.07 * v.h * Math.exp(-(d / (v.r * 1.2)) * (d / (v.r * 1.2)));
      if (v.cr && d < v.cr) {
        h -= v.h * v.cd * (1 - (d / v.cr) * (d / v.cr));
      }
      // radial gullies on cones
      if (cone > 0) {
        h -=
          0.035 *
          v.h *
          cone *
          (0.5 + 0.5 * Math.cos(Math.atan2(dy, dx) * v.gullies + nT.n2(x / 9, y / 9) * 1.5));
      }
    }
    for (let i = 0; i < this.plateaus.length; i++) {
      const p = this.plateaus[i];
      const dx = x - p.x,
        dy = y - p.y;
      const d0 = Math.sqrt(dx * dx + dy * dy);
      if (d0 > p.r + 45) {
        continue;
      }
      const d = d0 + 40 * nT.fbm(x / 90, y / 90, 3);
      const m = smooth(p.r, p.r * 0.72, d);
      if (m <= 0) {
        continue;
      }
      let ph = h + p.h * m;
      if (p.terrace) {
        const steps = 9;
        const q = Math.floor(ph * steps) / steps;
        const f = ph * steps - Math.floor(ph * steps);
        ph = lerp(ph, q + smooth(0.82, 1, f) / steps, 0.85 * m);
      }
      h = ph;
    }
    const cl = clamp(this.cliffBias + 0.6 * nT.fbm(x / 160 + 40, y / 160, 2), 0, 1);
    h *= lerp(smooth(0, 24, F), smooth(0, 3.5, F), cl);
    if (h > 0.82) {
      h = 0.82 + (h - 0.82) * 0.35;
    } // soft cap where cones and ranges stack
    return h;
  };
  generator.Landmass = Landmass;

  // ---------------- skeleton helpers ----------------
  function SegList() {
    this.a = [];
  }
  SegList.prototype.disk = function (x, y, r) {
    this.a.push(x, y, x, y, r, r);
  };
  SegList.prototype.cap = function (x1, y1, r1, x2, y2, r2) {
    this.a.push(x1, y1, x2, y2, r1, r2);
  };
  SegList.prototype.chain = function (pts) {
    // pts: [x,y,r]
    for (let i = 0; i < pts.length - 1; i++) {
      this.cap(pts[i][0], pts[i][1], pts[i][2], pts[i + 1][0], pts[i + 1][1], pts[i + 1][2]);
    }
  };
  SegList.prototype.f32 = function () {
    return new Float32Array(this.a);
  };
  function clampPt(p, b) {
    return [clamp(p[0], b[0], b[2]), clamp(p[1], b[1], b[3])];
  }

  // Random-walk promontory: tapered, curving, sometimes branching.
  function promontory(R, segs, sx, sy, ang, len, r0, r1, bounds, depth) {
    const steps = R.int(5, 9);
    const stepLen = len / steps;
    let x = sx,
      y = sy,
      a = ang,
      r = r0;
    const pts = [[x, y, r]];
    const curl = R.range(-0.28, 0.28);
    for (let i = 1; i <= steps; i++) {
      a += curl + R.range(-0.42, 0.42);
      x += Math.cos(a) * stepLen;
      y += Math.sin(a) * stepLen;
      [x, y] = clampPt([x, y], bounds);
      r = lerp(r0, r1, i / steps) * R.range(0.8, 1.15);
      pts.push([x, y, r]);
      if (depth < 1 && i === Math.floor(steps / 2) && R.next() < 0.45) {
        promontory(
          R,
          segs,
          x,
          y,
          a + R.sign() * R.range(0.7, 1.3),
          len * R.range(0.35, 0.55),
          r * 0.8,
          r1 * 0.8,
          bounds,
          depth + 1,
        );
      }
    }
    segs.chain(pts);
    return pts;
  }

  // Polyline random walk constrained to stay inside a landmass shape.
  function walkInside(R, L, start, ang, steps, stepLen, minV) {
    const pts = [start.slice()];
    let [x, y] = start,
      a = ang;
    for (let i = 0; i < steps; i++) {
      let ok = false;
      for (let tries = 0; tries < 8 && !ok; tries++) {
        const na = a + R.range(-0.5, 0.5) + (tries ? R.range(-1.2, 1.2) : 0);
        const nx = x + Math.cos(na) * stepLen,
          ny = y + Math.sin(na) * stepLen;
        if (L.shape(nx, ny) > minV) {
          x = nx;
          y = ny;
          a = na;
          ok = true;
        }
      }
      if (!ok) {
        break;
      }
      pts.push([x, y]);
    }
    return pts;
  }
  function samplePointInside(R, L, cx, cy, rx, ry, minV) {
    for (let i = 0; i < 60; i++) {
      const x = cx + R.range(-rx, rx),
        y = cy + R.range(-ry, ry);
      if (L.shape(x, y) > minV) {
        return [x, y];
      }
    }
    return [cx, cy];
  }
  function mkRange(pts, w, h, sc) {
    const sm = A9.catmull(pts, false, 6);
    return { pts: sm, seg: flattenPolyline(sm), w: w, h: h, sc: sc, bb: polyBBox(sm, w * 7.2) };
  }
  function computeBBox(L, pad) {
    const s = L.segs;
    let x0 = 1e9,
      y0 = 1e9,
      x1 = -1e9,
      y1 = -1e9;
    for (let k = 0; k < s.length; k += 6) {
      const r = Math.max(s[k + 4], s[k + 5]);
      x0 = Math.min(x0, s[k] - r, s[k + 2] - r);
      x1 = Math.max(x1, s[k] + r, s[k + 2] + r);
      y0 = Math.min(y0, s[k + 1] - r, s[k + 3] - r);
      y1 = Math.max(y1, s[k + 1] + r, s[k + 3] + r);
    }
    const m = pad + L.warpAmp * (L.local ? 0.9 : 1) + L.coastAmp * (L.local ? 1.1 : 1.5);
    return [x0 - m, y0 - m, x1 + m, y1 + m];
  }
  function seeds(state, id) {
    const g = (state.gen && state.gen[id]) || { coast: 0, terrain: 0 };
    const p = Object.assign(
      { roughness: 1, promontories: 1, relief: 1, moisture: 0 },
      (state.params && state.params[id]) || {},
    );
    return { coast: g.coast | 0, terrain: g.terrain | 0, p: p };
  }

  // A continent: a skeleton of lobes, a spine and promontories with gulfs and rifts cut out.
  // The caller passes the anchor (placement) and the realm it belongs to.
  function buildContinent(state, id, cfg, anchor, realm) {
    const a = anchor;
    const sd = seeds(state, id);
    const Rc = A9.Rand([state.seed, id, "coast", sd.coast]);
    const Rt = A9.Rand([state.seed, id, "terrain", sd.terrain]);
    const segs = new SegList();
    const bounds = a.bounds;

    // core lobes — irregular cluster, never a single ellipse
    const lobes = cfg.lobes;
    for (let i = 0; i < lobes; i++) {
      const ang = (i / lobes) * Math.PI * 2 + Rc.range(-0.5, 0.5);
      const rr = Rc.range(0.15, 0.62);
      const x = a.x + Math.cos(ang) * a.rx * rr * cfg.lobeSpreadX;
      const y =
        a.y + Math.sin(ang) * a.ry * rr * cfg.lobeSpreadY + (cfg.lobeBiasY || 0) * Math.sin(ang);
      segs.disk(x, y, Rc.range(cfg.lobeR[0], cfg.lobeR[1]));
    }
    // a spine joining the lobes so the body reads as one landmass
    segs.cap(
      a.x - a.rx * 0.55,
      a.y + Rc.range(-0.15, 0.15) * a.ry,
      cfg.spineR,
      a.x + a.rx * 0.55,
      a.y + Rc.range(-0.15, 0.15) * a.ry,
      cfg.spineR * Rc.range(0.8, 1.1),
    );

    // promontories: long branching capes
    const nP = Math.max(1, Math.round(cfg.prom * sd.p.promontories));
    const promPts = [];
    for (let i = 0; i < nP; i++) {
      const ang = (i / nP) * Math.PI * 2 + Rc.range(-0.35, 0.35) + (cfg.promAngOffset || 0);
      const ex = a.x + Math.cos(ang) * a.rx * 0.78,
        ey = a.y + Math.sin(ang) * a.ry * 0.78;
      const len = Rc.range(cfg.promLen[0], cfg.promLen[1]);
      promPts.push(
        promontory(
          Rc,
          segs,
          ex,
          ey,
          ang + Rc.range(-0.4, 0.4),
          len,
          Rc.range(cfg.promR[0], cfg.promR[1]),
          Rc.range(9, 20),
          bounds,
          0,
        ),
      );
    }

    // gulfs & rift inlets
    const cuts = [];
    const nG = cfg.gulfs;
    for (let i = 0; i < nG; i++) {
      const ang = Rc.range(0, Math.PI * 2);
      const rr = Rc.range(0.82, 1.0);
      cuts.push(
        a.x + Math.cos(ang) * a.rx * rr,
        a.y + Math.sin(ang) * a.ry * rr,
        Rc.range(cfg.gulfR[0], cfg.gulfR[1]),
        1,
      );
    }
    for (let k = 0; k < (cfg.rifts || 0); k++) {
      const ang = Rc.range(0, Math.PI * 2);
      let x = a.x + Math.cos(ang) * a.rx * 1.02,
        y = a.y + Math.sin(ang) * a.ry * 1.02;
      let r = Rc.range(55, 80);
      const ia = ang + Math.PI + Rc.range(-0.4, 0.4);
      const n = Rc.int(4, 6);
      for (let i = 0; i < n; i++) {
        cuts.push(x, y, r, 1);
        x += Math.cos(ia + Rc.range(-0.3, 0.3)) * r * 1.1;
        y += Math.sin(ia + Rc.range(-0.3, 0.3)) * r * 1.1;
        r *= Rc.range(0.68, 0.82);
      }
    }
    // Continental regions extend the same landmass, so a regional coast cannot become a separate island.
    (cfg.terrainRegions || []).forEach(({ offset, rx, ry, neck }) => {
      const x = a.x + offset[0];
      const y = a.y + offset[1];
      const r = Math.min(rx, ry);
      const horizontal = rx > ry;
      const dx = horizontal ? rx - r : 0;
      const dy = horizontal ? 0 : ry - r;
      segs.cap(a.x, a.y, neck, x, y, neck);
      segs.cap(x - dx, y - dy, r, x + dx, y + dy, r);
    });
    // land bridges: capsules of land added to the skeleton after every random draw (so a
    // continent without them is unchanged). A gulf that would cut through one is dropped.
    (cfg.bridges || []).forEach((bridge) => {
      const reach = bridge.width / 2;
      segs.cap(bridge.from[0], bridge.from[1], reach, bridge.to[0], bridge.to[1], reach);
      for (let k = cuts.length - 4; k >= 0; k -= 4) {
        const gap =
          polyDist(cuts[k], cuts[k + 1], [bridge.from[0], bridge.from[1], bridge.to[0], bridge.to[1]]) -
          cuts[k + 2];
        if (gap < reach) {
          cuts.splice(k, 4);
        }
      }
    });
    const L = new Landmass({
      id: id,
      realm: realm,
      kind: id,
      segs: segs.f32(),
      cuts: new Float32Array(cuts),
      coastAmp: cfg.coastAmp * sd.p.roughness,
      warpAmp: cfg.warpAmp,
      coastFreq: cfg.coastFreq,
      warpFreq: cfg.warpFreq,
      nW: new A9.Noise(A9.hashStr([state.seed, id, "warp", sd.coast].join("|"))),
      nC: new A9.Noise(A9.hashStr([state.seed, id, "cn", sd.coast].join("|"))),
      nT: new A9.Noise(A9.hashStr([state.seed, id, "tn", sd.terrain].join("|"))),
      baseElev: cfg.baseElev,
      hillAmp: cfg.hillAmp * sd.p.relief,
      inland: cfg.inland,
      cliffBias: cfg.cliffBias,
      anchor: a,
      params: sd.p,
    });
    L.bbox = computeBBox(L, 30);
    L.bake(5);
    L.Rt = Rt;
    L.promPts = promPts;
    return L;
  }
  // building blocks for other world kinds (see generator.planet.js)
  generator.parts = {
    Landmass,
    SegList,
    buildContinent,
    mkRange,
    walkInside,
    samplePointInside,
    computeBBox,
    promontory,
    seeds,
    polyDist,
    flattenPolyline,
  };
  A9.gen = generator;
})((window.A9 = window.A9 || {}));
