/* app — the atlas controller. Owns the saved state and the built world, runs builds and
 * zoom-detail tiles, drives the animation loop, and exposes every action the UI can take.
 * It holds no UI markup: views read app.state, app.world, app.status and the engine
 * modules directly, and re-render when app.notify() announces a change to a topic they
 * follow (see src/hooks/useAtlas.js).
 *
 * Topics: progress (loading overlay), status (build/zoom/detail info, toast, drawer),
 * view (realm, roll), sky, state (seed, generation, locks, params, layers, edits, sim
 * settings), history, world, selection, tool, sim (play/speed), journey. */
import { attachAtlasDocument } from "./atlasDocument.js";
import { createDetailTiles } from "./detailTiles.js";
import { createWorldBuilder } from "./worldBuild.js";
import { exportMapSVG, exportWorldFile, downloadMapPNG, renderMapPNG } from "./mapExports.js";

const A9 = window.A9;
const W = A9.W,
  H = A9.H;

const toRoman = (n) =>
  [[10, "X"], [9, "IX"], [5, "V"], [4, "IV"], [1, "I"]].reduce((out, [value, symbol]) => {
    while (n >= value) {
      out += symbol;
      n -= value;
    }
    return out;
  }, "");
// the moons are numbered in Roman numerals, whatever their count
const MOON_NAMES = Array.from({ length: 24 }, (_, i) => toRoman(i + 1));

const initialPresentation = {
  loading: true,
  loadingText: "Gathering the memories of eighteen dead worlds…",
  loadingProgress: 0,
  buildInfo: "building…",
  detailInfo: "",
  zoomLevel: "1.0×",
  toast: "",
  toastVisible: false,
  editingSchedule: false,
  pendingTwin: null,
  journey: null,
  buildFailed: false,
};

const app = {
  world: null,
  state: null,
  selection: null,
  checks: [],
  elements: null,
  MOON_NAMES,
  status: { ...initialPresentation },
  get definition() {
    return A9.world;
  },
  get view() {
    const { realm, roll } = A9.render.view;
    return { realm, roll };
  },
  get kind() {
    return A9.kind();
  },
  get editingTool() {
    const { tool, shape, brush } = A9.ix;
    return { tool, shape, brush, isEditing: A9.ix.isEditTool(tool) };
  },
  get motion() {
    return { playing: A9.sim.playing, speed: A9.sim.speed };
  },
  get history() {
    return {
      canUndo: A9.persist.canUndo(),
      canRedo: A9.persist.canRedo(),
      undoLabel: A9.persist.undoLabel(),
    };
  },
};
A9.app = app;

// ---------------- change notification ----------------
const listeners = new Set();
const versions = {};
app.subscribe = (listener) => {
  listeners.add(listener);
  return () => listeners.delete(listener);
};
app.version = (topics) => topics.map((topic) => versions[topic] || 0).join(":");
app.notify = (...topics) => {
  topics.forEach((topic) => {
    versions[topic] = (versions[topic] || 0) + 1;
  });
  listeners.forEach((listener) => listener());
};
function setStatus(patch, topic) {
  Object.assign(app.status, patch);
  app.notify(topic || "status");
}
let toastTimer = null;
app.toast = function (message) {
  clearTimeout(toastTimer);
  setStatus({ toast: message, toastVisible: true });
  toastTimer = setTimeout(() => setStatus({ toastVisible: false }), 2600);
};

// the realm a region belongs to: a realm name, or 'both' / 'all' for every realm
const regionRealm = (region) => A9.kind().realmOfRegion(region);
app.realmOfRegion = regionRealm;

