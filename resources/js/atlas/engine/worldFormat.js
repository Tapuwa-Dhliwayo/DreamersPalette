/* worldFormat — the multi-realm world definition (format 3): its closed vocabularies,
 * the check the loader applies before a world opens, and the realm registry every
 * other module reads. Nothing here names a particular world; a world is its three
 * files (world.json, rules.json, anchors.json) combined into one definition.
 *
 * A realm is one surface of the world, drawn in its own tone. A world has one to
 * MAX_SURFACE_REALMS surface realms and may have a shared medium between them (the
 * open water that is the same place in every realm). Views are derived from them. */
(function (A9) {
  "use strict";

  const FORMAT = 3;
  const MAX_SURFACE_REALMS = 3;
  const TONES = ["gold", "violet", "teal", "ember"];
  const ROLES = [
    "supercontinent",
    "continent",
    "island",
    "cavern",
    "fragments",
    "polar-band",
    "seam-continent",
    "archipelago-nation",
    "phase-isles",
    "alternating-island",
    "frontier-family",
    "landmark",
    "aerial",
  ];
  const SETTLEMENT_KINDS = [
    "capital",
    "city",
    "town",
    "port",
    "fortress",
    "sanctuary",
    "sky-city",
    "underground-city",
    "tribal",
    "ruin",
  ];
  const BEHAVIOURS = ["drift", "phase", "alternate", "frozen", "fixed"];
  const LAYOUTS = ["point", "scatter", "arc", "chain", "open-water"];
  const CHECK_TYPES = [
    "oceanDominates",
    "present",
    "larger",
    "zoneBiomes",
    "hasBiomes",
    "polar",
    "between",
    "routeCrosses",
    "onlyContinent",
    "centredOn",
    "positions",
    "separate",
    "movement",
    "sunLonger",
    "calendar",
    "bridgeInEveryRealm",
    "located",
    "relative",
    "above",
    "continentalRegion",
    "skySpacing",
    "harbourChannel",
    "inlandSea",
    "waterLabel",
    "orbitalSky",
    "apart",
    "joined",
    "detached",
    "settlementOn",
    "settlementRelative",
    "undrawn",
  ];
  const EVENT_CONDITIONS = ["allMoonsIn", "noMoonsIn", "pairTogether", "phasing", "manual"];
  const SUN_CHARACTERS = ["summer", "winter"];
  // the codes of a sun's monthly schedule besides a realm id
  const DORMANT = "dormant";

  const format = {
    FORMAT,
    MAX_SURFACE_REALMS,
    TONES,
    ROLES,
    SETTLEMENT_KINDS,
    BEHAVIOURS,
    LAYOUTS,
    CHECK_TYPES,
    EVENT_CONDITIONS,
    SUN_CHARACTERS,
    DORMANT,
  };

  const isObject = (value) => value !== null && typeof value === "object" && !Array.isArray(value);

  // The problems that stop a definition opening, as sentences. An empty list is a valid world.
  format.problems = function (definition) {
    const problems = [];
    const expect = (isValid, message) => {
      if (!isValid) {
        problems.push(message);
      }
    };
    if (!isObject(definition)) {
      return ["the world definition must be an object"];
    }
    expect(
      definition.format === FORMAT,
      "world.format must be " + FORMAT + " (found " + definition.format + ")",
    );
    const realms = Array.isArray(definition.realms) ? definition.realms : [];
    expect(
      realms.length >= 1 && realms.length <= MAX_SURFACE_REALMS,
      "world.realms must list 1 to " + MAX_SURFACE_REALMS + " surface realms",
    );
    const realmIds = realms.map((realm) => realm && realm.id);
    expect(new Set(realmIds).size === realmIds.length, "realm ids must be unique");
    realms.forEach((realm) => {
      expect(
        isObject(realm) && typeof realm.id === "string" && realm.id !== "",
        "every realm needs an id",
      );
      expect(realm && TONES.includes(realm.tone), "realm " + (realm && realm.id) + ": tone must be one of " + TONES.join(", "));
    });
    const tones = realms.map((realm) => realm && realm.tone);
    expect(new Set(tones).size === tones.length, "each realm needs its own tone");
    if (definition.between !== undefined) {
      expect(
        isObject(definition.between) && typeof definition.between.id === "string",
        "world.between needs an id",
      );
    }
    const rules = definition.rules || {};
    const anchors = definition.anchors || {};
    const landmasses = Array.isArray(anchors.landmasses) ? anchors.landmasses : [];
    expect(landmasses.length > 0, "anchors.landmasses must list the world's landmasses");
    const landmassIds = landmasses.map((landmass) => landmass && landmass.id);
    expect(new Set(landmassIds).size === landmassIds.length, "landmass ids must be unique");
    landmasses.forEach((landmass) => {
      const name = "landmass " + (landmass && landmass.id);
      expect(isObject(landmass) && ROLES.includes(landmass.role), name + ": role must be one of " + ROLES.join(", "));
      expect(
        landmass && realmIds.includes(landmass.realm),
        name + ": realm must be one of " + realmIds.join(", "),
      );
      if (landmass && landmass.behaviour !== undefined) {
        expect(BEHAVIOURS.includes(landmass.behaviour), name + ": unknown behaviour " + landmass.behaviour);
      }
      (landmass && landmass.settlements ? landmass.settlements : []).forEach((settlement) => {
        expect(
          settlement && SETTLEMENT_KINDS.includes(settlement.kind),
          name + ": settlement " + (settlement && settlement.id) + " needs a kind of " + SETTLEMENT_KINDS.join(", "),
        );
        expect(
          settlement && (Array.isArray(settlement.at) || (isObject(settlement.at) && (settlement.at.group || settlement.at.aerial))),
          name + ": settlement " + (settlement && settlement.id) + " needs `at` as [x, y], {group} or {aerial}",
        );
      });
      (landmass && landmass.members ? landmass.members : []).forEach((member) => {
        expect(
          member && member.layout && LAYOUTS.includes(member.layout.type),
          name + ": every member needs a layout of " + LAYOUTS.join(", "),
        );
        if (member && member.behaviour !== undefined) {
          expect(BEHAVIOURS.includes(member.behaviour), name + ": unknown behaviour " + member.behaviour);
        }
      });
    });
    (anchors.entrances || []).forEach((entrance) => {
      const name = "entrance " + (entrance && entrance.id);
      expect(
        entrance && Array.isArray(entrance.ends) && entrance.ends.length >= 2,
        name + ": needs `ends`, at least two sites in different realms",
      );
      ((entrance && entrance.ends) || []).forEach((end) => {
        expect(
          isObject(end) && (end.settlement || landmassIds.includes(end.landmass)),
          name + ": every end needs a `settlement` or a `landmass` with `at`",
        );
      });
    });
    (rules.canonChecks || []).forEach((check) => {
      expect(
        check && CHECK_TYPES.includes(check.type),
        "canonChecks: unknown check type " + (check && check.type),
      );
    });
    Object.entries((rules.celestial && rules.celestial.events) || {}).forEach(([id, event]) => {
      expect(
        event && event.when && EVENT_CONDITIONS.includes(event.when.type),
        "celestial event " + id + ": when.type must be one of " + EVENT_CONDITIONS.join(", "),
      );
    });
    ((definition.calendar && definition.calendar.suns) || []).forEach((sun) => {
      expect(SUN_CHARACTERS.includes(sun.character), "sun " + sun.id + ": character must be summer or winter");
    });
    if (definition.sky !== undefined) {
      const sky = definition.sky;
      expect(
        isObject(sky) &&
          Array.isArray(sky.months) &&
          sky.months.every((month) => isObject(month) && typeof month.name === "string" && month.days > 0),
        "world.sky.months must list {name, days} for each month",
      );
      expect(
        isObject(sky) &&
          Array.isArray(sky.moons) &&
          sky.moons.every((moon) => isObject(moon) && typeof moon.id === "string" && moon.periodDays > 0),
        "world.sky.moons must list {id, label, periodDays} for each moon",
      );
      expect(
        !definition.calendar,
        "world.sky (orbital moons) and world.calendar (moons that phase between realms) cannot both be set",
      );
    }
    return problems;
  };

  // The definition a world opens with: views, editable views, terrain palettes and the
  // feature view lists are derived from the realms unless the world lists them itself.
  format.expand = function (definition) {
    if (!definition || definition.kind !== "multi-realm") {
      return definition;
    }
    const problems = format.problems(definition);
    if (problems.length) {
      throw new Error("Invalid world definition: " + problems.slice(0, 3).join("; ") + ".");
    }
    const world = structuredClone(definition);
    const between = world.between || null;
    const views = world.realms.map((realm) => ({
      id: realm.id,
      label: realm.label || realm.name,
      tone: realm.tone,
      title: realm.title || realm.name.toUpperCase(),
      subtitle: realm.subtitle || "",
    }));
    if (world.realms.length > 1) {
      const overlap = world.overlap || {};
      views.push({
        id: "overlap",
        label: overlap.label || "Overlap",
        title: overlap.title || "REALM OVERLAP",
        subtitle: overlap.subtitle || "",
      });
    }
    if (between) {
      views.push({
        id: between.id,
        label: between.label || between.name,
        title: between.title || between.name.toUpperCase(),
        subtitle: between.subtitle || "",
      });
    }
    world.views = world.views || views;
    world.editableViews = world.editableViews || world.realms.filter((r) => r.editable).map((r) => r.id);
    world.terrainPalette =
      world.terrainPalette ||
      Object.fromEntries(world.realms.map((realm) => [realm.id, realm.terrainPalette || []]));
    const features = world.features || {};
    const seam = features.seamWrap;
    if (seam && seam.realms) {
      seam.views = seam.realms.concat(world.realms.length > 1 ? ["overlap"] : []);
    }
    if (features.journeys === true && between) {
      features.journeys = { views: [between.id] };
    }
    world.features = features;
    return world;
  };

  // ---------------- realm registry (reads the open world) ----------------
  const realms = {};
  const open = () => (A9.world && A9.world.realms) || [];
  realms.list = open;
  realms.ids = () => open().map((realm) => realm.id);
  realms.get = (id) => open().find((realm) => realm.id === id) || null;
  realms.has = (id) => open().some((realm) => realm.id === id);
  realms.tone = (id) => {
    const realm = realms.get(id);
    return realm ? realm.tone : TONES[0];
  };
  realms.isWrapped = (id) => {
    const realm = realms.get(id);
    return !!realm && realm.wrap === "y";
  };
  // the id of the realm whose map wraps top to bottom, if there is one
  realms.wrapped = () => {
    const realm = open().find((entry) => entry.wrap === "y");
    return realm ? realm.id : null;
  };
  realms.medium = () => (A9.world && A9.world.between) || null;
  realms.mediumId = () => {
    const medium = realms.medium();
    return medium ? medium.id : null;
  };
  // the realm after this one in the world's order: moons and schedules step through it
  realms.next = (id) => {
    const ids = realms.ids();
    return ids[(ids.indexOf(id) + 1) % ids.length];
  };
  realms.first = () => realms.ids()[0] || null;

  A9.format = format;
  A9.realms = realms;
})((window.A9 = window.A9 || {}));
