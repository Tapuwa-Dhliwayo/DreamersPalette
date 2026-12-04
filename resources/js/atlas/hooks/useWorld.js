import { atlas } from "../engine/index.js";

// The open world's definition: which views, features, calendar, events and layers it has.
// The interface shows only what the definition declares. A world is opened once, before
// the interface renders (see src/main.jsx); switching worlds reloads the page.
export function useWorld() {
  return atlas.definition;
}
