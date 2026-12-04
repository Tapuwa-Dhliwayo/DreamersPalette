/* generator.planet — a single-realm planet generated from a seed and a few settings.
 *
 * The seed alone fixes where continents and island groups sit and roughly how big they are,
 * the way a world's anchors do: "new coastlines" and "new terrain" re-roll a region's
 * detail, never its place. Continents reuse the signed-field continent builder (lobes,
 * spine, promontories, gulfs, rifts) scaled from a supercontinent's proportions; islands reuse the
 * archipelago families, fixed in place. Biomes come from a climate model: latitude,
 * elevation, coastal moisture, a dry subtropical belt, and the world's warmth and rainfall.
 * Worker-safe: no DOM, no A9.app. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const generator = A9.gen;
  const BIOME = generator.BIO;
  const { clamp } = A9;
  const { buildContinent, makeIsland, mkRange, walkInside, samplePointInside, seeds } =
    generator.parts;
  const planet = {};

  const DEFAULT_SETTINGS = { continents: 4, islands: 24, warmth: 0, rainfall: 0 };
  // settings: the world definition's template values, overridden by the author's sliders
  planet.settings = function (state) {
    const fromWorld = (A9.world && A9.world.planet) || {};
    const fromState = (state.params && state.params.world) || {};
    const s = Object.assign({}, DEFAULT_SETTINGS, fromWorld, fromState);
    return {
      continents: clamp(Math.round(s.continents), 1, 7),
      islands: clamp(Math.round(s.islands), 0, 80),
      warmth: clamp(+s.warmth || 0, -1, 1),
      rainfall: clamp(+s.rainfall || 0, -1, 1),
    };
  };

  // ---------------- names ----------------
  const ONSETS = [
    "",
    "b",
    "c",
    "d",
    "f",
    "g",
    "h",
    "k",
    "l",
    "m",
    "n",
    "p",
    "r",
    "s",
    "t",
    "v",
    "th",
    "dr",
    "gr",
    "br",
    "sh",
    "kh",
    "st",
    "tr",
    "vh",
  ];
  const VOWELS = ["a", "e", "i", "o", "u", "a", "e", "o", "ae", "ei", "y"];
  const CODAS = ["", "", "n", "r", "l", "s", "th", "nd", "rn", "sk", "m", "x"];
  const ENDINGS = ["a", "or", "en", "um", "is", "eth", "ar", "os", "ane", "ir", "el", "ia"];
  // A seeded source of distinct, pronounceable names.
  planet.namer = function (seed) {
    const R = A9.Rand([seed, "planet", "names"]);
    const used = new Set();
    return function () {
      for (let attempt = 0; attempt < 40; attempt++) {
        let name = "";
        const syllables = R.int(1, 2);
        for (let i = 0; i < syllables; i++) {
          name += R.pick(ONSETS) + R.pick(VOWELS) + (i === syllables - 1 ? "" : R.pick(CODAS));
        }
        const ending = R.pick(ENDINGS);
        // join on a consonant so vowels never pile up ("Giaa")
        name +=
          /[aeiouy]$/.test(name) && /^[aeiouy]/.test(ending)
            ? R.pick(["r", "n", "l", "th", "v"]) + ending
            : ending;
        name = name.charAt(0).toUpperCase() + name.slice(1);
        if (name.length >= 4 && name.length <= 9 && !/[aeiouy]{3}/.test(name) && !used.has(name)) {
          used.add(name);
          return name;
        }
      }
      return "Unnamed";
    };
  };

  // ---------------- placement (fixed by the seed) ----------------
  // Continents get sizes from a land budget and are placed without overlapping; island
  // groups go in open water. Returns plain data, so it is cheap to recompute anywhere.
  planet.layout = function (state) {
    const settings = planet.settings(state);
    const R = A9.Rand([state.seed, "planet", "layout", settings.continents]);
    const nextName = planet.namer(state.seed);
    const landBudget = W * H * 0.26;
    const weights = [];
    for (let i = 0; i < settings.continents; i++) {
      weights.push(i === 0 ? R.range(1.3, 2) : R.range(0.45, 1.3));
    }
    const totalWeight = weights.reduce((a, b) => a + b, 0);
    const continents = [];
    // continents keep a sea channel between their (promontory-reaching) ellipses; when one
    // does not fit, it shrinks and the channel narrows, so the requested count is always placed
    const overlaps = (x, y, rx, ry, channel) =>
      continents.some(
        (c) => Math.hypot((c.x - x) / (c.rx + rx + channel), (c.y - y) / (c.ry + ry + channel)) < 1,
      );
    weights.forEach((weight, i) => {
      const aspect = R.range(0.55, 0.9);
      let rx = clamp(
        Math.sqrt((landBudget * weight) / totalWeight / (Math.PI * 0.62 * aspect)),
        110,
        520,
      );
      for (let attempt = 0; attempt < 600; attempt++) {
        const round = Math.floor(attempt / 100);
        const channel = [170, 130, 90, 60, 30, 0][round];
        const size = rx * Math.pow(0.88, round);
        const ry = size * aspect;
        const x = R.range(size + 50, W - size - 50);
        const y = R.range(H * 0.08 + ry, H * 0.92 - ry);
        if (!overlaps(x, y, size, ry, channel)) {
          continents.push({
            id: "continent-" + (i + 1),
            name: nextName(),
            x,
            y,
            rx: size,
            ry,
            bounds: [
              Math.max(20, x - size * 1.5),
              Math.max(20, y - ry * 1.5),
              Math.min(W - 20, x + size * 1.5),
              Math.min(H - 20, y + ry * 1.5),
            ],
          });
          break;
        }
      }
    });
    const groups = [];
    const groupCount = settings.islands ? Math.max(1, Math.round(settings.islands / 7)) : 0;
    const inOpenWater = (x, y, margin) =>
      continents.every(
        (c) => Math.hypot((x - c.x) / (c.rx + margin), (y - c.y) / (c.ry + margin)) > 1.25,
      );
    for (let g = 0; g < groupCount; g++) {
      for (let attempt = 0; attempt < 200; attempt++) {
        const x = R.range(90, W - 90),
          y = R.range(90, H - 90);
        if (inOpenWater(x, y, 60) && groups.every((q) => Math.hypot(q.x - x, q.y - y) > 220)) {
          groups.push({
            id: "isles-" + (g + 1),
            name: nextName(),
            x,
            y,
            spread: R.range(60, 150),
            arc: R.next() < 0.45,
          });
          break;
        }
      }
    }
    // share islands among the groups
    const islands = [];
    groups.forEach((group, g) => {
      const count =
        Math.round(settings.islands / groups.length) +
        (g < settings.islands % groups.length ? 1 : 0);
      const arcAngle = R.range(0, Math.PI * 2);
      for (let i = 0; i < count; i++) {
        let x, y;
        if (group.arc) {
          const t = count > 1 ? i / (count - 1) - 0.5 : 0;
          x = group.x + Math.cos(arcAngle) * t * group.spread * 2.4 + R.range(-18, 18);
          y = group.y + Math.sin(arcAngle) * t * group.spread * 2.4 + R.range(-18, 18);
        } else {
          const a = R.range(0, Math.PI * 2),
            d = group.spread * Math.sqrt(R.next());
          x = group.x + Math.cos(a) * d;
          y = group.y + Math.sin(a) * d;
        }
        if (x < 40 || y < 40 || x > W - 40 || y > H - 40 || !inOpenWater(x, y, 25)) {
          continue;
        }
        const lat = Math.abs(y - H / 2) / (H / 2);
        const kinds = lat < 0.45 ? ["high", "cone", "ria", "atoll"] : ["high", "cone", "ria"];
        islands.push({
          id: group.id + "-" + (i + 1),
          group: group.id,
          x,
          y,
          kind: R.pick(kinds),
          size: R.range(9, 28),
        });
      }
    });
    return { settings, continents, groups, islands };
  };

  // ---------------- climate ----------------
  function climateBiome(settings, noise) {
    return function (x, y, F, h) {
      const lat = Math.abs(y - H / 2) / (H / 2);
      const n1 = noise.fbm(x / 420, y / 420, 3),
        n2 = noise.fbm(x / 260 + 31, y / 260 - 7, 3);
      const temp =
        1.05 -
        1.25 * Math.pow(lat, 1.4) +
        0.7 * settings.warmth -
        1.1 * Math.max(0, h - 0.12) +
        0.08 * n1;
      const dryBelt = Math.exp(-((lat - 0.3) / 0.12) * ((lat - 0.3) / 0.12));
      // wet coasts, dry continental interiors and a dry subtropical belt
      const moist =
        0.5 +
        0.3 * n2 +
        0.35 * settings.rainfall +
        0.2 * Math.exp(-Math.max(F, 0) / 110) -
        0.22 * Math.min(1, Math.max(F, 0) / 380) -
        0.38 * dryBelt;
      if (temp < 0.1) {
        return BIOME.ICE;
      }
      if (h > 0.7) {
        return temp < 0.35 ? BIOME.ICE : BIOME.PEAK;
      }
      if (h > 0.48) {
        return BIOME.MOUNT;
      }
      if (temp < 0.3) {
        return moist > 0.45 ? BIOME.TAIGA : BIOME.TUNDRA;
      }
      if (F < 6 && noise.n2(x / 14, y / 14) > 0.2) {
        return BIOME.BEACH;
      }
      if (moist < 0.24) {
        if (temp > 0.68) {
          return h < 0.3 && noise.fbm(x / 60, y / 60, 2) > 0.05 ? BIOME.DUNES : BIOME.DESERT;
        }
        return BIOME.PLAINS;
      }
      if (moist > 0.72) {
        if (temp > 0.78) {
          return BIOME.JUNGLE;
        }
        return h < 0.1 && F > 30 && noise.n2(x / 40, y / 40) > 0.3 ? BIOME.MARSH : BIOME.FOREST;
      }
      if (h > 0.31) {
        return moist > 0.55 ? BIOME.FOREST : BIOME.HILLS;
      }
      if (temp > 0.8) {
        return moist > 0.5 ? BIOME.FOREST : BIOME.SAVANNA;
      }
      return moist > 0.56 ? BIOME.FOREST : BIOME.GRAZE;
    };
  }

  // ---------------- landmasses ----------------
  function continentConfig(rx) {
    const s = clamp((rx - 150) / (470 - 150), 0, 1);
    return {
      lobes: Math.round(5 + 4 * s),
      lobeSpreadX: 1,
      lobeSpreadY: 1,
      lobeR: [rx * 0.34, rx * 0.53],
      spineR: rx * 0.43,
      prom: Math.round(3 + 5 * s),
      promLen: [rx * 0.43, rx * 0.88],
      promR: [rx * 0.16, rx * 0.25],
      gulfs: Math.round(2 + 4 * s),
      gulfR: [rx * 0.15, rx * 0.32],
      rifts: s > 0.6 ? 1 : 0,
      coastAmp: 22 + 12 * s,
      warpAmp: 36 + 26 * s,
      coastFreq: 1 / (120 + 45 * s),
      warpFreq: 1 / (200 + 100 * s),
      baseElev: 0.15,
      hillAmp: 0.13,
      inland: rx * 0.38,
      cliffBias: 0.2,
    };
  }
  function buildPlanetContinent(state, spec, biomeFn) {
    const L = buildContinent(state, spec.id, continentConfig(spec.rx), spec, "surface");
    const R = L.Rt,
      rel = L.params.relief;
    const ranges = [];
    const rangeCount = spec.rx > 260 ? R.int(2, 4) : R.int(1, 2);
    for (let i = 0; i < rangeCount; i++) {
      const start = samplePointInside(
        R,
        L,
        spec.x,
        spec.y,
        spec.rx * 0.75,
        spec.ry * 0.75,
        spec.rx * 0.18,
      );
      const pts = walkInside(
        R,
        L,
        start,
        R.range(0, Math.PI * 2),
        i === 0 ? R.int(6, 10) : R.int(3, 6),
        spec.rx * R.range(0.12, 0.17),
        spec.rx * 0.12,
      );
      if (pts.length >= 3) {
        const width = spec.rx * (i === 0 ? R.range(0.08, 0.11) : R.range(0.055, 0.085));
        ranges.push(
          mkRange(
            pts,
            width,
            (i === 0 ? R.range(0.5, 0.66) : R.range(0.3, 0.5)) * rel,
            R.range(70, 110),
          ),
        );
      }
    }
    L.ranges = ranges;
    if (R.next() < 0.35) {
      const p = samplePointInside(R, L, spec.x, spec.y, spec.rx * 0.6, spec.ry * 0.6, 40);
      L.volcanoes = [
        {
          x: p[0],
          y: p[1],
          r: R.range(28, 46),
          h: R.range(0.35, 0.5) * rel,
          cr: R.range(6, 10),
          cd: 0.35,
          gullies: R.int(7, 12),
        },
      ];
    }
    L.name = spec.name;
    L.biomeFn = biomeFn;
    return L;
  }
  // An island built in its own frame, fixed at (x, y) as part of the planet's terrain.
  function placedIsland(state, spec, biomeFn) {
    const sd = seeds(state, spec.group);
    const R = A9.Rand([state.seed, spec.id, "coast", sd.coast]);
    const nseed = [state.seed, spec.id, sd.coast, sd.terrain].join("|");
    const local = makeIsland(spec.kind, spec.id, R, nseed, spec.size);
    const L = Object.create(local);
    L.realm = "surface";
    L.local = false;
    L.group = spec.group;
    L.fieldFn = (x, y, oct) => local.F(x - spec.x, y - spec.y, oct);
    L.elevFn = (x, y, F, oct) => local.elev(x - spec.x, y - spec.y, F, oct);
    const ownBiome = local.biomeFn;
    // atolls keep their lagoons and coral; other islands follow the climate
    L.biomeFn =
      spec.kind === "atoll" && ownBiome
        ? (x, y, F, h, oct) => ownBiome.call(local, x - spec.x, y - spec.y, F, h, oct)
        : biomeFn;
    L.bbox = [
      local.bbox[0] + spec.x,
      local.bbox[1] + spec.y,
      local.bbox[2] + spec.x,
      local.bbox[3] + spec.y,
    ];
    L.home = { x: spec.x, y: spec.y };
    return L;
  }
  planet.landmasses = function (state) {
    const layout = planet.layout(state);
    const biomeFn = climateBiome(
      layout.settings,
      new A9.Noise(A9.hashStr([state.seed, "climate"].join("|"))),
    );
    const continents = layout.continents.map((spec) => buildPlanetContinent(state, spec, biomeFn));
    const islands = layout.islands.map((spec) => placedIsland(state, spec, biomeFn));
    return generator.bakeRanges(continents.concat(islands));
  };

  // ---------------- the world ----------------
  // Open-water label sites: the deepest points, spread apart.
  function seaSites(depth, grid, count) {
    const sites = [];
    // keep labels clear of the map frame
    const margin = Math.round(110 / grid.px);
    for (let j = margin; j < grid.h - margin; j += 6) {
      for (let i = margin; i < grid.w - margin; i += 6) {
        sites.push([depth[j * grid.w + i], i, j]);
      }
    }
    sites.sort((a, b) => b[0] - a[0]);
    const chosen = [];
    for (const [d, i, j] of sites) {
      const x = i * grid.px,
        y = j * grid.px;
      if (d * grid.px < 90) {
        break;
      }
      if (chosen.every((c) => Math.hypot(c.x - x, c.y - y) > 520)) {
        chosen.push({ x, y, depth: d * grid.px });
      }
      if (chosen.length >= count) {
        break;
      }
    }
    return chosen;
  }
  planet.buildWorld = async function (state, onProgress, cancelled) {
    const t0 = performance.now();
    const surface = await generator.buildRealm(state, "surface", onProgress, cancelled);
    if (!surface || cancelled?.()) {
      return null;
    }
    const layout = planet.layout(state);
    const depth = generator.depthField(surface);
    const nextName = planet.namer(state.seed + "|seas");
    const seas = seaSites(depth, surface.grid, 4).map((site, i) => ({
      id: "sea-" + (i + 1),
      name: i === 0 ? "the " + nextName() + " Ocean" : "the " + nextName() + " Sea",
      x: site.x,
      y: site.y,
    }));
    return {
      kind: "planet",
      seed: state.seed,
      built: Date.now(),
      surface,
      depth: { surface: depth },
      depthRender: { surface: depth },
      planet: { settings: layout.settings, groups: layout.groups, seas },
      // parts a planet does not have, empty so shared code finds nothing to animate or route
      islands: [],
      aerials: [],
      medium: { vortices: [], currents: [], basins: [] },
      features: {
        routes: { trade: [], military: [], pirate: [] },
        gates: [],
        ports: [],
        outposts: [],
        markers: [],
        volcanoes: [],
        hubs: {},
        cost: {},
      },
      timing: performance.now() - t0,
    };
  };

  generator.planet = planet;
})((window.A9 = window.A9 || {}));
