import { mountAtlas } from "./atlas/embedded.jsx";
import A9 from "./atlas/engine/index.js";
import { loadFoundation } from "./atlas/foundationDelivery.js";

// PHP loses the difference between an empty list and an empty object when it round-trips
// JSON, but the engine reads these sections as objects.
const OBJECT_SECTIONS = ["gen", "params", "locks", "placements", "anchorsOverride", "layers", "edits"];
const OBJECT_OF_OBJECTS = ["gen", "params", "anchorsOverride"];

const asObject = (value) => (Array.isArray(value) && value.length === 0 ? {} : value);

function restoreObjectShapes(state) {
  if (state === null) {
    return null;
  }
  const restored = { ...state };
  for (const section of OBJECT_SECTIONS) {
    if (section in restored) {
      restored[section] = asObject(restored[section]);
    }
  }
  for (const section of OBJECT_OF_OBJECTS) {
    const entries = restored[section];
    if (entries && !Array.isArray(entries)) {
      restored[section] = Object.fromEntries(
        Object.entries(entries).map(([id, value]) => [id, asObject(value)]),
      );
    }
  }
  return restored;
}

function restoreDefinitionShapes(definition) {
  return { ...definition, features: asObject(definition.features) };
}

function showProblem(message) {
  const status = document.getElementById("atlas-status");
  status.textContent = message;
  status.hidden = false;
}

async function failureMessage(response) {
  const body = await response.json().catch(() => null);
  const validation = body?.errors && Object.values(body.errors).flat()[0];
  if (response.status === 419) {
    return "Your session expired. Export the draft as JSON, then sign in again.";
  }
  return validation || body?.message || "The map could not be saved.";
}

// A revision with frozen geometry opens from its verified bytes and cannot be edited yet:
// an edit saved through the old path would replace what the author established.
async function mountFrozen(boot) {
  const { manifest, get } = await loadFoundation(boot.foundation);
  const detach = A9.foundation.attach(manifest, { get });
  try {
    mountAtlas(document.getElementById("atlas-root"), {
      definition: manifest.definition,
      state: restoreObjectShapes(manifest.state),
      revision: boot.revision,
      backUrl: boot.backUrl,
      links: boot.links,
      focusEntryId: Number(new URLSearchParams(window.location.search).get("entry")),
      frozen: true,
      readOnlyLabel: boot.viewing ? `Revision ${boot.viewing} · read only` : "Established map · read only",
    });
  } catch (error) {
    detach();
    throw error;
  }
}

function mountEditor() {
  const boot = JSON.parse(document.getElementById("atlas-boot").textContent);
  if (boot.foundation) {
    document.title = `${boot.title} · Atlas`;
    return mountFrozen(boot);
  }
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  document.title = `${boot.title} · Atlas`;

  const save = async ({ revision, state, preview, layout }) => {
    const body = new FormData();
    body.set("revision", String(revision));
    body.set("state", JSON.stringify(state));
    body.set("preview", preview, "preview.png");
    if (layout) {
      body.set("layout", JSON.stringify(layout));
    }
    const response = await fetch(boot.saveUrl, {
      method: "POST",
      body,
      credentials: "same-origin",
      headers: { "X-CSRF-TOKEN": csrf, Accept: "application/json" },
    });
    if (!response.ok) {
      throw new Error(await failureMessage(response));
    }
    return { revision: (await response.json()).revision };
  };

  mountAtlas(document.getElementById("atlas-root"), {
    definition: restoreDefinitionShapes(boot.definition),
    state: restoreObjectShapes(boot.state),
    revision: boot.revision,
    backUrl: boot.backUrl,
    links: boot.links,
    focusEntryId: Number(new URLSearchParams(window.location.search).get("entry")),
    needsFirstSave: !boot.past && boot.needsFirstSave,
    frozen: boot.past,
    readOnlyLabel: boot.past ? "Historical study · read only" : "",
    save: boot.past ? null : save,
  });
}

Promise.resolve()
  .then(() => document.getElementById("atlas-boot") && mountEditor())
  .catch((error) => showProblem(error.message || "The map could not be opened."));