// ---------------- document lifecycle ----------------
let session = null;
let worldCamera = null;
const projectionCameras = new Map();
const isSkyView = (realm) => !A9.rules.topology && (realm === "sky" || realm === "skyways");
app.mount = function (elements, initialState) {
  if (session) {
    throw new Error("The atlas is already mounted in this document.");
  }
  if (!initialState) {
    throw new Error("The atlas needs the host's saved state to mount.");
  }
  app.placing = null;
  const lifecycle = new window.AbortController();
  const { signal } = lifecycle;
  const cleanups = [];
  session = lifecycle;
  const definition = app.definition;

  async function boot() {
    const state = initialState;
    app.elements = elements;
    app.state = state;
    attachAtlasDocument({
      elements,
      definition,
      kind: app.kind,
      renderer: A9.render,
      interaction: A9.ix,
      simulation: A9.sim,
      generator: A9.gen,
      fitView,
      signal,
      cleanups,
    });
    cleanups.push(
      A9.on("sky", () => {
        refreshBridge(false);
        runChecks();
        A9.render.markDirty();
        app.notify("sky");
      }),
      A9.on("history", () => app.notify("history")),
      A9.on("alternate", () => app.notify("selection")),
      A9.on("selection", () => app.notify("selection")),
      A9.on("tool", () => app.notify("tool")),
    );
    app.notify("state", "sky", "history");
    restoreView();
    await app.rebuild("all");
  }

  Promise.resolve()
    .then(() => {
      if (!signal.aborted) {
        return boot();
      }
    })
    .catch((error) => {
      if (!signal.aborted) {
        setStatus({ loadingText: "Atlas failed to start: " + error.message }, "progress");
      }
    });

  return () => {
    if (signal.aborted) {
      return;
    }
    lifecycle.abort();
    builder.cancel();
    for (const dispose of cleanups) {
      dispose();
    }
    clearTimeout(toastTimer);
    detailTiles.cancel();
    A9.persist.clearHistory();
    Object.assign(app, {
      elements: null,
      state: null,
      world: null,
      selection: null,
      checks: [],
      status: { ...initialPresentation },
    });
    window.__atlasReady = false;
    worldCamera = null;
    projectionCameras.clear();
    session = null;
    app.notify(
      "state",
      "world",
      "view",
      "status",
      "progress",
      "selection",
      "tool",
      "sky",
      "history",
      "sim",
      "journey",
    );
  };
};

function fitView() {
  A9.render.resize();
  app.zoomFit();
  app.notify("view");
}

function restoreView() {
  A9.render.view.roll = !!app.state.view.roll;
  applyRealm(app.state.view.realm);
}

// ---------------- generation pipeline ----------------
const builder = createWorldBuilder({
  prepare: () => {
    window.__atlasReady = false;
    setStatus(
      {
        loading: true,
        buildFailed: false,
        loadingText: "Generating the atlas…",
        loadingProgress: 0,
      },
      "progress",
    );
    setStatus({ detailInfo: "" });
  },
  reportProgress: (loadingText, loadingProgress) =>
    setStatus(
      { loadingText, loadingProgress: loadingProgress ?? app.status.loadingProgress },
      "progress",
    ),
  reportDetail: (detailInfo) => setStatus({ detailInfo }),
  publish: (world, rasters, milliseconds) => {
    const firstBuild = !app.world;
    displayWorld(world, rasters);
    if (firstBuild && isSkyView(app.view.realm)) {
      A9.render.fitSky(world, app.view.realm);
    }
    if (app.selection) {
      A9.ix.select(app.selection);
    }
    app.viewChanged();
    setStatus({ buildInfo: "Built in " + (milliseconds / 1000).toFixed(1) + " s" });
    setStatus({ loading: false }, "progress");
  },
  fail: (error) => {
    console.error(error);
    const message = "Generation failed: " + error.message;
    setStatus({ loading: !app.world, buildFailed: true, loadingText: message }, "progress");
    app.toast(message);
  },
  complete: () => {
    A9.render.markDirty();
    window.__atlasReady = true;
    app.notify("progress");
    A9.emit("built");
  },
});
app.rebuild = (scope) =>
  builder.rebuild({
    scope,
    state: app.state,
    kind: app.kind,
    world: app.world,
    rasters: A9.render.getRasters(),
    definition: app.definition,
  });
// The bridge moves with the sky; only a multi-realm world with a bridge has one.
function refreshBridge(isReset) {
  if (A9.world.kind !== "multi-realm") {
    return;
  }
  if (isReset) {
    A9.sim.resetBridge();
  }
  A9.render.updateBridge();
}
function displayWorld(world, rasters) {
  app.world = world;
  A9.render.tiles = {};
  A9.render.setRasters(rasters);
  A9.render.buildOverlay(world);
  refreshBridge(true);
  runChecks();
  app.notify("world");
}
function runChecks() {
  if (!app.world || !A9.worldHas("canonChecks")) {
    app.checks = [];
    return;
  }
  app.checks = A9.validator.run(app.world, app.state);
  app.notify("world");
}
app.runChecks = runChecks;

