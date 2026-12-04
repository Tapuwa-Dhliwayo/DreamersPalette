/* generator.system — a star system generated from a seed and a few settings.
 *
 * The layout — the star, how many planets and their orbits — comes from the seed and the
 * settings. Each planet's details (type within what its orbit allows, size, moons, rings)
 * re-roll with its own regeneration counter, so a locked planet keeps them. Planet types
 * follow insolation and the frost line: scorched and desert worlds close in, temperate and
 * ocean worlds in the habitable zone, ice beyond, giants past the frost line. Distances
 * are drawn on a logarithmic scale; nothing here is to scale or canon.
 *
 * A definition may also name its bodies: `system.star` overrides the generated star and
 * `system.bodies` lists planets in orbital order, each with the fields it wants fixed
 * (id, name, type, size, colour, label, rings, moons, a, periodYears, habitable, rocky,
 * surface, entryId). Whatever a body leaves out is generated from the seed as before. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const { clamp } = A9;
  const system = {};

  const DEFAULT_SETTINGS = { planets: 6, moons: 1, belts: 1, stars: 1 };
  system.settings = function (state) {
    const fromWorld = (A9.world && A9.world.system) || {};
    const fromState = (state.params && state.params.world) || {};
    const s = Object.assign({}, DEFAULT_SETTINGS, fromWorld, fromState);
    const named = ((A9.world && A9.world.system) || {}).bodies;
    return {
      planets: named && named.length ? named.length : clamp(Math.round(s.planets), 1, 10),
      moons: clamp(+s.moons, 0, 2),
      belts: clamp(Math.round(s.belts), 0, 2),
      stars: clamp(Math.round(s.stars), 1, 2),
    };
  };

  const STAR_CLASSES = [
    { cls: "M", label: "red dwarf", luminosity: 0.05, mass: 0.35, colour: "#ffb07a", weight: 3 },
    { cls: "K", label: "orange dwarf", luminosity: 0.35, mass: 0.75, colour: "#ffd39a", weight: 3 },
    { cls: "G", label: "yellow dwarf", luminosity: 1, mass: 1, colour: "#fff1c4", weight: 3 },
    {
      cls: "F",
      label: "yellow-white star",
      luminosity: 2.6,
      mass: 1.35,
      colour: "#f6f4ff",
      weight: 2,
    },
    { cls: "A", label: "white star", luminosity: 12, mass: 2, colour: "#d6e4ff", weight: 1 },
  ];
  // what each planet type looks like and whether it has ground to map
  system.TYPES = {
    scorched: {
      label: "scorched world",
      colour: "#c9774a",
      rocky: true,
      surface: { warmth: 1, rainfall: -1, continents: 3, islands: 6 },
    },
    desert: {
      label: "desert world",
      colour: "#d6b277",
      rocky: true,
      surface: { warmth: 0.6, rainfall: -0.85, continents: 4, islands: 10 },
    },
    temperate: {
      label: "temperate world",
      colour: "#6fa77a",
      rocky: true,
      surface: { warmth: 0, rainfall: 0, continents: 4, islands: 24 },
    },
    ocean: {
      label: "ocean world",
      colour: "#4f8fc0",
      rocky: true,
      surface: { warmth: 0.2, rainfall: 0.5, continents: 1, islands: 60 },
    },
    ice: {
      label: "ice world",
      colour: "#cfe3ee",
      rocky: true,
      surface: { warmth: -0.9, rainfall: -0.2, continents: 3, islands: 16 },
    },
    gas: { label: "gas giant", colour: "#d9b38a", rocky: false },
    icegiant: { label: "ice giant", colour: "#8fc6d8", rocky: false },
  };

  function pickWeighted(R, items) {
    const total = items.reduce((sum, item) => sum + item.weight, 0);
    let roll = R.next() * total;
    for (const item of items) {
      roll -= item.weight;
      if (roll <= 0) {
        return item;
      }
    }
    return items[items.length - 1];
  }
  const gen = (state, id) => (state.gen && state.gen[id]) || { coast: 0, terrain: 0 };

  // ---------------- layout (fixed by the seed and settings) ----------------
  const namedStar = () => ((A9.world && A9.world.system) || {}).star || null;
  const namedBodies = () => ((A9.world && A9.world.system) || {}).bodies || [];

  system.layout = function (state) {
    const settings = system.settings(state);
    const R = A9.Rand([state.seed, "system", "layout", settings.planets, settings.stars]);
    const nextName = A9.gen.planet.namer(state.seed + "|system");
    const starClass = pickWeighted(R, STAR_CLASSES);
    const given = namedStar();
    const starName = given ? given.name : nextName();
    const stars = [
      {
        id: "star",
        name: starName,
        ...starClass,
        ...(given || {}),
        radius: 30 + 10 * Math.log10(starClass.luminosity + 1) * 3,
      },
    ];
    if (settings.stars > 1) {
      const companion = pickWeighted(R, STAR_CLASSES.slice(0, 3));
      stars.push({ id: "star-b", name: starName + " B", ...companion, radius: 18, separation: 70 });
      stars[0].name = starName + " A";
    }
    const luminosity = stars.reduce((sum, s) => sum + s.luminosity, 0);
    const mass = stars.reduce((sum, s) => sum + s.mass, 0);
    const habitable = [0.95 * Math.sqrt(luminosity), 1.4 * Math.sqrt(luminosity)];
    const frostLine = 2.7 * Math.sqrt(luminosity);
    const orbits = [];
    let a = R.range(0.22, 0.42) * Math.sqrt(luminosity) * (settings.stars > 1 ? 1.6 : 1);
    for (let i = 0; i < settings.planets; i++) {
      const body = namedBodies()[i] || {};
      const semiMajor = body.a === undefined ? a : body.a;
      orbits.push({
        id: body.id || "planet-" + (i + 1),
        name: body.name || nextName(),
        a: semiMajor,
        eccentricity: R.range(0, 0.07),
        tilt: R.range(0, Math.PI * 2),
        phase: R.range(0, Math.PI * 2),
        periodYears: body.periodYears || Math.sqrt((semiMajor * semiMajor * semiMajor) / mass),
      });
      a = semiMajor * R.range(1.45, 1.95);
    }
    // belts sit in the widest gap near the frost line, and past the last planet
    const belts = [];
    if (settings.belts >= 1 && orbits.length > 1) {
      let gap = 0;
      for (let i = 1; i < orbits.length; i++) {
        const score = (orbits[i].a / orbits[i - 1].a) * (orbits[i].a > frostLine * 0.6 ? 1.4 : 1);
        if (score > (gap ? gap.score : 0)) {
          gap = { score, a: Math.sqrt(orbits[i].a * orbits[i - 1].a) };
        }
      }
      belts.push({ id: "belt-inner", name: "the " + nextName() + " Belt", a: gap.a, width: 0.18 });
    }
    if (settings.belts >= 2) {
      belts.push({
        id: "belt-outer",
        name: "the " + nextName() + " Expanse",
        a: (orbits.length ? orbits[orbits.length - 1].a : 3) * 1.55,
        width: 0.28,
      });
    }
    return { settings, stars, luminosity, mass, habitable, frostLine, orbits, belts };
  };

  // ---------------- planets (details re-roll per planet) ----------------
  function planetType(R, orbit, layout) {
    const insolation = layout.luminosity / (orbit.a * orbit.a);
    if (orbit.a > layout.frostLine) {
      return orbit.a < layout.frostLine * 2.6
        ? R.next() < 0.75
          ? "gas"
          : "icegiant"
        : R.next() < 0.6
          ? "icegiant"
          : "ice";
    }
    if (insolation > 2.4) {
      return "scorched";
    }
    if (insolation > 1.55) {
      return R.next() < 0.7 ? "desert" : "scorched";
    }
    if (insolation > 0.5) {
      return R.pick(["temperate", "temperate", "ocean", "desert"]);
    }
    return R.next() < 0.7 ? "ice" : "desert";
  }
  system.planets = function (state, layout) {
    const settings = layout.settings;
    return layout.orbits.map((orbit) => {
      const g = gen(state, orbit.id);
      const R = A9.Rand([state.seed, orbit.id, "details", g.terrain]);
      const body = namedBodies().find((entry) => (entry.id || entry.name) === orbit.id || entry.name === orbit.name) || {};
      const type = body.type || planetType(R, orbit, layout);
      const info = system.TYPES[type];
      const giant = body.rocky === undefined ? !info.rocky : !body.rocky;
      const generatedSize = giant
        ? R.range(type === "gas" ? 20 : 14, type === "gas" ? 30 : 19)
        : R.range(6, 11);
      const size = body.size === undefined ? generatedSize : body.size;
      const moonCount = Math.round((giant ? R.int(2, 7) : R.int(0, 2)) * settings.moons);
      const moonNamer = A9.gen.planet.namer([state.seed, orbit.id, "moons", g.terrain].join("|"));
      const moons = [];
      for (let i = 0; i < moonCount; i++) {
        moons.push({
          id: orbit.id + "-moon-" + (i + 1),
          name: moonNamer(),
          distance: size + 8 + i * R.range(5, 9),
          size: R.range(1.4, giant ? 4 : 2.6),
          period: R.range(0.04, 0.2) * (i + 1),
          phase: R.range(0, Math.PI * 2),
        });
      }
      // moons the definition names replace the generated ones; a period in days is read
      // against the body's own year, and a retrograde moon runs the other way round
      const namedMoons = (body.moons || []).map((moon, i) => ({
        id: orbit.id + "-moon-" + (i + 1),
        name: moon.name,
        colour: moon.colour,
        entryId: moon.entryId,
        distance: size + 8 + i * 7,
        size: moon.size || 2.2,
        period:
          (moon.periodDays ? (orbit.periodYears * moon.periodDays) / body.yearDays : moon.period) *
          (moon.retrograde ? -1 : 1),
        phase: R.range(0, Math.PI * 2),
      }));
      const ringed = body.rings === undefined ? giant && R.next() < 0.45 : !!body.rings;
      const habitable =
        body.habitable === undefined
          ? orbit.a >= layout.habitable[0] && orbit.a <= layout.habitable[1]
          : body.habitable;
      const ringSize = ringed ? R.range(1.8, 2.3) : 0;
      return Object.assign({}, orbit, {
        type,
        size,
        moons: body.moons ? namedMoons : moons,
        rings: ringed ? { inner: size * 1.3, outer: size * ringSize } : null,
        habitable,
        band: giant ? R.range(0, 1) : 0,
        colour: body.colour || null,
        label: body.label || null,
        rocky: !giant,
        hasSurface: body.surface !== false,
        orbitIsGiven: body.a !== undefined,
        entryId: body.entryId || null,
        named: !!body.name,
      });
    });
  };

  // ---------------- drawing scale ----------------
  // Orbits are placed on a logarithmic scale so inner worlds stay visible beside giants.
  system.scale = function (layout) {
    const all = layout.orbits.map((o) => o.a).concat(layout.belts.map((b) => b.a));
    const inner = Math.min(...all),
      outer = Math.max(...all);
    const r0 = 120,
      r1 = Math.min(W, H) / 2 - 70;
    return (a) =>
      outer === inner
        ? (r0 + r1) / 2
        : r0 + ((r1 - r0) * Math.log(a / inner)) / Math.log(outer / inner);
  };

  system.buildWorld = function (state) {
    const layout = system.layout(state);
    const planets = system.planets(state, layout);
    const toRadius = system.scale(layout);
    const R = A9.Rand([state.seed, "system", "starfield"]);
    const starfield = [];
    for (let i = 0; i < 900; i++) {
      starfield.push([
        R.range(-200, W + 200),
        R.range(-200, H + 200),
        R.range(0.3, 1.4),
        R.range(0.2, 0.9),
      ]);
    }
    const beltRocks = layout.belts.map((belt) => {
      const rocks = [];
      const BR = A9.Rand([state.seed, belt.id, "rocks"]);
      for (let i = 0; i < 420 * (1 + belt.width); i++) {
        const spread = belt.width * toRadius(belt.a) * 0.35;
        rocks.push([
          BR.range(0, Math.PI * 2),
          toRadius(belt.a) + BR.gauss() * spread * 0.5,
          BR.range(0.5, 1.6),
        ]);
      }
      return rocks;
    });
    planets.forEach((p) => {
      p.radius = toRadius(p.a);
    });
    layout.belts.forEach((b) => {
      b.radius = toRadius(b.a);
    });
    return {
      kind: "system",
      seed: state.seed,
      built: Date.now(),
      centre: { x: W / 2, y: H / 2 },
      layout,
      stars: layout.stars,
      planets,
      belts: layout.belts,
      habitableRadii: [toRadius(layout.habitable[0]), toRadius(layout.habitable[1])],
      starfield,
      beltRocks,
    };
  };

  A9.gen.system = system;
})((window.A9 = window.A9 || {}));
