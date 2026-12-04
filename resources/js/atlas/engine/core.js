/* Atlas core utilities.
 * Classic (non-module) scripts sharing the window.A9 namespace so the atlas
 * still runs straight from file:// without a server or build step. */
(function (A9) {
  "use strict";

  // World frame shared by both realms (flat projection, deliberately not to scale).
  A9.W = 2048;
  A9.H = 1280;

  // ---------- hashing & seeded randomness ----------
  A9.hashStr = function (s) {
    s = String(s);
    let h = 2166136261 >>> 0;
    for (let i = 0; i < s.length; i++) {
      h ^= s.charCodeAt(i);
      h = Math.imul(h, 16777619);
    }
    h ^= h >>> 15;
    h = Math.imul(h, 0x2c1b3c6d);
    h ^= h >>> 12;
    h = Math.imul(h, 0x297a2d39);
    h ^= h >>> 15;
    return h >>> 0;
  };
  A9.mulberry32 = function (a) {
    a = a >>> 0;
    return function () {
      a = (a + 0x6d2b79f5) >>> 0;
      let t = a;
      t = Math.imul(t ^ (t >>> 15), t | 1);
      t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  };

  // rng(seed, 'landmass', 'coast', 3) -> deterministic stream for that key path
  A9.rng = function () {
    return A9.mulberry32(A9.hashStr(Array.prototype.join.call(arguments, "|")));
  };
  A9.Rand = function (seedParts) {
    const r = A9.rng.apply(null, seedParts);
    return {
      next: r,
      range: (a, b) => a + (b - a) * r(),
      int: (a, b) => Math.floor(a + (b - a + 1) * r()),
      pick: (arr) => arr[Math.floor(r() * arr.length)],
      sign: () => (r() < 0.5 ? -1 : 1),
      gauss: () => {
        let u = 0;
        for (let i = 0; i < 4; i++) {
          u += r();
        }
        return (u - 2) / 0.58;
      },
    };
  };

  // ---------- simplex noise (2D) ----------
  const F2 = 0.5 * (Math.sqrt(3) - 1);
  const G2 = (3 - Math.sqrt(3)) / 6;
  const GX = new Float32Array([1, -1, 1, -1, 1, -1, 0, 0, 0.7071, -0.7071, 0.7071, -0.7071]);
  const GY = new Float32Array([1, 1, -1, -1, 0, 0, 1, -1, 0.7071, 0.7071, -0.7071, -0.7071]);
  function Noise(seed) {
    const r = A9.mulberry32(typeof seed === "number" ? seed : A9.hashStr(seed));
    const p = new Uint8Array(256);
    for (let i = 0; i < 256; i++) {
      p[i] = i;
    }
    for (let i = 255; i > 0; i--) {
      const j = Math.floor(r() * (i + 1));
      const t = p[i];
      p[i] = p[j];
      p[j] = t;
    }
    this.perm = new Uint8Array(512);
    this.pm12 = new Uint8Array(512);
    for (let i = 0; i < 512; i++) {
      this.perm[i] = p[i & 255];
      this.pm12[i] = this.perm[i] % 12;
    }
    this.ox = r() * 1000;
    this.oy = r() * 1000;
  }
  Noise.prototype.n2 = function (xin, yin) {
    const perm = this.perm,
      pm12 = this.pm12;
    const s = (xin + yin) * F2;
    const i = Math.floor(xin + s),
      j = Math.floor(yin + s);
    const t = (i + j) * G2;
    const x0 = xin - (i - t),
      y0 = yin - (j - t);
    let i1, j1;
    if (x0 > y0) {
      i1 = 1;
      j1 = 0;
    } else {
      i1 = 0;
      j1 = 1;
    }
    const x1 = x0 - i1 + G2,
      y1 = y0 - j1 + G2;
    const x2 = x0 - 1 + 2 * G2,
      y2 = y0 - 1 + 2 * G2;
    const ii = i & 255,
      jj = j & 255;
    let n0 = 0,
      n1 = 0,
      n2 = 0;
    let t0 = 0.5 - x0 * x0 - y0 * y0;
    if (t0 > 0) {
      const g = pm12[ii + perm[jj]];
      t0 *= t0;
      n0 = t0 * t0 * (GX[g] * x0 + GY[g] * y0);
    }
    let t1 = 0.5 - x1 * x1 - y1 * y1;
    if (t1 > 0) {
      const g = pm12[ii + i1 + perm[jj + j1]];
      t1 *= t1;
      n1 = t1 * t1 * (GX[g] * x1 + GY[g] * y1);
    }
    let t2 = 0.5 - x2 * x2 - y2 * y2;
    if (t2 > 0) {
      const g = pm12[ii + 1 + perm[jj + 1]];
      t2 *= t2;
      n2 = t2 * t2 * (GX[g] * x2 + GY[g] * y2);
    }
    return 70 * (n0 + n1 + n2);
  };

  // Fractal sum, roughly in [-1, 1].
  Noise.prototype.fbm = function (x, y, oct, lac, gain) {
    lac = lac || 2.0;
    gain = gain || 0.5;
    let a = 1,
      f = 1,
      s = 0,
      norm = 0;
    x += this.ox;
    y += this.oy;
    const whole = Math.floor(oct);
    for (let o = 0; o < whole; o++) {
      s += a * this.n2(x * f, y * f);
      norm += a;
      a *= gain;
      f *= lac;
    }
    const frac = oct - whole; // fractional octave fades detail in smoothly on zoom
    if (frac > 0.01) {
      s += frac * a * this.n2(x * f, y * f);
      norm += frac * a;
    }
    return s / norm;
  };

  // Ridged multifractal in [0, 1] — sharp crests for mountain belts.
  Noise.prototype.ridged = function (x, y, oct) {
    let a = 0.5,
      f = 1,
      s = 0,
      w = 1,
      norm = 0;
    x += this.ox * 0.7;
    y += this.oy * 0.7;
    for (let o = 0; o < oct; o++) {
      let n = 1 - Math.abs(this.n2(x * f, y * f));
      n *= n;
      n *= w;
      w = Math.min(1, Math.max(0, n * 2));
      s += n * a;
      norm += a;
      a *= 0.5;
      f *= 2.03;
    }
    return s / norm;
  };
  A9.Noise = Noise;

  // ---------- math ----------
  A9.clamp = (v, a, b) => (v < a ? a : v > b ? b : v);
  A9.lerp = (a, b, t) => a + (b - a) * t;
  A9.smooth = function (e0, e1, x) {
    const t = A9.clamp((x - e0) / (e1 - e0), 0, 1);
    return t * t * (3 - 2 * t);
  };
  A9.smin = function (a, b, k) {
    // polynomial smooth min
    const h = A9.clamp(0.5 + (0.5 * (b - a)) / k, 0, 1);
    return A9.lerp(b, a, h) - k * h * (1 - h);
  };
  A9.smax = (a, b, k) => -A9.smin(-a, -b, k);

  // Distance from p to segment ab; returns {d, t}
  A9.segDist = function (px, py, ax, ay, bx, by) {
    const dx = bx - ax,
      dy = by - ay;
    const L = dx * dx + dy * dy;
    let t = L > 0 ? ((px - ax) * dx + (py - ay) * dy) / L : 0;
    t = t < 0 ? 0 : t > 1 ? 1 : t;
    const qx = ax + t * dx - px,
      qy = ay + t * dy - py;
    return { d: Math.sqrt(qx * qx + qy * qy), t: t };
  };

  // Catmull-Rom spline through points; closed or open. Returns dense polyline.
  A9.catmull = function (pts, closed, per) {
    per = per || 12;
    const out = [];
    const n = pts.length;
    const get = (i) => (closed ? pts[(i + n) % n] : pts[A9.clamp(i, 0, n - 1)]);
    const segs = closed ? n : n - 1;
    for (let i = 0; i < segs; i++) {
      const p0 = get(i - 1),
        p1 = get(i),
        p2 = get(i + 1),
        p3 = get(i + 2);
      for (let k = 0; k < per; k++) {
        const t = k / per,
          t2 = t * t,
          t3 = t2 * t;
        out.push([
          0.5 *
            (2 * p1[0] +
              (-p0[0] + p2[0]) * t +
              (2 * p0[0] - 5 * p1[0] + 4 * p2[0] - p3[0]) * t2 +
              (-p0[0] + 3 * p1[0] - 3 * p2[0] + p3[0]) * t3),
          0.5 *
            (2 * p1[1] +
              (-p0[1] + p2[1]) * t +
              (2 * p0[1] - 5 * p1[1] + 4 * p2[1] - p3[1]) * t2 +
              (-p0[1] + 3 * p1[1] - 3 * p2[1] + p3[1]) * t3),
        ]);
      }
    }
    if (!closed) {
      out.push(pts[n - 1].slice());
    }
    return out;
  };
  A9.polyLength = function (pts, closed) {
    let L = 0;
    for (let i = 1; i < pts.length; i++) {
      L += Math.hypot(pts[i][0] - pts[i - 1][0], pts[i][1] - pts[i - 1][1]);
    }
    if (closed) {
      L += Math.hypot(pts[0][0] - pts[pts.length - 1][0], pts[0][1] - pts[pts.length - 1][1]);
    }
    return L;
  };

  // Point at fraction u (0..1) along a closed polyline, with tangent angle.
  A9.pointAlong = function (pts, u, closed) {
    const n = pts.length;
    const segs = [];
    let L = 0;
    const count = closed ? n : n - 1;
    for (let i = 0; i < count; i++) {
      const a = pts[i],
        b = pts[(i + 1) % n];
      const l = Math.hypot(b[0] - a[0], b[1] - a[1]);
      segs.push(l);
      L += l;
    }
    let target = (((u % 1) + 1) % 1) * L;
    for (let i = 0; i < count; i++) {
      if (target <= segs[i] || i === count - 1) {
        const a = pts[i],
          b = pts[(i + 1) % n];
        const t = segs[i] > 0 ? target / segs[i] : 0;
        return {
          x: a[0] + (b[0] - a[0]) * t,
          y: a[1] + (b[1] - a[1]) * t,
          ang: Math.atan2(b[1] - a[1], b[0] - a[0]),
        };
      }
      target -= segs[i];
    }
    return { x: pts[0][0], y: pts[0][1], ang: 0 };
  };
  A9.chaikin = function (pts, iters, closed) {
    let p = pts;
    for (let k = 0; k < iters; k++) {
      const q = [];
      const n = p.length;
      if (!closed) {
        q.push(p[0]);
      }
      const lim = closed ? n : n - 1;
      for (let i = 0; i < lim; i++) {
        const a = p[i],
          b = p[(i + 1) % n];
        q.push([0.75 * a[0] + 0.25 * b[0], 0.75 * a[1] + 0.25 * b[1]]);
        q.push([0.25 * a[0] + 0.75 * b[0], 0.25 * a[1] + 0.75 * b[1]]);
      }
      if (!closed) {
        q.push(p[n - 1]);
      }
      p = q;
    }
    return p;
  };
  A9.pointInPoly = function (x, y, poly) {
    let inside = false;
    for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      const xi = poly[i][0],
        yi = poly[i][1],
        xj = poly[j][0],
        yj = poly[j][1];
      if (yi > y !== yj > y && x < ((xj - xi) * (y - yi)) / (yj - yi) + xi) {
        inside = !inside;
      }
    }
    return inside;
  };
  A9.convexHull = function (points) {
    const p = points.map((q) => [q[0], q[1]]).sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    if (p.length < 3) {
      return p;
    }
    const cross = (o, a, b) => (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0]);
    const lower = [],
      upper = [];
    for (const q of p) {
      while (lower.length >= 2 && cross(lower[lower.length - 2], lower[lower.length - 1], q) <= 0) {
        lower.pop();
      }
      lower.push(q);
    }
    for (let i = p.length - 1; i >= 0; i--) {
      const q = p[i];
      while (upper.length >= 2 && cross(upper[upper.length - 2], upper[upper.length - 1], q) <= 0) {
        upper.pop();
      }
      upper.push(q);
    }
    upper.pop();
    lower.pop();
    return lower.concat(upper);
  };
  A9.hexToRgb = function (h) {
    const n = parseInt(h.replace("#", ""), 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
  };
  A9.mix3 = (a, b, t) => [
    a[0] + (b[0] - a[0]) * t,
    a[1] + (b[1] - a[1]) * t,
    a[2] + (b[2] - a[2]) * t,
  ];

  // Tiny event bus so modules don't reach into each other directly.
  const handlers = new Map();
  A9.on = (ev, fn) => {
    if (!handlers.has(ev)) {
      handlers.set(ev, new Set());
    }
    const listeners = handlers.get(ev);
    listeners.add(fn);
    return () => listeners.delete(fn);
  };
  A9.emit = (ev, data) => {
    handlers.get(ev)?.forEach((fn) => {
      try {
        fn(data);
      } catch (e) {
        console.error("[A9]", ev, e);
      }
    });
  };

  // Cooperative scheduling: yields to the browser so long generation passes
  // never freeze the UI.
  A9.yieldFrame = () => new Promise((res) => setTimeout(res, 0));
  A9.fmtSeed = (s) => String(s).slice(0, 40);
})((window.A9 = window.A9 || {}));
