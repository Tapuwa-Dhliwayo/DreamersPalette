/* gridWorker — evaluates one band of a realm grid off the main thread.
 * It rebuilds the realm's landmasses from the same saved state the main thread uses, so
 * its rows equal the rows generator.computeGrid would produce there. */
import "./workerScope.js";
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

const A9 = self.A9;
A9.yieldFrame = () => Promise.resolve(); // no interface to keep responsive here

// landmasses for the realms of the current build, so each band does not rebuild them
let cachedBuildId = null;
const realmContexts = {};
function realmContext(buildId, world, state, realm) {
  if (buildId !== cachedBuildId) {
    cachedBuildId = buildId;
    A9.openWorld(world);
    Object.keys(realmContexts).forEach((realm) => delete realmContexts[realm]);
  }
  if (!realmContexts[realm]) {
    const landmasses = A9.gen.landmassesFor(state, realm);
    realmContexts[realm] = A9.gen.realmCtx(state, realm, landmasses);
  }
  return realmContexts[realm];
}

self.onmessage = async ({ data }) => {
  const { taskId, buildId, world, state, realm, size, rows } = data;
  try {
    const ctx = realmContext(buildId, world, state, realm);
    const band = await A9.gen.computeGrid(ctx, 0, 0, size.px, size.w, size.h, size.oct, { rows });
    self.postMessage({ taskId, F: band.F, H: band.H, id: band.id, bio: band.bio }, [
      band.F.buffer,
      band.H.buffer,
      band.id.buffer,
      band.bio.buffer,
    ]);
  } catch (e) {
    self.postMessage({ taskId, error: e.message || String(e) });
  }
};