// ---------------- view ----------------
const detailTiles = createDetailTiles({
  renderer: A9.render,
  raster: A9.raster,
  gridResolution: A9.gen.RES,
  width: W,
  height: H,
  report: (detailInfo) => setStatus({ detailInfo }),
});
app.viewChanged = function () {
  A9.render.markDirty();
  if (app.elements) {
    app.elements.tooltip.style.opacity = 0;
  }
  detailTiles.schedule(app.world);
  const zoomLevel = A9.render.zoomRel().toFixed(1) + "×";
  if (zoomLevel !== app.status.zoomLevel) {
    setStatus({ zoomLevel });
  }
};

app.setRealm = function (realm) {
  if (!app.state || !app.definition.views.some((view) => view.id === realm)) {
    return;
  }
  app.placing = null;
  applyRealm(realm);
};
app.activateView = (position) => {
  const view = app.definition.views[position];
  if (view) {
    app.setRealm(view.id);
  }
};
function applyRealm(realm) {
  const previous = A9.render.view.realm;
  if (A9.rules.topology && previous && previous !== realm) {
    if (app.selection) A9.ix.select(null);
    const { s, ox, oy, roll } = A9.render.view;
    projectionCameras.set(previous, { s, ox, oy, roll });
    Object.assign(A9.render.view, projectionCameras.get(realm) || { roll: false });
    app.state.view.roll = A9.render.view.roll;
  }
  if (isSkyView(realm) && !isSkyView(previous)) {
    const { w, h } = A9.render.size;
    worldCamera = [...A9.render.toWorld(w / 2, h / 2), A9.render.view.s];
    if (app.world) A9.render.fitSky(app.world, realm);
  }
  if (!isSkyView(realm) && isSkyView(previous) && worldCamera) {
    A9.render.flyTo(...worldCamera);
    worldCamera = null;
  }
  A9.render.view.realm = realm;
  app.state.view.realm = realm;
  if (!app.canEdit() && A9.ix.tool !== "select") {
    A9.ix.setTool("select");
  }
  // moving between co-located realms reads as a phasing aurora
  if (!A9.rules.topology && A9.realms.ids().length > 1) {
    A9.render.addFx({ type: "aurora", dur: 1400, intensity: 0.6 });
  }
  app.viewChanged();
  app.notify("view", "sky");
}
app.setRoll = function (isRolled) {
  A9.render.view.roll = isRolled;
  app.state.view.roll = isRolled;
  A9.realms.ids().forEach((realm) => {
    if (A9.realms.isWrapped(realm)) {
      A9.render.tiles[realm] = null;
    }
  });
  if (app.selection) {
    A9.ix.select(app.selection);
  }
  app.viewChanged();
  app.notify("view", "selection");
};
app.toggleRoll = () => app.setRoll(!A9.render.view.roll);
app.zoomBy = function (factor) {
  A9.render.zoomAt(A9.render.size.w / 2, A9.render.size.h / 2, factor);
  app.viewChanged();
};
app.zoomFit = function () {
  if (isSkyView(app.view.realm)) {
    A9.render.fitSky(app.world, app.view.realm);
  } else {
    A9.render.fit();
  }
  app.viewChanged();
};
// Flashes the seam inset and the labels of the continent that crosses the seam.
app.flashSeam = function () {
  const seam = seamContinent();
  const inset = document.getElementById("seamInset");
  if (inset) {
    inset.classList.remove("flash");
    void inset.offsetWidth;
    inset.classList.add("flash");
  }
  document.querySelectorAll('.lbl[data-key="' + seam.id + '"]').forEach((label) => {
    label.classList.remove("flash");
    void label.getBoundingClientRect();
    label.classList.add("flash");
  });
};
const seamContinent = () =>
  A9.anchors.landmasses.find(
    (def) => def.role === "seam-continent" && (!A9.rules.topology || def.realm === app.view.realm),
  ) || null;
