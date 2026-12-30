/* The V2 saved-state contract. Legacy files are normalised against their destination
 * world before validation. Current snapshots can be validated without rewriting them. */
(function (A9) {
  "use strict";

  // old saved files coded a sun's month as O, C or D: the first realm, the second, dormant
  const OLD_SUN_CODES = { O: 0, C: 1, D: "dormant" };
  const STROKE_MODES = ["paint", "erase", "biome", "raise", "lower", "restore"];
  const VERSION = 2;
  const WORLD_FILE_FORMAT = "atlas-world";
  const viewRealms = (world) => world.views?.map((view) => view.id) || [];
  const editRealms = (world) => world.editableViews || [];
  const surfaceRealms = (world) => world.realms?.map((realm) => realm.id) || [];

  const isObject = (value) => value !== null && typeof value === "object" && !Array.isArray(value);
  const isNumber = (value) => typeof value === "number" && Number.isFinite(value);
  const isCount = (value) => Number.isInteger(value) && value >= 0;
  const isOptional = (value, check) => value === undefined || check(value);

  const schema = { VERSION, WORLD_FILE_FORMAT };

  schema.originalSeed = (world) => world.rules?.CANONICAL_SEED || world.seed || "world";
  schema.defaultState = function (world = A9.world || {}) {
    const state = {
      version: VERSION,
      seed: schema.originalSeed(world),
      gen: {},
      params: {},
      locks: {},
      placements: {},
      edits: Object.fromEntries(editRealms(world).map((view) => [view, []])),
      anchorsOverride: {},
    };
    if (world.calendar) {
      const celestial = world.anchors.celestialDefaults;
      state.celestial = { month: 1, ...structuredClone(celestial), twin: null, crossings: 0 };
    }
    state.sim = {
      shuffle: 0,
      alternation: 0,
      advanceMonths: false,
      autoMoons: false,
      manualTears: [],
    };
    state.layers = Object.fromEntries(
      (world.layerGroups || []).flatMap((group) =>
        group.layers.map(([layer]) => [layer, !(world.layersOff || []).includes(layer)]),
      ),
    );
    state.view = { realm: viewRealms(world)[0], roll: false };
    return state;
  };

  function checkFileVersion(version) {
    if (version !== undefined && version !== 1 && version !== VERSION) {
      throw new Error("Unsupported atlas state version: " + version + ".");
    }
  }

  function normaliseRegions(regions, aliases) {
    if (!isObject(regions)) {
      return regions;
    }
    const canonicalRegions = new Map(Object.entries(regions));
    for (const [id, value] of Object.entries(regions)) {
      const canonicalId = Object.hasOwn(aliases, id) ? aliases[id] : id;
      if (canonicalId !== id) {
        if (!canonicalRegions.has(canonicalId)) {
          canonicalRegions.set(canonicalId, value);
        }
        canonicalRegions.delete(id);
      }
    }
    return Object.fromEntries(canonicalRegions);
  }

  schema.normalise = function (input, world = A9.world || {}) {
    if (!isObject(input)) {
      throw new Error("The atlas state must be an object.");
    }
    checkFileVersion(input.version);
    if (!Object.hasOwn(input, "seed")) {
      throw new Error("The atlas state is missing its seed.");
    }
    const defaults = schema.defaultState(world);
    const state = { ...defaults, ...structuredClone(input), version: VERSION };
    const aliases = world.rules?.aliases || {};
    for (const section of ["gen", "params", "locks", "anchorsOverride"]) {
      state[section] = normaliseRegions(state[section], aliases);
    }
    if (isObject(state.gen)) {
      state.gen = Object.fromEntries(
        Object.entries(state.gen).map(([id, counters]) => [
          id,
          isObject(counters) ? { coast: 0, terrain: 0, ...counters } : counters,
        ]),
      );
    }
    for (const section of ["layers", "sim", "edits", "view", "celestial"]) {
      if (isObject(state[section])) {
        state[section] = { ...defaults[section], ...state[section] };
      }
    }
    if (world.calendar && isObject(state.celestial)) {
      state.celestial = migrateCelestial(state.celestial, world);
    }
    if (isObject(state.sim) && state.sim.nightmareFlip !== undefined) {
      state.sim.alternation = state.sim.alternation || state.sim.nightmareFlip;
      delete state.sim.nightmareFlip;
    }
    const problems = schema.problems(state, world);
    if (problems.length) {
      throw new Error("Invalid atlas state: " + problems.slice(0, 3).join("; ") + ".");
    }
    return state;
  };

  // Earlier files kept each sun's schedule beside the month, coded O, C or D.
  function migrateCelestial(celestial, world) {
    const suns = { ...celestial.suns };
    const realms = surfaceRealms(world);
    world.calendar.suns.forEach((sun) => {
      if (!Array.isArray(celestial[sun.id])) {
        return;
      }
      suns[sun.id] = celestial[sun.id].map((code) =>
        code in OLD_SUN_CODES
          ? OLD_SUN_CODES[code] === "dormant"
            ? A9.format.DORMANT
            : realms[OLD_SUN_CODES[code]]
          : code,
      );
    });
    const migrated = { ...celestial, suns };
    world.calendar.suns.forEach((sun) => delete migrated[sun.id]);
    return migrated;
  }

  schema.problems = function (state, world = A9.world || {}) {
    if (!isObject(state)) {
      return ["the state must be an object"];
    }
    const problems = [];
    const expect = (isValid, message) => {
      if (!isValid) {
        problems.push(message);
      }
    };
    const eachEntry = (value, path, check) => {
      if (!isObject(value)) {
        problems.push(path + " must be an object");
        return;
      }
      Object.keys(value).forEach((key) => check(value[key], path + "." + key, key));
    };
    const expectBoolean = (value, path) =>
      expect(typeof value === "boolean", path + " must be true or false");

    expect(state.version === VERSION, "state.version must be " + VERSION);
    expect(
      (typeof state.seed === "string" && state.seed.trim() !== "") || isNumber(state.seed),
      "seed must be a non-empty string or number",
    );
    eachEntry(state.gen, "gen", (counters, path) => {
      if (!isObject(counters)) {
        problems.push(path + " must be an object");
        return;
      }
      ["coast", "terrain"].forEach((kind) =>
        expect(
          isOptional(counters[kind], isCount),
          path + "." + kind + " must be a whole number ≥ 0",
        ),
      );
    });
    eachEntry(state.params, "params", (parameters, path) =>
      eachEntry(parameters, path, (value, parameterPath) =>
        expect(isNumber(value), parameterPath + " must be a number"),
      ),
    );
    if (state.placements !== undefined) {
      eachEntry(state.placements, "placements", (point, path, key) =>
        expect(/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/.test(key) && !["constructor", "prototype"].includes(key)
          && isObject(point) && Object.keys(point).length === 2
          && isNumber(point.x) && point.x >= 0 && point.x <= A9.W
          && isNumber(point.y) && point.y >= 0 && point.y <= A9.H,
          path + " must be a point inside the map"),
      );
    }
    eachEntry(state.locks, "locks", expectBoolean);
    eachEntry(state.layers, "layers", expectBoolean);
    checkEdits(state.edits, problems, editRealms(world));
    eachEntry(state.anchorsOverride, "anchorsOverride", (override, path, id) =>
      checkAnchorOverride(override, path, id, problems, world.anchors || {}),
    );
    if (world.calendar) {
      checkCelestial(
        state.celestial,
        problems,
        world.calendar,
        world.rules?.celestial?.illuminations || [],
        surfaceRealms(world),
      );
    }
    checkSimulation(state.sim, problems);
    if (isObject(state.view)) {
      expect(
        viewRealms(world).includes(state.view.realm),
        "view.realm must be one of " + viewRealms(world).join(", "),
      );
      expect(
        isOptional(state.view.roll, (roll) => typeof roll === "boolean"),
        "view.roll must be true or false",
      );
    } else {
      problems.push("view must be an object");
    }
    return problems;
  };

  function checkEdits(edits, problems, editableRealms) {
    if (!isObject(edits)) {
      problems.push("edits must be an object");
      return;
    }
    Object.keys(edits).forEach((realm) => {
      if (!editableRealms.includes(realm)) {
        problems.push(
          "edits." +
            realm +
            " is not an editable realm (expected " +
            editableRealms.join(" or ") +
            ")",
        );
        return;
      }
      if (!Array.isArray(edits[realm])) {
        problems.push("edits." + realm + " must be a list of strokes");
        return;
      }
      edits[realm].forEach((stroke, i) => {
        const path = "edits." + realm + "[" + i + "]";
        const isPoint = (point) => Array.isArray(point) && isNumber(point[0]) && isNumber(point[1]);
        if (
          !isObject(stroke) ||
          STROKE_MODES.indexOf(stroke.mode) < 0 ||
          !Array.isArray(stroke.pts) ||
          !stroke.pts.every(isPoint)
        ) {
          problems.push(
            path + " must be a stroke (" + STROKE_MODES.join(", ") + ") with [x, y] points",
          );
          return;
        }
        if (
          stroke.area
            ? stroke.pts.length < 3
            : !(isNumber(stroke.r) && stroke.r > 0) || !stroke.pts.length
        ) {
          problems.push(
            path +
              (stroke.area
                ? " outlines an area with fewer than 3 points"
                : " needs a radius and points"),
          );
        }
        if (
          stroke.mode === "biome" &&
          !(A9.gen && A9.gen.BIOMES
            ? A9.gen.BIOMES.some((b) => b[0] === stroke.biome)
            : typeof stroke.biome === "string")
        ) {
          problems.push(path + " paints an unknown biome: " + stroke.biome);
        }
      });
    });
  }

  // An override may only replace an anchor's fields with values of the same kind.
  function checkAnchorOverride(override, path, id, problems, anchors) {
    if (!isObject(override)) {
      problems.push(path + " must be an object");
      return;
    }
    const base = anchors.landmasses?.find((landmass) => landmass.id === id)?.anchor;
    if (!base) {
      return;
    }
    Object.keys(override).forEach((field) => {
      const expected = base[field];
      const value = override[field];
      if (expected === undefined) {
        return;
      }
      const isSameKind =
        typeof expected === "number"
          ? isNumber(value)
          : Array.isArray(expected) === Array.isArray(value) && typeof value === typeof expected;
      if (!isSameKind) {
        problems.push(
          path + "." + field + " must be a " + (Array.isArray(expected) ? "list" : typeof expected),
        );
      }
    });
  }

  function checkCelestial(celestial, problems, calendar, illuminations, realms) {
    if (!isObject(celestial)) {
      problems.push("celestial must be an object");
      return;
    }
    const MONTHS = calendar.months,
      MOONS = calendar.moons;
    const expect = (isValid, message) => {
      if (!isValid) {
        problems.push(message);
      }
    };
    expect(
      Number.isInteger(celestial.month) && celestial.month >= 1 && celestial.month <= MONTHS,
      "celestial.month must be a whole number from 1 to " + MONTHS,
    );
    const schedules = celestial.suns;
    const monthCodes = realms.concat([A9.format.DORMANT]);
    calendar.suns.forEach((sun) =>
      expect(
        isObject(schedules) &&
          Array.isArray(schedules[sun.id]) &&
          schedules[sun.id].length === MONTHS &&
          schedules[sun.id].every((value) => monthCodes.indexOf(value) >= 0),
        "celestial.suns." + sun.id + " must list " + MONTHS + " monthly states of " + monthCodes.join(", "),
      ),
    );
    expect(
      Array.isArray(celestial.moons) &&
        celestial.moons.length === MOONS &&
        celestial.moons.every(
          (moon) =>
            isObject(moon) &&
            realms.indexOf(moon.presence) >= 0 &&
            illuminations.indexOf(moon.illum) >= 0,
        ),
      "celestial.moons must list " +
        MOONS +
        " moons, each in one of " +
        realms.join(", ") +
        " with an illumination of " +
        illuminations.join(", "),
    );
    const isMoonIndex = (i) => Number.isInteger(i) && i >= 0 && i < MOONS;
    expect(
      celestial.twin === null ||
        celestial.twin === undefined ||
        (Array.isArray(celestial.twin) &&
          celestial.twin.length === 2 &&
          celestial.twin.every(isMoonIndex) &&
          celestial.twin[0] !== celestial.twin[1]),
      "celestial.twin must be empty or two different moon numbers",
    );
    expect(
      isOptional(celestial.crossings, isCount),
      "celestial.crossings must be a whole number ≥ 0",
    );
  }

  function checkSimulation(sim, problems) {
    if (!isObject(sim)) {
      problems.push("sim must be an object");
      return;
    }
    ["shuffle", "alternation"].forEach((counter) => {
      if (!isOptional(sim[counter], isCount)) {
        problems.push("sim." + counter + " must be a whole number ≥ 0");
      }
    });
    ["advanceMonths", "autoMoons"].forEach((flag) => {
      if (!isOptional(sim[flag], (value) => typeof value === "boolean")) {
        problems.push("sim." + flag + " must be true or false");
      }
    });
    if (!isOptional(sim.manualTears, Array.isArray)) {
      problems.push("sim.manualTears must be a list");
    }
  }

  A9.stateSchema = schema;
})((window.A9 = window.A9 || {}));
