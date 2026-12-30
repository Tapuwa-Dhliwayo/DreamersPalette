/* generator.grid — rasterises landmass fields, then derives everything that
 * depends on the whole realm: water depth (Euclidean distance transform),
 * priority-flood hydrology (lakes + connected rivers that reach the sea),
 * per-landmass statistics, label anchors, ports, A* sea lanes, and the
 * shared-medium features (vortices, currents, bridge basins). */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const generator = A9.gen;
  const BIOME = generator.BIO;

  // ---------------- binary min-heap on (key, value) ----------------
  function MinHeap(cap) {
    this.k = new Float32Array(cap);
    this.v = new Int32Array(cap);
    this.n = 0;
  }
  MinHeap.prototype.push = function (key, val) {
    let i = this.n++;
    if (i >= this.k.length) {
      const k2 = new Float32Array(this.k.length * 2);
      k2.set(this.k);
      this.k = k2;
      const v2 = new Int32Array(this.v.length * 2);
      v2.set(this.v);
      this.v = v2;
    }
    const k = this.k,
      v = this.v;
    while (i > 0) {
      const p = (i - 1) >> 1;
      if (k[p] <= key) {
        break;
      }
      k[i] = k[p];
      v[i] = v[p];
      i = p;
    }
    k[i] = key;
    v[i] = val;
  };
  MinHeap.prototype.pop = function () {
    const k = this.k,
      v = this.v;
    const top = v[0];
    const n = --this.n;
    if (n > 0) {
      const key = k[n],
        val = v[n];
      let i = 0;
      for (;;) {
        let c = 2 * i + 1;
        if (c >= n) {
          break;
        }
        if (c + 1 < n && k[c + 1] < k[c]) {
          c++;
        }
        if (k[c] >= key) {
          break;
        }
        k[i] = k[c];
        v[i] = v[c];
        i = c;
      }
      k[i] = key;
      v[i] = val;
    }
    return top;
  };
  MinHeap.prototype.topKey = function () {
    return this.k[0];
  };
  generator.Heap = MinHeap;

  // ---------------- edit grid (paint/erase) ----------------
  function EditGrid() {
    this.cell = 4;
    this.w = Math.ceil(W / 4);
    this.h = Math.ceil(H / 4);
    this.a = new Float32Array(this.w * this.h);
    this.any = false;
  }
  EditGrid.prototype.dab = function (x, y, r, amt) {
    const c = this.cell;
    const i0 = Math.max(0, Math.floor((x - r) / c)),
      i1 = Math.min(this.w - 1, Math.ceil((x + r) / c));
    const j0 = Math.max(0, Math.floor((y - r) / c)),
      j1 = Math.min(this.h - 1, Math.ceil((y + r) / c));
    for (let j = j0; j <= j1; j++) {
      for (let i = i0; i <= i1; i++) {
        const d = Math.hypot(i * c - x, j * c - y) / r;
        if (d >= 1) {
          continue;
        }
        const f = 1 - d * d;
        const k = j * this.w + i;
        this.a[k] = A9.clamp(this.a[k] + amt * f * f, -420, 420);
      }
    }
    this.any = true;
  };
  EditGrid.prototype.sample = function (x, y) {
    const c = this.cell;
    const fx = x / c,
      fy = y / c;
    const i = Math.floor(fx),
      j = Math.floor(fy);
    if (i < 0 || j < 0 || i >= this.w - 1 || j >= this.h - 1) {
      return 0;
    }
    const tx = fx - i,
      ty = fy - j,
      a = this.a,
      w = this.w;
    const k = j * w + i;
    return (
      (a[k] * (1 - tx) + a[k + 1] * tx) * (1 - ty) + (a[k + w] * (1 - tx) + a[k + w + 1] * tx) * ty
    );
  };
  // Lifts (or sinks) everything inside an outline, ramping up over a short band inside the
  // edge, so the new coast follows the outline that was drawn, with a little natural wobble.
  EditGrid.prototype.fill = function (poly, amt) {
    const pad = COAST_WOBBLE;
    const lat = { ox: 0, oy: 0, c: this.cell, w: this.w, h: this.h };
    const box = cellBox(lat, polyBox(poly), pad);
    // the wobble reaches pad either way, so distances beyond feather + 2 pad never matter
    const near = pathDistances(lat, box, poly, true, AREA_FEATHER + 2 * pad);
    const inside = polygonCells(lat, box, poly);
    for (let j = box.j0; j <= box.j1; j++) {
      for (let i = box.i0; i <= box.i1; i++) {
        const b = (j - box.j0) * box.bw + (i - box.i0);
        const d = near[b];
        if (!inside[b] && d > pad) {
          continue;
        }
        const x = i * lat.c,
          y = j * lat.c;
        const depth = (inside[b] ? d : -d) + pad * edgeNoise.fbm(x / 34, y / 34, 3);
        if (depth <= 0) {
          continue;
        }
        const k = j * this.w + i;
        this.a[k] = A9.clamp(this.a[k] + amt * Math.min(1, depth / AREA_FEATHER), -620, 620);
      }
    }
    this.any = true;
  };
  // Dabs a brush stroke along its path; sign is +1 for land, -1 for sea.
  EditGrid.prototype.brush = function (stroke, sign) {
    const amt = sign * 95;
    for (let i = 0; i < stroke.pts.length; i++) {
      const p = stroke.pts[i];
      this.dab(p[0], p[1], stroke.r, amt);
      if (i > 0) {
        // fill gaps between sampled points
        const q = stroke.pts[i - 1];
        const d = Math.hypot(p[0] - q[0], p[1] - q[1]);
        const steps = Math.floor(d / (stroke.r * 0.35));
        for (let k = 1; k < steps; k++) {
          this.dab(
            q[0] + ((p[0] - q[0]) * k) / steps,
            q[1] + ((p[1] - q[1]) * k) / steps,
            stroke.r,
            amt,
          );
        }
      }
    }
  };
  EditGrid.prototype.addStroke = function (stroke, sign) {
    switch (strokeShape(stroke)) {
      case "area":
        this.fill(stroke.pts, sign * AREA_LIFT);
        break;
      case "brush":
        this.brush(stroke, sign);
        break;
      default:
        throw new Error("Unknown stroke shape: " + strokeShape(stroke));
    }
  };
  EditGrid.fromStrokes = function (strokes) {
    const g = new EditGrid();
    (strokes || []).forEach((stroke) => {
      switch (stroke.mode) {
        case "paint":
          g.addStroke(stroke, 1);
          break;
        case "erase":
          g.addStroke(stroke, -1);
          break;
        case "biome":
        case "raise":
        case "lower":
        case "restore":
          break; // terrain strokes are applied to the finished grid (applyTerrainEdits)
        default:
          throw new Error("Unknown stroke mode: " + stroke.mode);
      }
    });
    return g;
  };
  generator.EditGrid = EditGrid;

  // ---------------- terrain edits (biome paint, raised and lowered ground) ----------------
  // Strokes come in two shapes: a brush (pts along a path, radius r) or an area (pts
  // outline a closed shape). Their modes:
  //   paint / erase — land and sea, folded into the field above
  //   biome         — sets stroke.biome (a BIOMES label) on the land it covers
  //   raise / lower — lifts or drops the ground; the climate then decides the biome, and
  //                   rivers run off the new heights
  //   restore       — returns covered ground to what the seed generated
  const AREA_FEATHER = 22,
    AREA_LIFT = 520,
    COAST_WOBBLE = 12,
    HEIGHT_STEP = 0.3;
  generator.TERRAIN_MODES = ["biome", "raise", "lower", "restore"];
  const edgeNoise = new A9.Noise("terrain-edits");

  function polyBox(pts) {
    const box = [Infinity, Infinity, -Infinity, -Infinity];
    pts.forEach((p) => {
      box[0] = Math.min(box[0], p[0]);
      box[1] = Math.min(box[1], p[1]);
      box[2] = Math.max(box[2], p[0]);
      box[3] = Math.max(box[3], p[1]);
    });
    return box;
  }
  function segmentDistance(x, y, a, b) {
    const dx = b[0] - a[0],
      dy = b[1] - a[1];
    const len = dx * dx + dy * dy;
    const t = len ? A9.clamp(((x - a[0]) * dx + (y - a[1]) * dy) / len, 0, 1) : 0;
    return Math.hypot(x - a[0] - t * dx, y - a[1] - t * dy);
  }

  // Stroke geometry on a lattice of cell centres: cell (i, j) sits at (ox + i c, oy + j c).
  // Work stays proportional to the cells near a stroke, not its bounding box times its
  // length, so long strokes and large outlines stay fast.
  // The cells a box (padded by reach) covers, clipped to the lattice.
  function cellBox(lat, box, reach) {
    const i0 = Math.max(0, Math.floor((box[0] - reach - lat.ox) / lat.c)),
      i1 = Math.min(lat.w - 1, Math.ceil((box[2] + reach - lat.ox) / lat.c));
    const j0 = Math.max(0, Math.floor((box[1] - reach - lat.oy) / lat.c)),
      j1 = Math.min(lat.h - 1, Math.ceil((box[3] + reach - lat.oy) / lat.c));
    return { i0, i1, j0, j1, bw: Math.max(0, i1 - i0 + 1), bh: Math.max(0, j1 - j0 + 1) };
  }
  // Distance from each cell in box to a path (closed: an outline), exact within reach and
  // Infinity beyond it: each segment measures only the cells it can reach.
  function pathDistances(lat, box, pts, closed, reach) {
    const d = new Float64Array(box.bw * box.bh).fill(Infinity);
    const measure = (a, b) => {
      const i0 = Math.max(box.i0, Math.floor((Math.min(a[0], b[0]) - reach - lat.ox) / lat.c)),
        i1 = Math.min(box.i1, Math.ceil((Math.max(a[0], b[0]) + reach - lat.ox) / lat.c));
      const j0 = Math.max(box.j0, Math.floor((Math.min(a[1], b[1]) - reach - lat.oy) / lat.c)),
        j1 = Math.min(box.j1, Math.ceil((Math.max(a[1], b[1]) + reach - lat.oy) / lat.c));
      for (let j = j0; j <= j1; j++) {
        const y = lat.oy + j * lat.c;
        for (let i = i0; i <= i1; i++) {
          const k = (j - box.j0) * box.bw + (i - box.i0);
          const dist = segmentDistance(lat.ox + i * lat.c, y, a, b);
          if (dist < d[k]) {
            d[k] = dist;
          }
        }
      }
    };
    if (pts.length === 1) {
      measure(pts[0], pts[0]);
    }
    for (let s = 1; s < pts.length; s++) {
      measure(pts[s - 1], pts[s]);
    }
    if (closed && pts.length > 2) {
      measure(pts[pts.length - 1], pts[0]);
    }
    return d;
  }
  // 1 for each cell in box whose centre is inside the outline: a scanline version of
  // A9.pointInPoly (the same crossing rule), one sort per row instead of a test per cell.
  function polygonCells(lat, box, poly) {
    const inside = new Uint8Array(box.bw * box.bh);
    const xs = [];
    for (let j = box.j0; j <= box.j1; j++) {
      const y = lat.oy + j * lat.c;
      xs.length = 0;
      for (let a = 0, b = poly.length - 1; a < poly.length; b = a++) {
        const xi = poly[a][0],
          yi = poly[a][1],
          xj = poly[b][0],
          yj = poly[b][1];
        if (yi > y !== yj > y) {
          xs.push(((xj - xi) * (y - yi)) / (yj - yi) + xi);
        }
      }
      if (!xs.length) {
        continue;
      }
      xs.sort((p, q) => p - q);
      let passed = 0; // crossings at or left of x; inside when an odd number lie to its right
      for (let i = box.i0; i <= box.i1; i++) {
        const x = lat.ox + i * lat.c;
        while (passed < xs.length && xs[passed] <= x) {
          passed++;
        }
        if ((xs.length - passed) % 2 === 1) {
          inside[(j - box.j0) * box.bw + (i - box.i0)] = 1;
        }
      }
    }
    return inside;
  }

  // A stroke's shape, as saved: outlines carry area: true, brushes a radius.
  const strokeShape = (stroke) => (stroke.area ? "area" : "brush");

  // The land cells a stroke covers, with each cell's weight: 1 at the heart of the stroke,
  // falling to 0 at its edge. Each terrain mode then runs one plain loop over them.
  function strokeCells(grid, stroke) {
    const lat = {
      ox: grid.x0 + 0.5 * grid.px,
      oy: grid.y0 + 0.5 * grid.px,
      c: grid.px,
      w: grid.w,
      h: grid.h,
    };
    const cells = { k: [], weight: [], x: [], y: [] };
    const add = (i, j, weight) => {
      const k = j * grid.w + i;
      if (grid.F[k] <= 0) {
        return; // terrain paint only lands on land
      }
      cells.k.push(k);
      cells.weight.push(weight);
      cells.x.push(lat.ox + i * lat.c);
      cells.y.push(lat.oy + j * lat.c);
    };
    switch (strokeShape(stroke)) {
      case "area":
        areaCells(lat, stroke.pts, add);
        break;
      case "brush":
        brushCells(lat, stroke.pts, stroke.r, add);
        break;
      default:
        throw new Error("Unknown stroke shape: " + strokeShape(stroke));
    }
    return cells;
  }
  function areaCells(lat, pts, add) {
    const box = cellBox(lat, polyBox(pts), 0);
    const near = pathDistances(lat, box, pts, true, AREA_FEATHER);
    const inside = polygonCells(lat, box, pts);
    for (let j = box.j0; j <= box.j1; j++) {
      for (let i = box.i0; i <= box.i1; i++) {
        const b = (j - box.j0) * box.bw + (i - box.i0);
        if (inside[b]) {
          add(i, j, Math.min(1, near[b] / AREA_FEATHER));
        }
      }
    }
  }
  function brushCells(lat, pts, r, add) {
    const box = cellBox(lat, polyBox(pts), r);
    const near = pathDistances(lat, box, pts, false, r);
    for (let j = box.j0; j <= box.j1; j++) {
      for (let i = box.i0; i <= box.i1; i++) {
        const d = near[(j - box.j0) * box.bw + (i - box.i0)];
        if (d < r) {
          const f = 1 - (d / r) * (d / r);
          add(i, j, f * f);
        }
      }
    }
  }
  // A ragged edge instead of a hard circle: a cell takes the paint when the stroke's
  // weight beats a noisy threshold.
  const takesPaint = (weight, x, y) => weight > 0.42 + 0.3 * edgeNoise.fbm(x / 26, y / 26, 3);

  // What each cell shows once the strokes are applied. The latest stroke to claim a cell
  // decides: a painted biome, ground the climate re-reads after reshaping, or the ground
  // the seed generated.
  const GENERATED = 0,
    PAINTED = 1,
    RESHAPED = 2;

  // Applies a realm's terrain strokes, in sequence, to a finished grid (before hydrology).
  // Returns a new grid with its own heights and biomes; the generated grid is left as it
  // was, so it can be reused when only terrain strokes change.
  generator.applyTerrainEdits = function (grid, ctx, strokes) {
    const terrain = (strokes || []).filter((s) => generator.TERRAIN_MODES.indexOf(s.mode) >= 0);
    if (!terrain.length) {
      return grid;
    }
    const n = grid.w * grid.h;
    const edit = {
      H: grid.H.slice(),
      bio: grid.bio.slice(),
      state: new Uint8Array(n), // GENERATED
      biome: new Uint8Array(n), // the painted biome, where state is PAINTED
    };
    terrain.forEach((stroke) => applyStroke(grid, edit, stroke));
    for (let k = 0; k < n; k++) {
      switch (edit.state[k]) {
        case GENERATED:
          break;
        case PAINTED:
          edit.bio[k] = edit.biome[k];
          break;
        case RESHAPED:
          edit.bio[k] = climateBiome(grid, ctx, edit.H, k);
          break;
        default:
          throw new Error("Unknown terrain cell state: " + edit.state[k]);
      }
    }
    return Object.assign({}, grid, { H: edit.H, bio: edit.bio });
  };
  // The biome the landmass's climate gives reshaped ground.
  function climateBiome(grid, ctx, H, k) {
    const L = ctx.landmasses[grid.id[k]];
    if (!L) {
      return grid.bio[k];
    }
    const x = grid.x0 + ((k % grid.w) + 0.5) * grid.px,
      y = grid.y0 + (Math.floor(k / grid.w) + 0.5) * grid.px;
    return L.biomeFn.call(L, x, y, grid.F[k], H[k], 7);
  }

  function applyStroke(grid, edit, stroke) {
    const cells = strokeCells(grid, stroke);
    switch (stroke.mode) {
      case "biome":
        paintBiome(
          edit,
          cells,
          generator.BIOMES.findIndex((b) => b[0] === stroke.biome),
        );
        break;
      case "raise":
        raiseGround(edit, cells);
        break;
      case "lower":
        lowerGround(edit, cells);
        break;
      case "restore":
        restoreGround(grid, edit, cells);
        break;
      default:
        throw new Error("Unknown terrain stroke mode: " + stroke.mode);
    }
  }
  function paintBiome(edit, cells, biome) {
    if (biome < 0) {
      return; // a biome this atlas doesn't know; the saved-state schema rejects these
    }
    for (let c = 0; c < cells.k.length; c++) {
      if (takesPaint(cells.weight[c], cells.x[c], cells.y[c])) {
        edit.state[cells.k[c]] = PAINTED;
        edit.biome[cells.k[c]] = biome;
      }
    }
  }
  function raiseGround(edit, cells) {
    for (let c = 0; c < cells.k.length; c++) {
      // ridged noise gives raised ground ridgelines instead of a smooth dome
      const ridges = 0.55 + 0.9 * edgeNoise.ridged(cells.x[c] / 110, cells.y[c] / 110, 3);
      reshapeCell(edit, cells.k[c], cells.weight[c], HEIGHT_STEP * cells.weight[c] * ridges);
    }
  }
  function lowerGround(edit, cells) {
    for (let c = 0; c < cells.k.length; c++) {
      reshapeCell(edit, cells.k[c], cells.weight[c], HEIGHT_STEP * cells.weight[c] * -1);
    }
  }
  function reshapeCell(edit, k, weight, step) {
    edit.H[k] = A9.clamp(edit.H[k] + step, 0.01, 1);
    // the heart of new mountains replaces a biome painted there earlier; the fringe keeps it
    if (edit.state[k] !== PAINTED || weight > 0.35) {
      edit.state[k] = RESHAPED;
    }
  }
  function restoreGround(grid, edit, cells) {
    for (let c = 0; c < cells.k.length; c++) {
      if (takesPaint(cells.weight[c], cells.x[c], cells.y[c])) {
        edit.H[cells.k[c]] = grid.H[cells.k[c]];
        edit.state[cells.k[c]] = GENERATED;
      }
    }
  }

  // ---------------- grid evaluation ----------------
  // Evaluates F / elevation / biome / landmass-id for a world rectangle at pixel size px.
  // opts.rows = [first, end) evaluates only that band of rows, with the same per-pixel
  // arithmetic as the full grid, so bands computed separately join into an identical grid.
  generator.computeGrid = async function (ctx, x0, y0, px, w, h, oct, opts) {
    opts = opts || {};
    const lms = ctx.landmasses;
    const rowStart = opts.rows ? opts.rows[0] : 0,
      rowEnd = opts.rows ? opts.rows[1] : h;
    if (opts.rows && (opts.coarse || 1) > 1) {
      throw new Error("computeGrid: row bands need the full-resolution lattice");
    }
    const n = w * (rowEnd - rowStart);
    const F = new Float32Array(n),
      Hh = new Float32Array(n),
      id = new Uint16Array(n),
      bio = new Uint8Array(n);
    const edits = ctx.edits && ctx.edits.any ? ctx.edits : null;
    const cores = ctx.cores || [];
    const fallback = ctx.fallbackIndex || 0;
    const cs = opts.coarse || 1,
      coastBand = opts.coastBand || 6;
    const done = new Uint8Array(n);
    let t0 = performance.now();
    for (let j = rowStart; j < rowEnd; j++) {
      const y = y0 + (j + 0.5) * px;
      const cand = [];
      for (let k = 0; k < lms.length; k++) {
        const L = lms[k],
          bb = L.bbox;
        if (L.wrapY) {
          const yy = L.fy(y);
          if (Math.abs(yy) < L.wrapBand) {
            cand.push(k);
          }
        } else if (y >= bb[1] && y <= bb[3]) {
          cand.push(k);
        }
      }
      const coreRow = cores.filter((c) => Math.abs(c[2] - y) < c[3]);
      for (let i = 0; i < w; i++) {
        const x = x0 + (i + 0.5) * px;
        let best = -999,
          bi = -1;
        for (let c = 0; c < cand.length; c++) {
          const L = lms[cand[c]],
            bb = L.bbox;
          if (x < bb[0] || x > bb[2]) {
            continue;
          }
          const f = L.F(x, y, oct);
          if (f > best) {
            best = f;
            bi = cand[c];
          }
        }
        if (edits) {
          const e = edits.sample(x, y);
          if (e !== 0) {
            best = Math.max(best, -220) + e;
          }
        }
        for (let c = 0; c < coreRow.length; c++) {
          const cr = coreRow[c];
          const d = Math.hypot(x - cr[1], y - cr[2]);
          if (d < cr[3]) {
            best = Math.max(best, 6 + 30 * (1 - d / cr[3]));
            if (bi < 0) {
              bi = cr[4];
            }
          }
        }
        const k = (j - rowStart) * w + i;
        F[k] = best;
        id[k] = best > 0 ? (bi < 0 ? fallback : bi) : 255;
        // elevation & biome: full resolution near coasts; on a coarse lattice inland (filled in below)
        if (best > 0 && (cs === 1 || best < coastBand || (i % cs === 0 && j % cs === 0))) {
          const L = lms[id[k]];
          const hh = L.elev(x, y, best, oct);
          Hh[k] = hh;
          bio[k] = L.biomeFn.call(L, x, y, best, hh, oct);
          done[k] = 1;
        }
      }
      if (performance.now() - t0 > 14) {
        if (opts.onProgress) {
          opts.onProgress(j / h);
        }
        if (opts.cancelled && opts.cancelled()) {
          return null;
        }
        await A9.yieldFrame();
        t0 = performance.now();
      }
    }
    if (cs > 1) {
      // fill the coarse lattice: bilinear heights, nearest biome; compute directly where the lattice is incomplete
      for (let j = 0; j < h; j++) {
        const y = y0 + (j + 0.5) * px;
        const j0 = j - (j % cs),
          j1 = Math.min(h - 1, j0 + cs),
          ty = (j - j0) / cs;
        for (let i = 0; i < w; i++) {
          const k = j * w + i;
          if (F[k] <= 0 || done[k]) {
            continue;
          }
          const i0 = i - (i % cs),
            i1 = Math.min(w - 1, i0 + cs),
            tx = (i - i0) / cs;
          const a = j0 * w + i0,
            b = j0 * w + i1,
            c = j1 * w + i0,
            d = j1 * w + i1;
          if (
            done[a] &&
            done[b] &&
            done[c] &&
            done[d] &&
            id[a] === id[k] &&
            id[d] === id[k] &&
            bio[a] === bio[b] &&
            bio[a] === bio[c] &&
            bio[a] === bio[d]
          ) {
            Hh[k] =
              (Hh[a] * (1 - tx) + Hh[b] * tx) * (1 - ty) + (Hh[c] * (1 - tx) + Hh[d] * tx) * ty;
            bio[k] = bio[tx < 0.5 ? (ty < 0.5 ? a : c) : ty < 0.5 ? b : d];
          } else {
            const x = x0 + (i + 0.5) * px,
              L = lms[id[k]];
            Hh[k] = L.elev(x, y, F[k], oct);
            bio[k] = L.biomeFn.call(L, x, y, F[k], Hh[k], oct);
          }
        }
        if (performance.now() - t0 > 14) {
          if (opts.cancelled && opts.cancelled()) {
            return null;
          }
          await A9.yieldFrame();
          t0 = performance.now();
        }
      }
    }
    return { x0: x0, y0: y0, px: px, w: w, h: rowEnd - rowStart, F: F, H: Hh, id: id, bio: bio };
  };

  // Synchronous local-frame grid for small island sprites.
  generator.computeLocalGrid = function (L, px, pad) {
    const bb = L.bbox;
    const x0 = bb[0] - (pad || 0),
      y0 = bb[1] - (pad || 0);
    const w = Math.ceil((bb[2] - bb[0] + 2 * (pad || 0)) / px),
      h = Math.ceil((bb[3] - bb[1] + 2 * (pad || 0)) / px);
    const n = w * h;
    const F = new Float32Array(n),
      Hh = new Float32Array(n),
      bio = new Uint8Array(n),
      id = new Uint16Array(n);
    const oct = 6;
    for (let j = 0; j < h; j++) {
      const y = y0 + (j + 0.5) * px;
      for (let i = 0; i < w; i++) {
        const x = x0 + (i + 0.5) * px;
        const k = j * w + i;
        const f = L.F(x, y, oct);
        F[k] = f;
        if (f > 0) {
          const hh = L.elev(x, y, f, oct);
          Hh[k] = hh;
          bio[k] = L.biomeFn.call(L, x, y, f, hh, oct);
          id[k] = 0;
        } else {
          id[k] = 255;
        }
      }
    }
    return { x0: x0, y0: y0, px: px, w: w, h: h, F: F, H: Hh, id: id, bio: bio };
  };

  // ---------------- Euclidean distance transform (Felzenszwalb) ----------------
  function edt1d(f, n, d, v, z) {
    let k = 0;
    v[0] = 0;
    z[0] = -1e20;
    z[1] = 1e20;
    for (let q = 1; q < n; q++) {
      let s = (f[q] + q * q - (f[v[k]] + v[k] * v[k])) / (2 * q - 2 * v[k]);
      while (s <= z[k]) {
        k--;
        s = (f[q] + q * q - (f[v[k]] + v[k] * v[k])) / (2 * q - 2 * v[k]);
      }
      k++;
      v[k] = q;
      z[k] = s;
      z[k + 1] = 1e20;
    }
    k = 0;
    for (let q = 0; q < n; q++) {
      while (z[k + 1] < q) {
        k++;
      }
      const dq = q - v[k];
      d[q] = dq * dq + f[v[k]];
    }
  }
  // mask[k]=1 for land; returns distance in pixels from each cell to nearest land
  generator.edt = function (mask, w, h) {
    const INF = 1e20;
    const g = new Float32Array(w * h);
    for (let k = 0; k < w * h; k++) {
      g[k] = mask[k] ? 0 : INF;
    }
    const n = Math.max(w, h);
    const f = new Float32Array(n),
      d = new Float32Array(n),
      v = new Int32Array(n),
      z = new Float32Array(n + 1);
    for (let i = 0; i < w; i++) {
      for (let j = 0; j < h; j++) {
        f[j] = g[j * w + i];
      }
      edt1d(f, h, d, v, z);
      for (let j = 0; j < h; j++) {
        g[j * w + i] = d[j];
      }
    }
    for (let j = 0; j < h; j++) {
      for (let i = 0; i < w; i++) {
        f[i] = g[j * w + i];
      }
      edt1d(f, w, d, v, z);
      for (let i = 0; i < w; i++) {
        g[j * w + i] = Math.sqrt(d[i]);
      }
    }
    return g;
  };

  // ---------------- hydrology ----------------
  function extendOutlet(grid, outlet, radius) {
    const [x, y] = outlet;
    if (generator.sampleGrid(grid, x, y)?.F <= 0) return;
    const i = Math.floor((x - grid.x0) / grid.px);
    const j = Math.floor((y - grid.y0) / grid.px);
    let best = Infinity;
    for (let row = j - radius; row <= j + radius; row++) {
      for (let col = i - radius; col <= i + radius; col++) {
        if (col < 0 || row < 0 || col >= grid.w || row >= grid.h || grid.F[row * grid.w + col] > 0) continue;
        const distance = (i - col) ** 2 + (j - row) ** 2;
        if (distance >= best) continue;
        best = distance;
        outlet[0] = grid.x0 + (col + 0.5) * grid.px;
        outlet[1] = grid.y0 + (row + 0.5) * grid.px;
      }
    }
  }

  // Priority-flood from the sea inward: every land cell receives a
  // downstream pointer, depressions become lakes, flow accumulates downhill,
  // and rivers are traced only where accumulation is large — so every river
  // is connected to a watershed and ends in a lake or the sea.
  generator.hydrology = function (grid, ctx) {
    const down = generator.HYDRO_DOWN;
    const w = Math.floor(grid.w / down),
      h = Math.floor(grid.h / down);
    const n = w * h;
    const hh = new Float32Array(n),
      land = new Uint8Array(n),
      lid = new Uint16Array(n);
    for (let j = 0; j < h; j++) {
      for (let i = 0; i < w; i++) {
        let s = 0,
          c = 0,
          l = 0;
        for (let b = 0; b < down; b++) {
          for (let a = 0; a < down; a++) {
            const k = (j * down + b) * grid.w + (i * down + a);
            if (grid.F[k] > 0) {
              s += grid.H[k];
              c++;
              l = grid.id[k];
            }
          }
        }
        const k = j * w + i;
        land[k] = c >= 3 ? 1 : 0;
        hh[k] = c ? s / c : 0;
        lid[k] = l;
      }
    }
    const wrapY = !!ctx.wrapY;
    const filled = new Float32Array(n),
      dir = new Int32Array(n).fill(-1),
      seen = new Uint8Array(n);
    const visitOrder = new Int32Array(n);
    let on = 0;
    const heap = new MinHeap(n >> 2);
    for (let k = 0; k < n; k++) {
      if (!land[k]) {
        seen[k] = 1;
        filled[k] = 0;
        continue;
      }
    }
    // seed: water cells adjacent to land
    const nb = [
      [1, 0],
      [-1, 0],
      [0, 1],
      [0, -1],
      [1, 1],
      [-1, -1],
      [1, -1],
      [-1, 1],
    ];
    for (let j = 0; j < h; j++) {
      for (let i = 0; i < w; i++) {
        const k = j * w + i;
        if (land[k]) {
          continue;
        }
        for (let q = 0; q < 4; q++) {
          let ii = i + nb[q][0],
            jj = j + nb[q][1];
          if (wrapY) {
            jj = (jj + h) % h;
          }
          if (ii < 0 || jj < 0 || ii >= w || jj >= h) {
            continue;
          }
          if (land[jj * w + ii]) {
            heap.push(-1, k);
            break;
          }
        }
      }
    }
    const eps = 1e-5;
    while (heap.n > 0) {
      const c = heap.pop();
      const ci = c % w,
        cj = (c / w) | 0;
      for (let q = 0; q < 8; q++) {
        let ii = ci + nb[q][0],
          jj = cj + nb[q][1];
        if (wrapY) {
          jj = (jj + h) % h;
        }
        if (ii < 0 || jj < 0 || ii >= w || jj >= h) {
          continue;
        }
        const k = jj * w + ii;
        if (seen[k]) {
          continue;
        }
        seen[k] = 1;
        filled[k] = Math.max(hh[k], (land[c] ? filled[c] : 0) + eps);
        dir[k] = c;
        visitOrder[on++] = k;
        heap.push(filled[k], k);
      }
    }
    // Cells contribute rainfall, not just area, where relief supplies a
    // precipitation field. Snowmelt and dry-season base flow keep some runoff.
    const cellW = grid.px * down;
    const rain = ctx.landmasses.map(mass => mass.rainAt);
    const variableRunoff = rain.some(Boolean);
    // accumulation (reverse topological sequence)
    const acc = new Float32Array(n);
    for (let t = on - 1; t >= 0; t--) {
      const k = visitOrder[t];
      const sample = rain[lid[k]];
      acc[k] += sample
        ? 0.11 + 1.88 * sample(grid.x0 + (k % w + 0.5) * cellW, grid.y0 + (Math.floor(k / w) + 0.5) * cellW)
        : 1;
      const d = dir[k];
      if (d >= 0 && land[d]) {
        acc[d] += acc[k];
      }
    }
    // Two converging ranges can trap a procedural lake across an entire
    // headland. Keep the stated barriers intact. This affects only synthetic
    // runoff, never an inland waterbody carved into the coastal field.
    const headlands = ctx.landmasses.map(mass => {
      const def = A9.anchors.landmass(mass.id);
      if (!def?.inlets?.ridges) return null;
      const { depth, x, halfSpanX } = mass.anchor;
      const cell = grid.px * down;
      return { left: (x-halfSpanX-depth*0.4)/cell, right: (x+halfSpanX+depth*0.4)/cell,
        top: def.inlets.edge === "north" ? 0 : h-depth*1.25/cell,
        bottom: def.inlets.edge === "north" ? depth*1.25/cell : h };
    });
    // lakes: filled depressions of meaningful size
    const lake = new Uint8Array(n);
    for (let k = 0; k < n; k++) {
      if (land[k] && filled[k] - hh[k] > 0.012) {
        const zone = headlands[lid[k]];
        if (zone && k % w >= zone.left && k % w <= zone.right && k/w >= zone.top && k/w <= zone.bottom) continue;
        lake[k] = 1;
      }
    }
    // remove tiny lakes (fewer than 10 cells at 0.75 px per unit)
    const minLakeCells = Math.max(3, Math.round(10 * generator.cellScale() ** 2));
    const comp = new Int32Array(n).fill(-1);
    const stack = [];
    for (let k = 0; k < n; k++) {
      if (!lake[k] || comp[k] >= 0) {
        continue;
      }
      const cells = [];
      stack.push(k);
      comp[k] = k;
      while (stack.length) {
        const c = stack.pop();
        cells.push(c);
        const ci = c % w,
          cj = (c / w) | 0;
        for (let q = 0; q < 4; q++) {
          const ii = ci + nb[q][0],
            jj = cj + nb[q][1];
          if (ii < 0 || jj < 0 || ii >= w || jj >= h) {
            continue;
          }
          const kk = jj * w + ii;
          if (lake[kk] && comp[kk] < 0) {
            comp[kk] = k;
            stack.push(kk);
          }
        }
      }
      if (cells.length < minLakeCells) {
        cells.forEach((c) => {
          lake[c] = 0;
        });
      }
    }
    // smooth lake coverage (two box-blur passes) so lake shores stay round when zoomed
    let lf = new Float32Array(n);
    for (let k = 0; k < n; k++) {
      lf[k] = lake[k];
    }
    for (let pass = 0; pass < 2; pass++) {
      const nx = new Float32Array(n);
      for (let j = 1; j < h - 1; j++) {
        for (let i = 1; i < w - 1; i++) {
          const k = j * w + i;
          nx[k] = (lf[k] * 4 + lf[k - 1] + lf[k + 1] + lf[k - w] + lf[k + w]) / 8;
        }
      }
      lf = nx;
    }
    // rivers
    const T = ctx.riverThreshold || 160;
    const noRivers = ctx.noRivers || {};
    const isRiver = new Uint8Array(n);
    for (let k = 0; k < n; k++) {
      if (
        land[k] &&
        acc[k] >= T &&
        !noRivers[ctx.landmasses[lid[k]] && ctx.landmasses[lid[k]].id]
      ) {
        isRiver[k] = 1;
      }
    }
    const hasUp = new Uint8Array(n);
    for (let k = 0; k < n; k++) {
      if (isRiver[k] && dir[k] >= 0) {
        hasUp[dir[k]] = 1;
      }
    }
    const used = new Uint8Array(n);
    const rivers = [];
    const toWorld = (k) => [
      grid.x0 + ((k % w) + 0.5) * cellW,
      grid.y0 + (((k / w) | 0) + 0.5) * cellW,
    ];
    const sources = [];
    for (let k = 0; k < n; k++) {
      if (isRiver[k] && !hasUp[k]) sources.push(k);
    }
    // Trace the longest catchments first, so tributaries join an established
    // channel instead of a minor branch masking the main stem.
    if (variableRunoff) {
      const distances = new Uint32Array(n);
      for (let i = 0; i < on; i++) {
        const k = visitOrder[i];
        distances[k] = lake[k] ? 0 : distances[dir[k]] + 1;
      }
      sources.sort((a, b) => distances[b] - distances[a]);
    }
    for (const k of sources) {
      let c = k;
      const pts = [],
        fl = [];
      while (c >= 0) {
        const p = toWorld(c);
        if (pts.length && Math.abs(p[1] - pts[pts.length - 1][1]) > cellW * 3) {
          break;
        } // seam crossing
        pts.push(p);
        fl.push(acc[c]);
        if (!land[c] || lake[c]) {
          if (rain[lid[k]] && pts.length > 1) {
            // A coarse coastal cell can be mostly sea while its centre is
            // still land. Terminate the channel at a sampled wet cell.
            if (!land[c]) extendOutlet(grid, p, down);
            fl[fl.length - 1] = fl[fl.length - 2];
          }
          break;
        }
        if (used[c]) {
          break;
        }
        used[c] = 1;
        c = dir[c];
      }
      const natural = !!rain[lid[k]];
      if (pts.length >= (natural ? 2 : Math.max(3, Math.round(4 * generator.cellScale())))) {
        rivers.push({ pts: pts, flow: fl, ...(natural && { natural }) });
      }
    }
    // smooth + meander
    const nM = new A9.Noise(A9.hashStr("meander" + (ctx.seed || "")));
    const junctions = new Map();
    rivers.forEach((r) => {
      let p = A9.chaikin(r.pts, 2, false);
      p = p.map((q, i) =>
        i === 0 || i === p.length - 1
          ? q
          : [
              q[0] + 2.2 * nM.n2(q[0] / 15, q[1] / 15),
              q[1] + 2.2 * nM.n2(q[0] / 15 + 9, q[1] / 15),
            ],
      );
      if (r.natural) {
        // Meandering moves the main stem off the original flood cell. Snap
        // subsequent tributaries to the same smoothed vertex at every zoom.
        const key = ([x, y]) => x + "|" + y;
        const meeting = junctions.get(key(r.pts.at(-1)));
        if (meeting) p[p.length - 1] = meeting;
        r.pts.forEach((point, index) => {
          const at = key(point);
          if (!junctions.has(at)) junctions.set(at, p[index * 4]);
        });
      }
      const fl = p.map((q, i) => r.flow[Math.min(r.flow.length - 1, Math.floor(i / 4))]);
      r.pts = p;
      r.flow = fl;
      r.T = T;
    });
    return {
      w: w,
      h: h,
      cell: cellW,
      x0: grid.x0,
      y0: grid.y0,
      lake: lake,
      lakeF: lf,
      acc: acc,
      land: land,
      rivers: rivers,
    };
  };
  generator.lakeAt = function (hyd, x, y) {
    if (!hyd) {
      return false;
    }
    const i = Math.floor((x - hyd.x0) / hyd.cell),
      j = Math.floor((y - hyd.y0) / hyd.cell);
    if (i < 0 || j < 0 || i >= hyd.w || j >= hyd.h) {
      return false;
    }
    return hyd.lake[j * hyd.w + i] === 1;
  };
  // smoothed lake coverage (bilinear) so lakes stay round at high zoom
  generator.lakeCover = function (hyd, x, y) {
    if (!hyd) {
      return 0;
    }
    const fx = (x - hyd.x0) / hyd.cell - 0.5,
      fy = (y - hyd.y0) / hyd.cell - 0.5;
    const i = Math.floor(fx),
      j = Math.floor(fy);
    if (i < 0 || j < 0 || i >= hyd.w - 1 || j >= hyd.h - 1) {
      return 0;
    }
    const tx = fx - i,
      ty = fy - j,
      L = hyd.lakeF || hyd.lake,
      w = hyd.w,
      k = j * w + i;
    return (
      ((L[k] * (1 - tx) + L[k + 1] * tx) * (1 - ty) +
        (L[k + w] * (1 - tx) + L[k + w + 1] * tx) * ty) *
      1.25
    );
  };

  // ---------------- statistics & anchors ----------------
  generator.stats = function (grid, ctx) {
    const lms = ctx.landmasses;
    const S = {};
    lms.forEach((L) => {
      S[L.id] = {
        id: L.id,
        cells: 0,
        sx: 0,
        sy: 0,
        sxx: 0,
        syy: 0,
        sxy: 0,
        bestF: -1,
        bx: 0,
        by: 0,
        bio: {},
        minX: 1e9,
        maxX: -1e9,
        minY: 1e9,
        maxY: -1e9,
        hN: 0,
        hS: 0,
        nN: 0,
        nS: 0,
        bioN: {},
        bioS: {},
      };
    });
    const px = grid.px;
    let landCells = 0;
    for (let j = 0; j < grid.h; j++) {
      for (let i = 0; i < grid.w; i++) {
        const k = j * grid.w + i;
        if (grid.F[k] <= 0) {
          continue;
        }
        landCells++;
        const L = lms[grid.id[k]];
        if (!L) {
          continue;
        }
        const s = S[L.id];
        const x = grid.x0 + (i + 0.5) * px;
        let y = grid.y0 + (j + 0.5) * px;
        const yy = L.wrapY ? L.fy(y) : y;
        s.cells++;
        s.sx += x;
        s.sy += yy;
        s.sxx += x * x;
        s.syy += yy * yy;
        s.sxy += x * yy;
        s.minX = Math.min(s.minX, x);
        s.maxX = Math.max(s.maxX, x);
        s.minY = Math.min(s.minY, yy);
        s.maxY = Math.max(s.maxY, yy);
        if (grid.F[k] > s.bestF) {
          s.bestF = grid.F[k];
          s.bx = x;
          s.by = y;
        }
        const b = grid.bio[k];
        s.bio[b] = (s.bio[b] || 0) + 1;
        if (L.anchor && L.anchor.y !== undefined) {
          const divide = L.divideY !== undefined ? L.divideY : L.anchor.y;
          if (yy < divide) {
            s.hN += grid.H[k];
            s.nN++;
            s.bioN[b] = (s.bioN[b] || 0) + 1;
          } else {
            s.hS += grid.H[k];
            s.nS++;
            s.bioS[b] = (s.bioS[b] || 0) + 1;
          }
        }
      }
    }
    Object.values(S).forEach((s) => {
      if (!s.cells) {
        return;
      }
      s.area = s.cells * px * px;
      s.cx = s.sx / s.cells;
      s.cy = s.sy / s.cells;
      const vxx = s.sxx / s.cells - s.cx * s.cx,
        vyy = s.syy / s.cells - s.cy * s.cy,
        vxy = s.sxy / s.cells - s.cx * s.cy;
      s.angle = 0.5 * Math.atan2(2 * vxy, vxx - vyy);
      s.elongation = Math.sqrt(Math.max(vxx, vyy) / Math.max(1, Math.min(vxx, vyy)));
    });
    return { byId: S, landFraction: landCells / (grid.w * grid.h) };
  };

  // densest cell of a set of biomes within one landmass — a label anchor that is always inside the region
  generator.biomePeak = function (grid, ctx, lmId, bios, radius) {
    const idx = ctx.landmasses.findIndex((L) => L.id === lmId);
    const step = 6,
      r = Math.round(radius / grid.px);
    let best = -1,
      bx = 0,
      by = 0;
    const set = {};
    bios.forEach((b) => {
      set[b] = 1;
    });
    for (let j = 0; j < grid.h; j += step) {
      for (let i = 0; i < grid.w; i += step) {
        const k = j * grid.w + i;
        if (grid.id[k] !== idx || !set[grid.bio[k]]) {
          continue;
        }
        let c = 0;
        for (let b = -r; b <= r; b += 4) {
          for (let a = -r; a <= r; a += 4) {
            const ii = i + a,
              jj = j + b;
            if (ii < 0 || jj < 0 || ii >= grid.w || jj >= grid.h) {
              continue;
            }
            const kk = jj * grid.w + ii;
            if (grid.id[kk] === idx && set[grid.bio[kk]]) {
              c++;
            }
          }
        }
        if (c > best) {
          best = c;
          bx = grid.x0 + (i + 0.5) * grid.px;
          by = grid.y0 + (j + 0.5) * grid.px;
        }
      }
    }
    return best > 0 ? { x: bx, y: by, score: best } : null;
  };
  generator.sampleGrid = function (grid, x, y) {
    const i = Math.floor((x - grid.x0) / grid.px),
      j = Math.floor((y - grid.y0) / grid.px);
    if (i < 0 || j < 0 || i >= grid.w || j >= grid.h) {
      return null;
    }
    const k = j * grid.w + i;
    return { F: grid.F[k], H: grid.H[k], id: grid.id[k], bio: grid.bio[k] };
  };

  // Look for open water around a proposed label, inside any bearing stated by the records.
  generator.openWaterLabel = function (realm, at) {
    const { grid, landmasses } = realm;
    const coast = at.near ? landmasses.find((land) => land.id === at.near)?.anchor : null;
    if (at.near && !coast) {
      return null;
    }
    const [west, east] = at.longitude;
    const [north, south] = at.latitude;
    const left = Math.max(100, west * A9.W), right = Math.min(A9.W - 100, east * A9.W);
    const top = Math.max(100, north * A9.H), bottom = Math.min(A9.H - 100, south * A9.H);
    const maxDistance = coast ? Math.max(coast.rx, coast.ry) + 160 : Infinity;
    const clearance = [[0, 0], [32, 0], [-32, 0], [0, 18], [0, -18]];
    for (let step = 0; step < 256; step++) {
      const angle = step * 2.399963, distance = 24 * Math.sqrt(step);
      const x = A9.clamp(at.x + Math.cos(angle) * distance, left, right);
      const y = A9.clamp(at.y + Math.sin(angle) * distance, top, bottom);
      if (coast && Math.hypot(x - coast.x, y - coast.y) > maxDistance) {
        continue;
      }
      if (clearance.every(([dx, dy]) => (generator.sampleGrid(grid, x + dx, y + dy)?.F ?? 1) <= 0)) {
        return { x, y };
      }
    }
    return null;
  };

  // nearest coastal land point to (x, y) belonging to landmass idx
  generator.nearestCoast = function (grid, x, y, idx, maxR, accepts) {
    const px = grid.px;
    const ci = Math.floor((x - grid.x0) / px),
      cj = Math.floor((y - grid.y0) / px);
    const R = Math.ceil((maxR || 200) / px);
    let best = 1e9,
      bx = x,
      by = y;
    for (let r = 0; r <= R; r += 1) {
      for (let b = -r; b <= r; b++) {
        for (let a = -r; a <= r; a++) {
          if (Math.max(Math.abs(a), Math.abs(b)) !== r) {
            continue;
          }
          const i = ci + a,
            j = cj + b;
          if (i < 1 || j < 1 || i >= grid.w - 1 || j >= grid.h - 1) {
            continue;
          }
          const k = j * grid.w + i;
          if (grid.F[k] <= 0 || (idx !== undefined && idx >= 0 && grid.id[k] !== idx)) {
            continue;
          }
          if (
            grid.F[k + 1] > 0 &&
            grid.F[k - 1] > 0 &&
            grid.F[k + grid.w] > 0 &&
            grid.F[k - grid.w] > 0
          ) {
            continue;
          }
          const d = a * a + b * b;
          if (d < best) {
            const candidateX = grid.x0 + (i + 0.5) * px;
            const candidateY = grid.y0 + (j + 0.5) * px;
            if (accepts && !accepts(candidateX, candidateY)) continue;
            best = d;
            bx = candidateX;
            by = candidateY;
          }
        }
      }
      if (best < 1e9 && r * r > best) {
        break;
      }
    }
    return best < 1e9 ? { x: bx, y: by } : null;
  };

  // ---------------- routing ----------------
  generator.ROUTE_CELL = 8;
  generator.costGrid = function (depthPx, gridW, gridH, gridPx, extraBlock, vortices) {
    const c = generator.ROUTE_CELL;
    const w = Math.ceil(W / c),
      h = Math.ceil(H / c);
    const cost = new Float32Array(w * h);
    for (let j = 0; j < h; j++) {
      for (let i = 0; i < w; i++) {
        const gi = Math.min(gridW - 1, Math.floor(((i + 0.5) * c) / gridPx)),
          gj = Math.min(gridH - 1, Math.floor(((j + 0.5) * c) / gridPx));
        const dWorld = depthPx[gj * gridW + gi] * gridPx;
        let v;
        if (dWorld < 9) {
          v = Infinity;
        } else {
          v = 1 + (dWorld < 45 ? -0.25 : 0) + (dWorld > 260 ? 0.15 : 0);
        }
        cost[j * w + i] = v;
      }
    }
    if (extraBlock) {
      extraBlock.forEach((b) => {
        const i0 = Math.max(0, Math.floor((b[0] - b[2]) / c)),
          i1 = Math.min(w - 1, Math.ceil((b[0] + b[2]) / c));
        const j0 = Math.max(0, Math.floor((b[1] - b[2]) / c)),
          j1 = Math.min(h - 1, Math.ceil((b[1] + b[2]) / c));
        for (let j = j0; j <= j1; j++) {
          for (let i = i0; i <= i1; i++) {
            if (Math.hypot(i * c - b[0], j * c - b[1]) < b[2]) {
              cost[j * w + i] = Infinity;
            }
          }
        }
      });
    }
    if (vortices) {
      vortices.forEach((v) => {
        const R = v.r * 1.4;
        const i0 = Math.max(0, Math.floor((v.x - R) / c)),
          i1 = Math.min(w - 1, Math.ceil((v.x + R) / c));
        const j0 = Math.max(0, Math.floor((v.y - R) / c)),
          j1 = Math.min(h - 1, Math.ceil((v.y + R) / c));
        for (let j = j0; j <= j1; j++) {
          for (let i = i0; i <= i1; i++) {
            const d = Math.hypot(i * c - v.x, j * c - v.y);
            if (d < R && isFinite(cost[j * w + i])) {
              cost[j * w + i] += 6 * (1 - d / R);
            }
          }
        }
      });
    }
    // label connected open water (east–west wrapping) so endpoints never snap into enclosed pockets
    const comp = new Int32Array(w * h).fill(-1);
    const sizes = [];
    const stack = new Int32Array(w * h);
    for (let k = 0; k < w * h; k++) {
      if (!isFinite(cost[k]) || comp[k] >= 0) {
        continue;
      }
      const id = sizes.length;
      let sp = 0,
        n = 0;
      stack[sp++] = k;
      comp[k] = id;
      while (sp) {
        const q = stack[--sp];
        n++;
        const i = q % w,
          j = (q / w) | 0;
        const nb = [
          ((i + 1) % w) + j * w,
          ((i - 1 + w) % w) + j * w,
          j > 0 ? q - w : -1,
          j < h - 1 ? q + w : -1,
        ];
        for (const kk of nb) {
          if (kk >= 0 && comp[kk] < 0 && isFinite(cost[kk])) {
            comp[kk] = id;
            stack[sp++] = kk;
          }
        }
      }
      sizes.push(n);
    }
    let main = 0;
    sizes.forEach((n, i) => {
      if (n > sizes[main]) {
        main = i;
      }
    });
    return { w: w, h: h, c: c, cost: cost, comp: comp, main: main };
  };
  generator.astar = function (cg, ax, ay, bx, by, opts) {
    opts = opts || {};
    const w = cg.w,
      h = cg.h,
      c = cg.c,
      cost = cg.cost;
    const wrapX = opts.wrapX !== false;
    const open = (k) => isFinite(cost[k]) && (!cg.comp || cg.comp[k] === cg.main);
    const snap = (x, y) => {
      // nearest cell of the main open sea
      let i = A9.clamp(Math.floor(x / c), 0, w - 1),
        j = A9.clamp(Math.floor(y / c), 0, h - 1);
      if (open(j * w + i)) {
        return j * w + i;
      }
      for (let r = 1; r < 40; r++) {
        let best = -1,
          bd = 1e9;
        for (let b = -r; b <= r; b++) {
          for (let a = -r; a <= r; a++) {
            if (Math.max(Math.abs(a), Math.abs(b)) !== r) {
              continue;
            }
            const ii = (((i + a) % w) + w) % w,
              jj = j + b;
            if (jj < 0 || jj >= h) {
              continue;
            }
            if (open(jj * w + ii) && a * a + b * b < bd) {
              bd = a * a + b * b;
              best = jj * w + ii;
            }
          }
        }
        if (best >= 0) {
          return best;
        }
      }
      return -1;
    };
    const s = snap(ax, ay),
      t = snap(bx, by);
    if (s < 0 || t < 0) {
      return null;
    }
    const ti = t % w,
      tj = (t / w) | 0;
    const g = new Float32Array(w * h).fill(Infinity),
      from = new Int32Array(w * h).fill(-1),
      closed = new Uint8Array(w * h);
    const heur = (k) => {
      const i = k % w,
        j = (k / w) | 0;
      let dx = Math.abs(i - ti);
      if (wrapX) {
        dx = Math.min(dx, w - dx);
      }
      return Math.hypot(dx, j - tj) * 0.75;
    };
    const heap = new MinHeap(4096);
    g[s] = 0;
    heap.push(heur(s), s);
    const nb = [
      [1, 0, 1],
      [-1, 0, 1],
      [0, 1, 1],
      [0, -1, 1],
      [1, 1, 1.414],
      [-1, -1, 1.414],
      [1, -1, 1.414],
      [-1, 1, 1.414],
    ];
    let found = false,
      it = 0;
    while (heap.n > 0 && it++ < 200000) {
      const k = heap.pop();
      if (closed[k]) {
        continue;
      }
      closed[k] = 1;
      if (k === t) {
        found = true;
        break;
      }
      const i = k % w,
        j = (k / w) | 0;
      for (let q = 0; q < 8; q++) {
        let ii = i + nb[q][0];
        const jj = j + nb[q][1];
        if (jj < 0 || jj >= h) {
          continue;
        }
        if (wrapX) {
          ii = (ii + w) % w;
        } else if (ii < 0 || ii >= w) {
          continue;
        }
        const kk = jj * w + ii;
        const cc = cost[kk];
        if (!isFinite(cc) || closed[kk]) {
          continue;
        }
        const ng = g[k] + nb[q][2] * cc;
        if (ng < g[kk]) {
          g[kk] = ng;
          from[kk] = k;
          heap.push(ng + heur(kk), kk);
        }
      }
    }
    if (!found) {
      return null;
    }
    const cells = [];
    for (let k = t; k >= 0; k = from[k]) {
      cells.push(k);
    }
    cells.reverse();
    // unwrap x so polylines crossing the east-west seam stay continuous
    const pts = [];
    let offset = 0,
      prevI = null;
    for (const k of cells) {
      const i = k % w,
        j = (k / w) | 0;
      if (prevI !== null && Math.abs(i - prevI) > w / 2) {
        offset += i < prevI ? w : -w;
      }
      prevI = i;
      pts.push([(i + offset + 0.5) * c, (j + 0.5) * c]);
    }
    // string-pull with line-of-sight checks
    const los = (p, q) => {
      const n = Math.ceil(Math.hypot(q[0] - p[0], q[1] - p[1]) / (c * 0.5));
      for (let s2 = 1; s2 < n; s2++) {
        const x = p[0] + ((q[0] - p[0]) * s2) / n,
          y = p[1] + ((q[1] - p[1]) * s2) / n;
        const ii = ((Math.floor(x / c) % w) + w) % w,
          jj = Math.floor(y / c);
        if (jj < 0 || jj >= h || !isFinite(cost[jj * w + ii]) || cost[jj * w + ii] > 3) {
          return false;
        }
      }
      return true;
    };
    const simp = [pts[0]];
    let a = 0;
    while (a < pts.length - 1) {
      let b = Math.min(pts.length - 1, a + 40);
      while (b > a + 1 && !los(pts[a], pts[b])) {
        b--;
      }
      simp.push(pts[b]);
      a = b;
    }
    simp[0] = [ax + (offset && 0), ay]; // keep true endpoints
    simp[simp.length - 1] = [bx + offset * c, by];
    const smooth = opts.smooth !== false && simp.length > 2 ? A9.catmull(simp, false, 8) : simp;
    return { pts: smooth, wraps: offset !== 0, cost: g[t] };
  };

  // ---------------- the shared medium: vortices, currents, bridge basins ----------------
  // `depths` are the water-depth fields of every realm; the medium is the water that is open
  // in all of them. `id` names its regeneration counter in state.gen.
  generator.medium = function (state, depths, gw, gh, gpx, id) {
    const R = A9.Rand([
      state.seed,
      id || "medium",
      (state.gen && id && state.gen[id] && state.gen[id].terrain) || 0,
    ]);
    const both = (x, y) => {
      const i = A9.clamp(Math.floor(x / gpx), 0, gw - 1),
        j = A9.clamp(Math.floor(y / gpx), 0, gh - 1);
      const k = j * gw + i;
      let deepest = Infinity;
      for (let d = 0; d < depths.length; d++) {
        deepest = Math.min(deepest, depths[d][k]);
      }
      return deepest * gpx;
    };
    // standing vortices (proposed): deep water in EVERY realm
    const vort = [];
    for (let t = 0; t < 4000 && vort.length < 5; t++) {
      const x = R.range(120, W - 120),
        y = R.range(180, H - 180);
      const d = both(x, y);
      if (d < 95) {
        continue;
      }
      if (vort.some((v) => Math.hypot(v.x - x, v.y - y) < 360)) {
        continue;
      }
      vort.push({ x: x, y: y, r: Math.min(d * 0.55, R.range(38, 62)), spin: R.sign() });
    }
    // bridge candidate basins: water in every realm, spread out
    const basins = [];
    for (let t = 0; t < 6000 && basins.length < 9; t++) {
      const x = R.range(150, W - 150),
        y = R.range(260, H - 260);
      const d = both(x, y);
      if (d < 70) {
        continue;
      }
      if (basins.some((b) => Math.hypot(b.x - x, b.y - y) < 280)) {
        continue;
      }
      if (vort.some((v) => Math.hypot(v.x - x, v.y - y) < v.r + 120)) {
        continue;
      }
      basins.push({ x: x, y: y, room: d });
    }
    // currents: curl-noise streamlines deflected around every realm's coasts
    const nP = new A9.Noise(A9.hashStr(state.seed + "currents"));
    const vel = (x, y) => {
      const e = 6;
      const psi = (xx, yy) => nP.fbm(xx / 520, yy / 520, 3) * 900;
      let vx = (psi(x, y + e) - psi(x, y - e)) / (2 * e),
        vy = -(psi(x + e, y) - psi(x - e, y)) / (2 * e);
      for (const v of vort) {
        const dx = x - v.x,
          dy = y - v.y,
          d = Math.hypot(dx, dy);
        const s = v.spin * 2.2 * Math.exp(-(d / (v.r * 2.2)) * (d / (v.r * 2.2)));
        vx += (-dy / (d + 1)) * s;
        vy += (dx / (d + 1)) * s;
      }
      // coastal deflection: remove the component that points into land
      const d0 = both(x, y);
      if (d0 < 70) {
        const gx = both(x + 8, y) - both(x - 8, y),
          gy = both(x, y + 8) - both(x, y - 8);
        const gl = Math.hypot(gx, gy) || 1;
        const nx = gx / gl,
          ny = gy / gl;
        const into = vx * nx + vy * ny;
        if (into < 0) {
          const k = 1 - d0 / 70;
          vx -= into * nx * k * 1.3;
          vy -= into * ny * k * 1.3;
        }
      }
      return [vx, vy];
    };
    const lines = [];
    for (let j = 0; j < 20; j++) {
      for (let i = 0; i < 32; i++) {
        let x = (i + 0.5 + R.range(-0.4, 0.4)) * (W / 32),
          y = (j + 0.5 + R.range(-0.4, 0.4)) * (H / 20);
        if (both(x, y) < 30) {
          continue;
        }
        const pts = [[x, y]];
        for (let s = 0; s < 34; s++) {
          const v = vel(x, y);
          const l = Math.hypot(v[0], v[1]) || 1;
          x += (v[0] / l) * 9;
          y += (v[1] / l) * 9;
          if (x < 0 || y < 0 || x > W || y > H || both(x, y) < 14) {
            break;
          }
          pts.push([x, y]);
        }
        if (pts.length > 8) {
          lines.push({ pts: pts, speed: 0.6 + 0.8 * R.next() });
        }
      }
    }
    return { vortices: vort, basins: basins, currents: lines, depthBoth: both };
  };
  A9.gen = generator;
})((window.A9 = window.A9 || {}));
