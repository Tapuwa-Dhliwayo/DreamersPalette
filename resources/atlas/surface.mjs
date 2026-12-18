// Use exactly the editor's surface evaluator, including coast edits and region seeds.
import { readFileSync } from "node:fs";
globalThis.window = globalThis;
for (const module of [
  "core", "worldFormat", "worldRules", "canonicalAnchors", "world", "generator",
  "generator.climate", "generator.landmass", "generator.islands", "generator.grid",
  "geography", "generator.world", "simulation", "stateSchema", "kind.multiRealm",
]) await import("../js/atlas/engine/" + module + ".js");

const { atlas_definition: definition, atlas_state: state } = JSON.parse(readFileSync(0, "utf8"));
A9.openWorld(definition);
if (state) {
  for (const key of ["gen", "params", "locks", "anchorsOverride", "layers", "edits"]) {
    if (Array.isArray(state[key])) state[key] = {};
  }
  for (const section of [state.gen, state.params, state.anchorsOverride]) {
    for (const [id, entry] of Object.entries(section || {})) if (Array.isArray(entry)) section[id] = {};
  }
}
const current = state ? A9.stateSchema.normalise(state) : A9.stateSchema.defaultState();
const { grid } = await A9.gen.buildRealm(current, "surface");
const mask = Buffer.alloc(Math.ceil(grid.F.length / 8));
for (let i = 0; i < grid.F.length; i++) if (grid.F[i] > 0) mask[i >> 3] |= 1 << (i & 7);
process.stdout.write(mask);
