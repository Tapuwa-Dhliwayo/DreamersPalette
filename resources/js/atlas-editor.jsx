import { mountAtlas } from "./atlas/embedded.jsx";

// PHP loses the difference between an empty list and an empty object when it round-trips
// JSON, but the engine reads these sections as objects.
const OBJECT_SECTIONS = ["gen", "params", "locks", "anchorsOverride", "layers", "edits"];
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

function mountEditor() {
  const boot = JSON.parse(document.getElementById("atlas-boot").textContent);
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
    needsFirstSave: boot.needsFirstSave,
    save,
  });
}

try {
  mountEditor();
} catch (error) {
  showProblem(error.message || "The map could not be opened.");
}
