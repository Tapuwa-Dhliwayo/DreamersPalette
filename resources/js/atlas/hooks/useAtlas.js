import { useCallback, useSyncExternalStore } from "react";
import A9, { atlas } from "../engine/index.js";

// Re-renders the calling component when any of the given controller topics change, and
// returns the controller. Components read live engine state from it directly.
export function useAtlas(...topics) {
  const key = topics.join(",");
  const getSnapshot = useCallback(() => atlas.version(key.split(",")), [key]);
  useSyncExternalStore(atlas.subscribe, getSnapshot);
  return atlas;
}

export { A9 };