app.seamContinent = seamContinent;
// Draws the seam inset: both map edges stacked so the seam runs through the middle.
app.drawInset = function (canvas) {
  const rasters = A9.render.getRasters();
  const seam = seamContinent();
  if (!canvas || !rasters || !app.world || !seam) {
    return;
  }
  const raster = rasters[seam.realm];
  const x = canvas.getContext("2d");
  const w = canvas.width,
    h = canvas.height;
  x.clearRect(0, 0, w, h);
  const sx0 = seam.anchor.x - 760,
    sx1 = seam.anchor.x + 760,
    half = 300;
  const k = raster.land.width / W;
  const draw = (source) => {
    // bottom band (world y H-half..H) on top, then top band (0..half) below: the seam in the middle
    x.drawImage(source, sx0 * k, (H - half) * k, (sx1 - sx0) * k, half * k, 0, 0, w, h / 2);
    x.drawImage(source, sx0 * k, 0, (sx1 - sx0) * k, half * k, 0, h / 2, w, h / 2);
  };
  draw(raster.water);
  draw(raster.land);
  x.strokeStyle = "rgba(255,255,255,0.35)";
  x.setLineDash([3, 4]);
  x.beginPath();
  x.moveTo(0, h / 2);
  x.lineTo(w, h / 2);
  x.stroke();
  x.setLineDash([]);
  const dx = ((seam.anchor.x - sx0) / (sx1 - sx0)) * w;
  x.fillStyle = "#f2cf73";
  x.beginPath();
  x.arc(dx, h / 2, 4, 0, Math.PI * 2);
  x.fill();
};

// ---------------- simulation ----------------
app.togglePlay = function () {
  A9.sim.playing = !A9.sim.playing;
  app.notify("sim");
};
app.setSpeed = function (speed) {
  A9.sim.speed = speed;
  app.notify("sim");
};
app.phasingAurora = () => A9.render.addFx({ type: "aurora", dur: 4200, intensity: 1.2 });
app.shiftAlternating = function () {
  A9.sim.shiftAlternating();
};
app.nexusTear = function () {
  const view = A9.render.view.realm;
  const realm = A9.realms.has(view) ? view : A9.realms.ids().find((id) => A9.anchors.nexusZones(id).length);
  A9.sim.spawnTear(realm);
  if (!A9.sim.playing) {
    app.toast("A Nexus tear opens — press Play to watch it run its course.");
  }
};
app.setSimFlag = function (flag, isOn) {
  app.state.sim[flag] = isOn;
  app.notify("state");
};

// ---------------- sky ----------------
app.setMonth = (month) => A9.sim.setMonth(month);
app.toggleScheduleEditing = () =>
  setStatus({ editingSchedule: !app.status.editingSchedule }, "sky");
app.cycleSunState = function (sun, month) {
  const schedule = app.state.celestial.suns[sun];
  A9.persist.checkpoint(app.state, "edit solar schedule");
  // a sun's month cycles through each realm, then dormant
  const states = A9.realms.ids().concat([A9.format.DORMANT]);
  schedule[month - 1] = states[(states.indexOf(schedule[month - 1]) + 1) % states.length];
  A9.emit("sky");
};
app.resetSchedule = function () {
  A9.persist.checkpoint(app.state, "reset solar schedule");
  const defaults = A9.anchors.celestialDefaults;
  Object.keys(defaults.suns).forEach((sun) => {
    app.state.celestial.suns[sun] = defaults.suns[sun].slice();
  });
  A9.emit("sky");
};
app.cycleIllumination = function (moonIndex) {
  const moons = app.state.celestial.moons,
    illuminations = A9.rules.celestial.illuminations;
  moons[moonIndex].illum =
    illuminations[(illuminations.indexOf(moons[moonIndex].illum) + 1) % illuminations.length];
  A9.render.markDirty();
  app.notify("sky");
};
// A moon click phases it, unless a Twin Phase pair is being chosen.
app.pickMoon = function (moonIndex) {
  const celestial = app.state.celestial;
  const pending = app.status.pendingTwin;
  if (!pending) {
    A9.persist.checkpoint(app.state, "phase moon " + MOON_NAMES[moonIndex]);
    A9.sim.phaseMoon(moonIndex);
    return;
  }
  const pair = pending.concat([moonIndex]);
  if (pair.length < 2) {
    setStatus({ pendingTwin: pair }, "sky");
    app.toast("Pick the second moon of the pair.");
    return;
  }
  if (pair[0] !== pair[1]) {
    celestial.twin = pair;
    app.toast(
      "Twin Phase: moons " +
        MOON_NAMES[pair[0]] +
        " & " +
        MOON_NAMES[pair[1]] +
        " now phase together.",
    );
  }
  setStatus({ pendingTwin: null }, "sky");
};
app.toggleTwin = function () {
  const celestial = app.state.celestial;
  if (celestial.twin) {
    celestial.twin = null;
    app.notify("sky");
    app.toast("Twin Phase ended.");
    return;
  }
  setStatus({ pendingTwin: [] }, "sky");
  app.toast("Twin Phase: choose two moons.");
};
app.crossing = function () {
  A9.persist.checkpoint(app.state, "crossing");
  const moonIndices = A9.sim.crossing();
  app.toast(
    "Crossing: moons " +
      moonIndices.map((moonIndex) => MOON_NAMES[moonIndex]).join(", ") +
      " phase together" + (A9.realms.medium() ? " — " + A9.realms.medium().name + " stirs." : "."),
  );
};
app.moonfall = function () {
  A9.sim.moonfall();
  app.toast(
    "Moonfall: a moon looms enormous through the overlap — an effect of realm overlap, not a real approach.",
  );
};

