/* The atlas engine: generation, simulation, rendering, persistence and map interaction.
 * The modules attach themselves to the shared window.A9 namespace, so import order is
 * the dependency order. Nothing here depends on React. */
import "./core.js";
import "./worldFormat.js";
import "./worldRules.js";
import "./canonicalAnchors.js";
import "./world.js";
import "./generator.js";
import "./generator.climate.js";
import "./generator.landmass.js";
import "./generator.islands.js";
import "./generator.grid.js";
import "./geography.js";
import "./generator.world.js";
import "./generator.planet.js";
import "./generator.system.js";
import "./generator.city.js";
import "./simulation.js";
import "./renderer.raster.js";
import "./foundation.js";
import "./foundation.changes.js";
import "./labels.js";
import "./labels.world.js";
import "./renderer.js";
import "./validator.js";
import "./stateSchema.js";
import "./persistence.js";
import "./interaction.js";
import "./kind.multiRealm.js";
import "./kind.planet.js";
import "./kind.system.js";
import "./kind.city.js";
import "./app.js";
import { Delaunay } from "d3-delaunay";

// city wards are Voronoi cells; generator.city.js uses this at build time
window.A9.Delaunay = Delaunay;

export const atlas = window.A9.app;
export const atlasState = window.A9.stateSchema;
export const atlasPersistence = window.A9.persist;
export const openWorld = window.A9.openWorld;
export const expandWorld = window.A9.format.expand;
export const supportsWorldKind = (kind) => Object.hasOwn(window.A9.kinds, kind);
export default window.A9;
