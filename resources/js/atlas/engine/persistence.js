/* persistence — saved-state snapshots and undo/redo. The host owns storage.
 * The state is small and fully JSON-serialisable: seed + per-region counters,
 * locks, parameters, paint/erase strokes, anchor overrides, celestial config.
 * Everything visible is re-derived from it deterministically. */
(function (A9) {
  "use strict";

  const persistence = {};
  persistence.defaultState = (world) => A9.stateSchema.defaultState(world);

  persistence.snapshotForStorage = function (state) {
    return JSON.parse(JSON.stringify({ ...state, sim: { ...state.sim, manualTears: [] } }));
  };

  // ---------- undo / redo (snapshots of generative state) ----------
  const undoHistory = [],
    redoHistory = [];
  const snapshot = (state, includePreferences) =>
    JSON.stringify(
      includePreferences
        ? state
        : {
            seed: state.seed,
            gen: state.gen,
            params: state.params,
            locks: state.locks,
            placements: state.placements,
            edits: state.edits,
            anchorsOverride: state.anchorsOverride,
            celestial: state.celestial,
            sim: { shuffle: state.sim.shuffle, alternation: state.sim.alternation },
          },
    );
  persistence.checkpoint = function (state, label, includePreferences = false) {
    undoHistory.push({
      s: snapshot(state, includePreferences),
      label: label || "edit",
      includePreferences,
    });
    if (undoHistory.length > 60) {
      undoHistory.shift();
    }
    redoHistory.length = 0;
    A9.emit("history");
  };
  persistence.canUndo = () => undoHistory.length > 0;
  persistence.canRedo = () => redoHistory.length > 0;
  persistence.undoLabel = () =>
    undoHistory.length ? undoHistory[undoHistory.length - 1].label : "";
  function restoreSnapshot(state, entry) {
    const snapshotState = JSON.parse(entry.s);
    if (entry.includePreferences) {
      for (const key of Object.keys(state)) {
        delete state[key];
      }
      Object.assign(state, snapshotState);
      return;
    }
    Object.assign(state, snapshotState, { sim: Object.assign(state.sim, snapshotState.sim) });
  }
  persistence.undo = function (state) {
    if (!undoHistory.length) {
      return false;
    }
    const entry = undoHistory.pop();
    redoHistory.push({ ...entry, s: snapshot(state, entry.includePreferences) });
    restoreSnapshot(state, entry);
    A9.emit("history");
    return entry.label;
  };
  persistence.redo = function (state) {
    if (!redoHistory.length) {
      return false;
    }
    const entry = redoHistory.pop();
    undoHistory.push({ ...entry, s: snapshot(state, entry.includePreferences) });
    restoreSnapshot(state, entry);
    A9.emit("history");
    return entry.label;
  };

  persistence.clearHistory = function () {
    undoHistory.length = 0;
    redoHistory.length = 0;
  };

  A9.persist = persistence;
})((window.A9 = window.A9 || {}));