// ---------------- generation & editing ----------------
// the seed a world starts from: its canon's, else the one in its definition
const originalSeed = () => A9.stateSchema.originalSeed(app.definition);
app.applySeed = function (seedText) {
  if (app.world?.frozen) return;
  if (app.kind.regions().some(id => app.state.locks[id])) {
    app.toast("Unlock your regions before changing the whole map seed.");
    return;
  }
  const seed = seedText.trim() || originalSeed();
  A9.persist.checkpoint(app.state, "seed → " + seed);
  app.state.seed = seed;
  app.state.gen = {};
  app.notify("state");
  app.rebuild("all");
};
app.randomSeed = function () {
  const seedWords = A9.world.seedWords || ["seed"];
  const random = Math.random;
  app.applySeed(
    seedWords[Math.floor(random() * seedWords.length)] + "-" + Math.floor(random() * 9000 + 1000),
  );
};
function incrementGeneration(kind, regions) {
  const state = app.state;
  const affectedRealms = new Set();
  regions.forEach((region) => {
    if (state.locks[region]) {
      return;
    }
    state.gen[region] = state.gen[region] || { coast: 0, terrain: 0 };
    state.gen[region][kind] = (state.gen[region][kind] ?? 0) + 1;
    affectedRealms.add(regionRealm(region));
  });
  return affectedRealms;
}
// what a regeneration touches: everything, one realm, or nothing
function rebuildScope(affectedRealms) {
  const realms = [...affectedRealms];
  if (realms.includes("all") || realms.includes("both") || realms.length > 1) {
    return "all";
  }
  return realms.length === 1 ? realms[0] : null;
}
app.regen = function (kind, region, layerOnly = false) {
  if (app.world?.frozen) return;
  if (kind !== "coast" && kind !== "terrain") {
    throw new Error("Unknown regeneration target: " + kind);
  }
  const regions = region ? [region] : app.kind.regions().filter(id => !layerOnly || regionRealm(id) === app.view.realm);
  if (regions.every((regionId) => app.state.locks[regionId])) {
    app.toast("Everything is locked — nothing to regenerate.");
    return;
  }
  A9.persist.checkpoint(
    app.state,
    (kind === "coast" ? "new coastlines" : "new terrain") + (region ? " · " + region : ""),
  );
  const scope = rebuildScope(incrementGeneration(kind, regions));
  app.notify("state");
  return app.rebuild(scope);
};
// A generated world's template settings (continents, islands, warmth, rainfall).
app.setWorldSetting = function (setting, value) {
  A9.persist.checkpoint(app.state, setting + " → " + value);
  app.state.params.world = Object.assign({}, app.state.params.world || {}, { [setting]: value });
  app.notify("state");
  app.rebuild("all");
};
app.shuffleUnstable = function () {
  A9.persist.checkpoint(app.state, "shuffle unstable islands");
  A9.sim.shuffleUnstable();
  app.toast("Unstable islands phased to new sites. Stable nations stayed in their zones.");
};
app.resetToCanonical = function () {
  const state = app.state;
  A9.persist.checkpoint(state, "reset to canonical seed");
  const { seed, gen, params, edits, anchorsOverride, placements, locks, sim } = A9.stateSchema.defaultState(
    app.definition,
  );
  Object.assign(state, { seed, gen, params, edits, anchorsOverride, placements, locks });
  state.sim.shuffle = sim.shuffle;
  app.notify("state");
  app.rebuild("all");
  app.toast("Reset to the canonical seed (undo with Ctrl+Z).");
};
app.canEdit = () => !app.world?.frozen && (A9.world.editableViews || []).includes(A9.render.view.realm);
app.editRealm = () => A9.render.view.realm;
app.placementTarget = function (key) {
  if (!app.canEdit() || !A9.rules.topology) return null;
  const realm = app.view.realm;
  const site = app.world.features.settlements.find(s => s.realm === realm && s.entity === key && Array.isArray(s.at));
  if (site) return { host: site.landmass, settlement: true };
  if (A9.realms.get(realm)?.labels?.some(label => label.entity === key)) return { host: key };
  return null;
};
app.beginPlacement = function (key) {
  app.chooseTool("select");
  app.placing = key;
  app.notify("selection");
  if (key) app.toast("Choose a position on the map. Esc cancels.");
};
app.correctPlacement = function (key, point) {
  const target = app.placementTarget(key);
  if (!target || app.state.locks[target.host]) return;
  if (point && (point.x < 0 || point.x > A9.W || point.y < 0 || point.y > A9.H)) {
    app.toast("Choose a point inside the map.");
    return;
  }
  A9.persist.checkpoint(app.state, "place " + A9.rules.entities[key].name);
  if (point) app.state.placements[key] = point;
  else delete app.state.placements[key];
  app.placing = null;
  app.notify("selection", "state");
  return app.rebuild(app.view.realm);
};
app.chooseTool = function (tool) {
  app.placing = null;
  if (tool !== "select" && !app.canEdit()) {
    if ((A9.world.editableViews || []).length) {
      app.toast("Switch to an editable view to reshape the land.");
    }
    return;
  }
  A9.ix.setTool(tool);
};
app.setBrush = function (size) {
  A9.ix.brush = size;
  app.notify("tool");
};
app.setBrushShape = function (shape) {
  A9.ix.shape = shape;
  A9.ix.setTool(A9.ix.tool);
};
app.setTerrain = function (id) {
  A9.ix.terrain = id;
  app.notify("tool");
};

