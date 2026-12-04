import { installGridWorkers } from "./gridWorkers.js";

// Browser resources live for one editor session. Register cleanup before starting
// listeners and animation so a partially started session can still be disposed.
export function attachAtlasDocument({
  elements,
  definition,
  kind,
  renderer,
  interaction,
  simulation,
  generator,
  fitView,
  signal,
  cleanups,
}) {
  cleanups.push(
    installGridWorkers(generator, definition, gridWorkerCount()),
    () => generator.clearGridCache(),
    () => renderer.dispose(),
    () => interaction.dispose(),
    () => simulation.reset(),
    () => kind.reset?.(),
  );
  renderer.init(elements.canvas, elements.overlay);
  interaction.init(elements, signal);
  window.addEventListener("resize", fitView, { signal });
  fitView();
  cleanups.push(startAnimationLoop(signal, kind, renderer, simulation));
}

function gridWorkerCount() {
  const requested = new URLSearchParams(location.search).get("workers");
  return requested === null
    ? Math.min(8, Math.max(1, (navigator.hardwareConcurrency || 4) - 1))
    : Math.min(8, Math.max(0, Math.floor(+requested) || 0));
}

function startAnimationLoop(signal, kind, renderer, simulation) {
  let previousFrameTime = performance.now();
  let frameId = requestAnimationFrame(frame);
  function frame(now) {
    if (signal.aborted) {
      return;
    }
    const elapsedSeconds = Math.min(0.1, (now - previousFrameTime) / 1000);
    previousFrameTime = now;
    try {
      if (kind.tick) {
        kind.tick(elapsedSeconds);
      } else if (kind.simulates) {
        simulation.tick(elapsedSeconds * 6);
      }
      if (renderer.needsFrame()) {
        renderer.frame(now);
      }
    } catch (error) {
      console.error(error);
    }
    frameId = requestAnimationFrame(frame);
  }
  return () => globalThis.cancelAnimationFrame?.(frameId);
}
