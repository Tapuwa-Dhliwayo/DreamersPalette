import { createRoot } from "react-dom/client";
import "./atlas.css";
import "./shell.css";
import A9, {
  atlas,
  atlasPersistence,
  atlasState,
  expandWorld,
  openWorld,
  supportsWorldKind,
} from "./engine/index.js";
import App from "./App.jsx";

// One atlas per document. DreamersPalette owns the map, its access and its revisions.
export function mountAtlas(
  root,
  { definition, state, revision, save = null, backUrl, links = null, focusEntryId = 0, needsFirstSave = state === null, frozen = false, readOnlyLabel = "" },
) {
  if (atlas.definition) {
    throw new Error("Dispose of the open atlas before mounting another map in this document.");
  }
  if (
    !root ||
    !definition?.id ||
    !supportsWorldKind(definition.kind) ||
    !Number.isSafeInteger(revision) ||
    revision < 1 ||
    (!frozen && typeof save !== "function") ||
    (state !== null && state?.version !== atlasState.VERSION)
  ) {
    throw new Error("The saved map could not be opened.");
  }

  // a multi-realm definition lists its realms; its views are derived from them
  let world;
  try {
    world = expandWorld(structuredClone(definition));
  } catch (error) {
    throw new Error(`The saved map could not be opened. ${error.message}`, { cause: error });
  }
  if (!Array.isArray(world.views) || !world.views.length) {
    throw new Error("The saved map could not be opened.");
  }
  const initialState = state === null ? atlasState.defaultState(world) : structuredClone(state);
  const problems = atlasState.problems(initialState, world);
  if (problems.length) {
    throw new Error(`The saved map could not be opened. ${problems[0]}.`);
  }
  openWorld(world);
  // entry links and relationships belong to the host, not to the saved definition
  atlas.links = links;
  atlas.frozen = frozen;
  atlas.readOnlyLabel = readOnlyLabel;

  // Restoring a frozen world reopens it from the manifest, so each build leaves the views
  // uneditable again: the engine offers no brush on a view that is not editable.
  const stopFreezing = frozen
    ? A9.on("built", () => {
        A9.world.editableViews = [];
        if (A9.ix.tool !== "select") {
          A9.ix.setTool("select");
        }
        atlas.notify("tool");
      })
    : () => {};

  const snapshot = (mapState) => JSON.stringify(atlasPersistence.snapshotForStorage(mapState));
  let savedSnapshot = snapshot(initialState);
  let mustSave = !frozen && needsFirstSave;
  let currentRevision = revision;
  const stopInitialFocus = A9.on("built", () => {
    stopInitialFocus();
    if (!Number.isSafeInteger(focusEntryId) || focusEntryId < 1) {
      return;
    }
    const matches = A9.ix.index().filter(
      ({ key }) => Number(A9.rules.entities[key]?.entryId) === focusEntryId,
    );
    const name = links?.entries?.[focusEntryId];
    const match = matches.find((item) => A9.rules.entities[item.key]?.name === name) ?? matches[0];
    if (match) {
      atlas.goToSearchResult(match);
      savedSnapshot = snapshot(atlas.state);
    }
  });

  const warnAboutUnsavedEdits = (event) => {
    if (atlas.state && snapshot(atlas.state) !== savedSnapshot) {
      event.preventDefault();
      event.returnValue = true;
    }
  };
  window.addEventListener("beforeunload", warnAboutUnsavedEdits);

  const saveMap = async (mapState) => {
    const savedState = atlasPersistence.snapshotForStorage(mapState);
    const problems = atlasState.problems(savedState, world);
    if (problems.length) {
      throw new Error(`The map could not be saved. ${problems[0]}.`);
    }
    const submittedSnapshot = JSON.stringify(savedState);
    if (!mustSave && submittedSnapshot === savedSnapshot) {
      return false;
    }

    // the picture the author sees is saved with the state so the map can be read without the editor
    const preview = await atlas.renderPreview();
    // a kind that can describe what it drew sends that too, for apps that draw the map themselves
    const layout = A9.kind().layout?.() ?? null;
    const response = await save({ revision: currentRevision, state: savedState, preview, layout });
    if (response?.revision !== currentRevision + 1) {
      throw new Error("Could not confirm the save. Check the map revision before trying again.");
    }
    currentRevision = response.revision;
    savedSnapshot = submittedSnapshot;
    mustSave = false;
    return true;
  };

  const editor = createRoot(root);
  editor.render(<App backUrl={backUrl} initialState={initialState} onSave={frozen ? null : saveMap} />);
  let disposed = false;
  return () => {
    if (disposed) {
      return;
    }
    disposed = true;
    window.removeEventListener("beforeunload", warnAboutUnsavedEdits);
    stopInitialFocus();
    stopFreezing();
    editor.unmount();
    openWorld(null);
    atlas.links = null;
    atlas.frozen = false;
    atlas.readOnlyLabel = "";
  };
}