// What the terrain tool can paint in a view: three ways to reshape the ground, then the
// world's biomes (world.terrainPalette[view], or the planet climate biomes).
const PLANET_PALETTE = [
  "forest",
  "jungle",
  "taiga",
  "grazing belt",
  "savanna",
  "open plains",
  "desert",
  "dune sea",
  "marsh",
  "tundra",
  "ice",
  "farmland",
];
// swatch names short enough for the palette; the full biome name shows on hover
const SHORT_NAMES = {
  "grazing belt": "grassland",
  "open plains": "plains",
  "dune sea": "dunes",
  "pastoral hills": "pastoral",
  "mesa country": "mesa",
  "basalt fields": "basalt",
  "ash plain": "ash",
  "fragment meadow": "meadow",
  "sage downs": "downs",
  "rose limestone": "limestone",
  "crystal ridge": "crystal",
  "violet forest": "violet wood",
};
const RESHAPE = [
  { id: "raise", mode: "raise", label: "Mountains", colour: "#877c6b" },
  { id: "lower", mode: "lower", label: "Lowlands", colour: "#6a985a" },
  { id: "restore", mode: "restore", label: "Natural", colour: null },
];
app.terrainPalette = function (view) {
  const own = A9.world.terrainPalette && A9.world.terrainPalette[view || app.editRealm()];
  const biomes = (own || PLANET_PALETTE)
    .map((label) => A9.gen.BIOMES.find((b) => b[0] === label))
    .filter(Boolean)
    .map(([biome, colour]) => ({
      id: biome,
      mode: "biome",
      biome,
      label: SHORT_NAMES[biome] || biome,
      colour,
    }));
  return RESHAPE.concat(biomes);
};
// The chosen palette entry, or the view's first biome when the choice isn't in this view.
app.terrainEntry = function () {
  const palette = app.terrainPalette();
  return (
    palette.find((entry) => entry.id === A9.ix.terrain) ||
    palette.find((entry) => entry.mode === "biome") ||
    palette[0]
  );
};

