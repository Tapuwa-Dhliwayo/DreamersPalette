/* gridWorkers — a pool of workers that evaluates realm grids in parallel bands of rows.
 * Installed as generator.gridComputer; bands join into the grid computeGrid would return
 * on the main thread. Each build's tasks share a build id so workers reuse landmasses. */
const BAND_ROWS = 40;

export function installGridWorkers(generator, definition, workerCount) {
  if (typeof Worker === "undefined" || workerCount < 1) {
    return () => {};
  }
  const workers = [];
  const idleWorkers = [];
  const queue = [];
  const tasks = new Map();
  let stopped = false;
  let nextTaskId = 0,
    nextBuildId = 0;

  const stop = (error) => {
    stopped = true;
    if (generator.gridComputer === computeGrid) {
      generator.gridComputer = null;
    }
    for (const worker of workers) {
      worker.terminate();
    }
    for (const task of tasks.values()) {
      task.reject(error);
    }
    workers.length = 0;
    idleWorkers.length = 0;
    queue.length = 0;
    tasks.clear();
  };

  const startNext = () => {
    while (idleWorkers.length && queue.length) {
      const worker = idleWorkers.pop();
      const task = queue.shift();
      if (task.cancelled?.()) {
        tasks.delete(task.message.taskId);
        task.reject(new Error("The atlas superseded this grid build."));
        idleWorkers.push(worker);
        continue;
      }
      try {
        worker.postMessage(task.message);
      } catch (error) {
        stop(error);
      }
    }
  };

  const runBand = (message, cancelled) =>
    new Promise((resolve, reject) => {
      if (stopped) {
        reject(new Error("Grid workers are unavailable."));
        return;
      }
      const taskId = nextTaskId++;
      const task = { message: Object.assign({ taskId }, message), resolve, reject, cancelled };
      tasks.set(taskId, task);
      queue.push(task);
      startNext();
    });

  async function computeGrid(state, realm, size, onProgress, cancelled) {
    const buildId = nextBuildId++;
    // a plain copy: the live state object is not structured-clone safe to share
    const savedState = JSON.parse(JSON.stringify(state));
    const n = size.w * size.h;
    const grid = {
      x0: 0,
      y0: 0,
      px: size.px,
      w: size.w,
      h: size.h,
      F: new Float32Array(n),
      H: new Float32Array(n),
      id: new Uint16Array(n),
      bio: new Uint8Array(n),
    };
    let rowsDone = 0;
    const bands = [];
    for (let first = 0; first < size.h; first += BAND_ROWS) {
      const rows = [first, Math.min(size.h, first + BAND_ROWS)];
      bands.push(
        runBand(
          { buildId, world: definition, state: savedState, realm, size, rows },
          cancelled,
        ).then((band) => {
          const offset = rows[0] * size.w;
          grid.F.set(band.F, offset);
          grid.H.set(band.H, offset);
          grid.id.set(band.id, offset);
          grid.bio.set(band.bio, offset);
          rowsDone += rows[1] - rows[0];
          onProgress(rowsDone / size.h);
        }),
      );
    }
    await Promise.all(bands);
    return grid;
  }

  try {
    for (let index = 0; index < workerCount; index++) {
      const worker = new Worker(new URL("./gridWorker.js", import.meta.url), { type: "module" });
      worker.onmessage = ({ data }) => {
        const task = tasks.get(data.taskId);
        if (!task) {
          return;
        }
        tasks.delete(data.taskId);
        idleWorkers.push(worker);
        if (data.error) {
          task.reject(new Error(data.error));
        } else {
          task.resolve(data);
        }
        startNext();
      };
      const handleFailure = (event) => {
        event.preventDefault();
        stop(new Error(event.message || "Grid worker failed."));
      };
      worker.onerror = handleFailure;
      worker.onmessageerror = handleFailure;
      workers.push(worker);
      idleWorkers.push(worker);
    }
    generator.gridComputer = computeGrid;
  } catch (error) {
    stop(error);
    console.warn("Grid workers could not start; evaluating on the main thread.", error);
  }

  return () => stop(new Error("The atlas closed its grid workers."));
}
