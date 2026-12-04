import { useEffect } from "react";
import { useAtlas, A9 } from "./hooks/useAtlas.js";
import MapView from "./components/map/MapView.jsx";

export default function App({ backUrl, initialState, onSave }) {
  const app = useAtlas("view");
  const { realm } = app.view;
  const tone = A9.realms.has(realm) ? A9.realms.tone(realm) : "";
  const hasSeamInset = app.hasFeature("seamWrap", realm);

  // the stylesheet themes the page from the body element: the realm's tone, and whether the
  // seam inset sits above the inspector
  useEffect(() => {
    document.body.dataset.tone = tone;
    document.body.dataset.seam = hasSeamInset ? "yes" : "no";
    return () => {
      delete document.body.dataset.tone;
      delete document.body.dataset.seam;
    };
  }, [tone, hasSeamInset]);

  return (
    <main className="atlas">
      <MapView backUrl={backUrl} initialState={initialState} onSave={onSave} />
    </main>
  );
}