// Stroke colours: land green, sea blue, terrain the colour it paints.
function strokeColour(stroke) {
  switch (stroke.tool) {
    case "paint":
      return "#b6e39a";
    case "erase":
      return "#5aa0e8";
    case "terrain":
      return app.terrainEntry().colour || "#f3ead2"; // Natural has no colour of its own
    default:
      throw new Error("Unknown editing tool: " + stroke.tool);
  }
}
app.previewStroke = function (stroke) {
  let preview = document.getElementById("strokePreview");
  const journeyLayer = document.querySelector(".ly-journey");
  if (!preview && journeyLayer) {
    preview = A9.render.el("path", { id: "strokePreview" }, journeyLayer);
  }
  if (!preview) {
    return;
  }
  const look = previewLook(stroke);
  preview.setAttribute("class", look.className);
  preview.style.stroke = look.colour;
  preview.style.fill = look.fill;
  preview.setAttribute("stroke-width", look.width);
  const points = stroke.pts.map((point) => [point[0], A9.render.mapY(stroke.realm, point[1])]);
  preview.setAttribute(
    "d",
    A9.render.pathD(points.length > 1 ? points : [points[0], [points[0][0] + 0.1, points[0][1]]]) +
      look.close,
  );
};
// A brush previews as a wide translucent path; an outline as a thin, filled, closed shape.
function previewLook(stroke) {
  const colour = strokeColour(stroke);
  switch (stroke.shape) {
    case "area":
      return {
        className: "stroke-preview stroke-area",
        colour,
        fill: colour,
        width: 2 / A9.render.view.s,
        close: " Z",
      };
    case "brush":
      return { className: "stroke-preview", colour, fill: "none", width: stroke.r * 2, close: "" };
    default:
      throw new Error("Unknown stroke shape: " + stroke.shape);
  }
}
const removePreview = () => {
  const preview = document.getElementById("strokePreview");
  if (preview) {
    preview.remove();
  }
};
app.commitStroke = function (stroke) {
  if (stroke.shape === "area" && stroke.pts.length < 3) {
    removePreview();
    return; // a click, not an outline
  }
  const record = Object.assign(strokeMode(stroke.tool), strokeShape(stroke), { pts: stroke.pts });
  A9.persist.checkpoint(app.state, undoLabel(record));
  app.state.edits[stroke.realm] = (app.state.edits[stroke.realm] || []).concat([record]);
  app.rebuild(stroke.realm).then(removePreview);
};
// What a stroke does, as saved: the tool's mode, and the biome for biome paint.
function strokeMode(tool) {
  switch (tool) {
    case "paint":
    case "erase":
      return { mode: tool };
    case "terrain": {
      const entry = app.terrainEntry();
      return entry.biome ? { mode: entry.mode, biome: entry.biome } : { mode: entry.mode };
    }
    default:
      throw new Error("Unknown editing tool: " + tool);
  }
}
// Its shape, as saved: an outline is marked area, a brush keeps its radius.
function strokeShape(stroke) {
  switch (stroke.shape) {
    case "area":
      return { area: true };
    case "brush":
      return { r: stroke.r };
    default:
      throw new Error("Unknown stroke shape: " + stroke.shape);
  }
}
function undoLabel(record) {
  switch (record.mode) {
    case "paint":
      return "add land";
    case "erase":
      return "make sea";
    case "biome":
      return "paint " + record.biome;
    case "raise":
      return "raise mountains";
    case "lower":
      return "sink lowlands";
    case "restore":
      return "restore natural terrain";
    default:
      throw new Error("Unknown stroke mode: " + record.mode);
  }
}
// Clears one view's land and sea edits ('land') or its terrain paint ('terrain').
app.clearEdits = function (group) {
  if (app.world?.frozen) return;
  const realm = app.canEdit() ? app.editRealm() : A9.world.editableViews[0];
  const edits = editGroup(group);
  const strokes = app.state.edits[realm] || [];
  if (!strokes.some(edits.has)) {
    app.toast(edits.none);
    return;
  }
  A9.persist.checkpoint(app.state, edits.undo + " · " + realm);
  app.state.edits[realm] = strokes.filter((stroke) => !edits.has(stroke));
  app.rebuild(realm);
};
// The two kinds of edit a view keeps: land and sea strokes, and terrain paint.
function editGroup(group) {
  const isTerrain = (stroke) => A9.gen.TERRAIN_MODES.indexOf(stroke.mode) >= 0;
  switch (group) {
    case "land":
      return {
        has: (stroke) => !isTerrain(stroke),
        none: "No land or sea edits in this view.",
        undo: "clear land edits",
      };
    case "terrain":
      return { has: isTerrain, none: "No painted terrain in this view.", undo: "clear terrain" };
    default:
      throw new Error("Unknown edit group: " + group);
  }
}
const generativeSnapshot = () =>
  JSON.stringify({
    e: app.state.edits,
    g: app.state.gen,
    p: app.state.params,
    s: app.state.seed,
    a: app.state.anchorsOverride,
    placements: app.state.placements,
  });
