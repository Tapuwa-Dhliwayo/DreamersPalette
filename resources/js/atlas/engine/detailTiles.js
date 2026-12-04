// The overview remains available while the current viewport refines in the background.
export function createDetailTiles({ renderer, raster, gridResolution, width, height, report }) {
  let timer;
  let request = 0;
  function cancel() {
    clearTimeout(timer);
    request++;
  }
  function schedule(world) {
    cancel();
    const current = request;
    const isStale = () => current !== request;
    timer = setTimeout(() => {
      refineVisibleTile(world, isStale).catch((error) => {
        if (!isStale()) {
          console.error(error);
          report("Coastline detail unavailable.");
        }
      });
    }, 300);
  }

  async function refineVisibleTile(world, isStale) {
    const view = renderer.view;
    if (!world) {
      return;
    }
    const realm = view.realm;
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    const magnification = (view.s * dpr) / gridResolution;
    if (!(world[realm] && world[realm].grid) || view.roll || magnification < 2.2) {
      renderer.tiles = {};
      report("");
      renderer.requestFrame();
      return;
    }
    const visibleRect = renderer.visibleRect();
    const marginX = (visibleRect[2] - visibleRect[0]) * 0.06,
      marginY = (visibleRect[3] - visibleRect[1]) * 0.06;
    const tileRect = [
      visibleRect[0] - marginX,
      visibleRect[1] - marginY,
      visibleRect[2] + marginX,
      visibleRect[3] + marginY,
    ];
    let resolution = Math.min(view.s * dpr, 3);
    const area =
      (Math.min(width, tileRect[2]) - Math.max(0, tileRect[0])) *
      (Math.min(height, tileRect[3]) - Math.max(0, tileRect[1]));
    if (area <= 0) {
      return;
    }
    const maxPixels = 0.6e6;
    if (area * resolution * resolution > maxPixels) {
      resolution = Math.sqrt(maxPixels / area);
    }
    const currentTile = renderer.tiles[realm];
    if (
      currentTile &&
      currentTile.res >= resolution * 0.95 &&
      currentTile.rect[0] <= Math.max(0, tileRect[0]) &&
      currentTile.rect[1] <= Math.max(0, tileRect[1]) &&
      currentTile.rect[2] >= Math.min(width, tileRect[2]) &&
      currentTile.rect[3] >= Math.min(height, tileRect[3])
    ) {
      return;
    }
    report("refining coastline detail…");
    const startedAt = performance.now();
    // progressive: a quick half-resolution pass, then the full pass
    if (resolution > gridResolution * 2.4) {
      const previewTile = await raster.renderTile(world, realm, tileRect, resolution / 2, isStale);
      if (!previewTile || isStale()) {
        return;
      }
      renderer.tiles[realm] = previewTile;
      renderer.requestFrame();
    }
    const tile = await raster.renderTile(world, realm, tileRect, resolution, isStale);
    if (!tile || isStale()) {
      return;
    }
    renderer.tiles[realm] = tile;
    renderer.requestFrame();
    report(
      "detail ×" +
        (resolution / gridResolution).toFixed(1) +
        " (" +
        ((performance.now() - startedAt) / 1000).toFixed(1) +
        " s)",
    );
  }

  return { schedule, cancel };
}
