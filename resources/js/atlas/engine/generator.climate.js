/* generator.climate — a landmass's biomes from data.
 *
 * A climate is an ordered list of rules, `{biome, when?}`. The first rule whose `when`
 * holds at a point gives the biome there; the last rule has no `when` and is the fallback.
 * `when` is a set of conditions that must all hold:
 *
 *   elev {gt, lt}      elevation 0..1
 *   shore {gt, lt}     signed distance to the coast (world units; > 0 is land)
 *   noise {…}          a noise threshold (or a list of them): kind fbm | ridged | n2,
 *                      scale, oct, off [x, y], gt | lt, shift {field: k} (moves the
 *                      threshold by k times a field, e.g. {"active": -0.12})
 *   moist, arid        the landmass's moisture and aridity fields {gt, lt}
 *   volcanic, active   influence of volcano belts and of active cones {gt, lt}
 *   zone               a named region of the landmass, or a list of them
 *   centre {lt}        distance from an island's centre, as a fraction of its size
 *   area {at, rx, ry, wobble?}   an elliptical stretch of the map, in map units (or a list
 *                      of them: any one holds); its edge is roughened by `wobble` units
 *
 * Zones: terrace (plateau terraces), basin (a shielded basin), divide-north and
 * divide-south (either side of a basin's divide), crater (a caldera floor), hollow
 * (the interior ring of a seam continent). A zone needs the relief that defines it; a
 * rule naming a zone the landmass lacks is rejected when the landmass is built.
 *
 * Conditions are compiled once per landmass into closures; per cell the interpreter only
 * walks the rule list. */