app.undo = async function (isRedo) {
  const before = generativeSnapshot();
  const label = isRedo ? A9.persist.redo(app.state) : A9.persist.undo(app.state);
  if (!label) {
    return;
  }
  app.toast((isRedo ? "Redo: " : "Undo: ") + label);
  if (app.view.realm !== app.state.view.realm || app.view.roll !== !!app.state.view.roll) {
    restoreView();
  }
  app.notify("state", "sky");
  if (before !== generativeSnapshot()) {
    await app.rebuild("all");
  } else {
    refreshBridge(true);
    runChecks();
    A9.render.markDirty();
  }
};

// ---------------- regions (inspector) ----------------
app.toggleLock = function (region) {
  if (app.world?.frozen) return;
  A9.persist.checkpoint(app.state, "region lock");
  const locks = app.state.locks;
  locks[region] = !locks[region];
  app.notify("state", "selection");
  app.toast(
    locks[region]
      ? region + " locked — regeneration will leave it untouched."
      : region + " unlocked.",
  );
};
app.setRegionParam = function (region, parameter, value) {
  if (app.world?.frozen || app.state.locks[region]) return;
  A9.persist.checkpoint(app.state, parameter + " · " + region);
  app.state.params[region] = Object.assign({}, app.state.params[region] || {}, {
    [parameter]: value,
  });
  app.notify("state");
  app.rebuild(regionRealm(region) === "both" ? "all" : regionRealm(region));
};
app.select = (hit) => A9.ix.select(hit);

// ---------------- layers & files ----------------
app.setLayer = function (layer, isVisible) {
  app.state.layers[layer] = isVisible;
  app.viewChanged();
  app.notify("state");
};
const snapshotName = (extension) => app.definition.id + "-" + A9.render.view.realm + "." + extension;
app.canCaptureImage = () => window.__atlasReady === true;
function drawFrameForCapture() {
  if (!app.canCaptureImage()) {
    throw new Error("Wait for the atlas to finish drawing before capturing an image.");
  }
  // The build can finish before the next animation frame paints the last island sprites.
  A9.render.frame(performance.now());
}
app.exportPNG = () => {
  drawFrameForCapture();
  return downloadMapPNG(app.elements.canvas, app.elements.overlay, snapshotName("png"));
};
app.renderPreview = () => {
  drawFrameForCapture();
  return renderMapPNG(app.elements.canvas, app.elements.overlay);
};
app.canExportSVG = () => Boolean(app.kind.vectorCoastlines);
app.exportSVG = () => {
  if (!app.world || !app.canExportSVG()) {
    return;
  }
  drawFrameForCapture();
  const { canvas, overlay } = app.elements;
  const view = A9.render.view;
  const coastlines = app.kind.vectorCoastlines(app.world, view);
  const metadata =
    app.definition.name +
    " · seed " +
    app.state.seed +
    " · generated draft (proposed geography, not canon) · source of truth: " +
    A9.rules.SOURCE;
  return exportMapSVG(canvas, overlay, coastlines, view, metadata, snapshotName("svg"));
};
app.exportJSON = (options) => exportWorldFile(app.state, app.world, app.definition, options);
app.search = (query) => A9.ix.search(query);
app.goToSearchResult = (result) => A9.ix.goTo(result);
app.onSearchShortcut = (handler) => A9.on("focusSearch", handler);
app.hasFeature = (feature, view) => A9.worldHas(feature, view);
app.journeyPlaces = () => A9.ix.journeyPlaces();

// ---------------- journeys (medium view) ----------------
app.runJourney = function (fromId, toId) {
  const journeys = A9.ix.journey(fromId, toId);
  if (!journeys) {
    return;
  }
  const paths = [];
  journeys.forEach((journey) => {
    paths.push({ mode: journey.mode, pts: journey.pts, cross: journey.cross });
    if (journey.pts2) {
      paths.push({ mode: journey.mode, pts: journey.pts2 });
    }
  });
  A9.render.setJourney(paths);
  setStatus({ journey: journeys }, "journey");
};
app.clearJourney = function () {
  A9.render.setJourney(null);
  setStatus({ journey: null }, "journey");
};

export default app;