(function (A9) {
  "use strict";

  const generator = A9.gen;
  const { clamp, smooth } = A9;

  const biomeId = (name) => {
    const id = generator.BIOMES.findIndex((biome) => biome[0] === name);
    if (id < 0) {
      throw new Error("Unknown biome: " + name);
    }
    return id;
  };
  generator.biomeId = biomeId;

  // Sample the actual uplands upstream of prevailing winds on a coarse
  // world-aligned lattice. All workers and detail tiles interpolate the same
  // rain shadow, including where a drainage basin crosses a worker boundary.
  function precipitation(L, climate) {
    const [dx, dy] = climate.wind || [1, L.Rt.range(-0.42, 0.42)];
    const length = Math.hypot(dx, dy) || 1;
    const step = 12;
    const { rx, ry } = L.anchor;
    const reach = Math.min(170, Math.min(rx, ry) * 0.63);
    const field = new Map();
    function sample(i, j) {
      const key = i + j * 8192;
      if (field.has(key)) return field.get(key);
      const x = i * step, y = j * step;
      const shore = L.F(x, y, 4);
      const height = shore > 0 ? L.elev(x, y, shore, 5) : 0;
      let barrier = 0, upwind = 0;
      for (let n = 1; n <= 6; n++) {
        const distance = n * reach / 6;
        const px = x - distance * dx / length, py = y - distance * dy / length;
        const f = L.F(px, py, 4);
        if (f <= 0) break;
        const elevation = L.elev(px, py, f, 5);
        if (n === 1) upwind = elevation;
        barrier = Math.max(barrier, elevation - distance * 0.0015);
      }
      const uplift = Math.max(0, height - upwind);
      const shadow = Math.max(0, barrier - height);
      const rain = clamp(0.52 + 0.52 * uplift - 0.88 * shadow + 0.12 * smooth(60, 0, shore), 0, 1);
      field.set(key, rain);
      return rain;
    }
    return (x, y) => {
      const i = Math.floor(x / step), j = Math.floor(y / step);
      const u = x / step - i, v = y / step - j;
      return A9.lerp(A9.lerp(sample(i,j), sample(i+1,j), u), A9.lerp(sample(i,j+1), sample(i+1,j+1), u), v);
    };
  }

  // ---------- fields the conditions read ----------
  // Moisture and aridity are evaluated together by several rules at one point; the last
  // point is remembered so a rule list never pays for them twice.
  function climateFields(L, climate) {
    let lastX = NaN,
      lastY = NaN,
      aridity = 0,
      moisture = 0;
    const nT = L.nT;
    const moist = climate.moisture;
    const wetReach = climate.wet ? climate.wet.reach : 0;
    const wetNear = climate.wet ? climate.wet.near : 0;
    function evaluate(x, y) {
      if (x === lastX && y === lastY) {
        return;
      }
      lastX = x;
      lastY = y;
      const hasArid = !!L.arid;
      aridity = hasArid
        ? smooth(
            L.arid.r,
            L.arid.r * 0.35,
            Math.hypot(x - L.arid.x, y - L.arid.y) + 60 * nT.fbm(x / 140, y / 140, 3),
          )
        : 0;
      if (!moist) {
        moisture = 0;
        return;
      }
      const wet = L.wetSide
        ? smooth(wetReach, wetNear, Math.hypot(x - L.wetSide.x, y - L.wetSide.y))
        : 0;
      let value = moist.base;
      for (const term of moist.noise || []) {
        const off = term.off || [0, 0];
        value += term.amp * nT.fbm(x / term.scale + off[0], y / term.scale + off[1], term.oct || 3);
      }
      moisture =
        value +
        (moist.wet || 0) * wet +
        (moist.arid || 0) * aridity +
        L.params.moisture * (moist.tune || 0);
    }
    return {
      arid: (x, y) => {
        evaluate(x, y);
        return aridity;
      },
      moist: (x, y) => {
        evaluate(x, y);
        return moisture;
      },
    };
  }

  function volcanicFields(L) {
    const g = L.vgrid;
    const nT = L.nT;
    const sample = (x, y, field) => {
      const fx = (x - g.x0) / g.cell,
        fy = (y - g.y0) / g.cell;
      const gi = clamp(Math.floor(fx), 0, g.w - 2),
        gj = clamp(Math.floor(fy), 0, g.h - 2);
      const tx = fx - gi,
        ty = fy - gj,
        gk = gj * g.w + gi;
      return (
        (field[gk] * (1 - tx) + field[gk + 1] * tx) * (1 - ty) +
        (field[gk + g.w] * (1 - tx) + field[gk + g.w + 1] * tx) * ty
      );
    };
    return {
      volcanic: (x, y) => sample(x, y, g.v) + 0.18 * nT.fbm(x / 45, y / 45, 3),
      active: (x, y) => sample(x, y, g.a),
    };
  }

  // ---------- conditions ----------
  const inRange = (value, bounds) =>
    (bounds.gt === undefined || value > bounds.gt) && (bounds.lt === undefined || value < bounds.lt);
  const asList = (value) => (Array.isArray(value) ? value : [value]);

  function zoneTest(L, name) {
    const need = (field, relief) => {
      if (!field) {
        throw new Error("Zone " + name + " on " + L.id + " needs " + relief);
      }
    };
    const nT = L.nT;
    switch (name) {
      case "terrace": {
        const tz = L.terraceZone;
        need(tz, "relief.plateaus with terrace");
        return (x, y) => {
          const d = Math.hypot(x - tz.x, y - tz.y);
          return d < tz.r + 50 && d + 45 * nT.fbm(x / 80, y / 80, 3) < tz.r * 0.8;
        };
      }
      case "basin": {
        const hc = L.heart;
        need(hc, "relief.basin");
        return (x, y) =>
          Math.hypot((x - hc.x) / 1.2, y - hc.y) + 22 * nT.fbm(x / 70, y / 70, 3) < hc.r * 1.05 &&
          y > hc.y - hc.r * 0.95;
      }
      case "divide-south":
        need(L.divideY !== undefined, "relief.basin");
        return (x, y) => y > L.divideY + 18 * nT.fbm(x / 60, y / 60, 2);
      case "divide-north":
        need(L.divideY !== undefined, "relief.basin");
        return (x, y) => !(y > L.divideY + 18 * nT.fbm(x / 60, y / 60, 2));
      case "crater":
        need(L.volcanoes.length, "volcanoes");
        return (x, y) => {
          for (const v of L.volcanoes) {
            if (
              v.caldera &&
              Math.abs(x - v.x) < v.cr &&
              Math.abs(y - v.y) < v.cr &&
              Math.hypot(x - v.x, y - v.y) < v.cr * 0.62
            ) {
              return true;
            }
          }
          return false;
        };
      case "hollow": {
        const h = L.hollow;
        need(h, "relief.ring");
        return (x, y) => Math.hypot((x - h.x) / 1.5, y) < h.test;
      }
      default:
        throw new Error("Unknown climate zone: " + name);
    }
  }

  function noiseTest(L, spec) {
    const nT = L.nT;
    const off = spec.off || [0, 0];
    const oct = spec.oct || 2;
    const shift = spec.shift ? Object.entries(spec.shift) : [];
    let sample;
    switch (spec.kind || "fbm") {
      case "fbm":
        sample = (x, y) => nT.fbm(x / spec.scale + off[0], y / spec.scale + off[1], oct);
        break;
      case "ridged":
        sample = (x, y) => nT.ridged(x / spec.scale + off[0], y / spec.scale + off[1], oct);
        break;
      case "n2":
        sample = (x, y) => nT.n2(x / spec.scale + off[0], y / spec.scale + off[1]);
        break;
      default:
        throw new Error("Unknown noise kind: " + spec.kind);
    }
    return { sample, spec, shift };
  }

  function compileCondition(L, key, value, fields, biome) {
    switch (key) {
      case "elev":
        return (x, y, F, h) => inRange(h, value);
      case "shore":
        return (x, y, F) => inRange(F, value);
      case "moist":
        return (x, y) => inRange(fields.moist(x, y), value);
      case "arid":
        return (x, y) => inRange(fields.arid(x, y), value);
      case "volcanic":
        return (x, y) => inRange(fields.volcanic(x, y), value);
      case "active":
        return (x, y) => inRange(fields.active(x, y), value);
      case "centre":
        return (x, y) => inRange(Math.hypot(x, y) / L.size, value);
      case "area": {
        const nT = L.nT;
        const areas = asList(value);
        return (x, y) =>
          areas.some((area) => {
            const wobble = area.wobble === undefined ? 24 : area.wobble;
            const along = (x - area.at[0]) / area.rx,
              across = (y - area.at[1]) / area.ry;
            const edge = wobble ? (wobble * nT.fbm(x / 90, y / 90, 2)) / Math.min(area.rx, area.ry) : 0;
            return Math.hypot(along, across) + edge < 1;
          });
      }
      case "zone": {
        const tests = asList(value).map((name) => zoneTest(L, name));
        return (x, y) => tests.every((test) => test(x, y));
      }
      case "noise": {
        const tests = asList(value).map((spec) => noiseTest(L, spec));
        // Preserve spatial constraints and the author's biome vocabulary.
        // Move only the threshold of the procedural vegetation patches.
        const moisture = L.rainAt && ({
          forest: 0.66, jungle: 0.8, farmland: 0.35, marsh: 0.7,
          desert: -0.83, "open plains": -0.32, "grazing belt": -0.26,
        })[biome];
        return (x, y) =>
          tests.every((test) => {
            let bounds = test.spec;
            if (test.shift.length) {
              const shifted = {};
              if (bounds.gt !== undefined) {
                shifted.gt = bounds.gt;
              }
              if (bounds.lt !== undefined) {
                shifted.lt = bounds.lt;
              }
              for (const [field, k] of test.shift) {
                const amount = k * fields[field](x, y);
                if (shifted.gt !== undefined) {
                  shifted.gt += amount;
                }
                if (shifted.lt !== undefined) {
                  shifted.lt += amount;
                }
              }
              bounds = shifted;
            }
            const bias = moisture ? moisture * (L.rainAt(x, y) - 0.5) : 0;
            return inRange(test.sample(x, y) + bias, bounds);
          });
      }
      default:
        throw new Error("Unknown climate condition: " + key);
    }
  }

  // Compiles a landmass's climate into L.biomeFn. `climate` is {rules, moisture?, wet?};
  // a bare rule list is accepted for islands.
  generator.climate = {
    compile(L, climate) {
      const spec = Array.isArray(climate) ? { rules: climate } : climate;
      if (L.naturalRelief) {
        L.rainAt = precipitation(L, spec);
      }
      const rules = spec.rules || [];
      if (!rules.length || rules[rules.length - 1].when) {
        throw new Error("The climate of " + L.id + " must end with a rule that has no `when`.");
      }
      const fields = Object.assign(
        climateFields(L, spec),
        L.vgrid ? volcanicFields(L) : { volcanic: () => 0, active: () => 0 },
      );
      const compiled = rules.map((rule) => ({
        biome: biomeId(rule.biome),
        tests: Object.entries(rule.when || {}).map(([key, value]) =>
          compileCondition(L, key, value, fields, rule.biome),
        ),
      }));
      const count = compiled.length;
      const evaluate = (x, y, F, h) => {
        for (let r = 0; r < count; r++) {
          const rule = compiled[r];
          const tests = rule.tests;
          let holds = true;
          for (let k = 0; k < tests.length; k++) {
            if (!tests[k](x, y, F, h)) {
              holds = false;
              break;
            }
          }
          if (holds) {
            return rule.biome;
          }
        }
        return compiled[count - 1].biome;
      };
      L.biomeFn = L.wrapY ? (x, y, F, h) => evaluate(x, L.fy(y), F, h) : evaluate;
      return L;
    },
  };
})((window.A9 = window.A9 || {}));
