import { useCallback, useEffect, useRef, useState } from "react";
import clsx from "clsx";
import { Maximize2, Minus, Plus } from "lucide-react";
import { useAtlas, A9 } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";
import TopBar from "../shell/TopBar.jsx";
import ToolRail, { BrushFlyout } from "../shell/ToolRail.jsx";
import ToolPanel from "../shell/ToolPanel.jsx";
import BottomStrip from "../shell/BottomStrip.jsx";
import GeneratePanel from "../panels/GeneratePanel.jsx";
import LayersPanel from "../panels/LayersPanel.jsx";
import SkyPanel from "../panels/SkyPanel.jsx";
import OrbitalSkyPanel from "../panels/OrbitalSkyPanel.jsx";
import EventsPanel from "../panels/EventsPanel.jsx";
import KeyPanel from "../panels/KeyPanel.jsx";
import Inspector from "./Inspector.jsx";
import JourneyPanel from "./JourneyPanel.jsx";

const PANELS = {
  generate: ["Generate", GeneratePanel],
  layers: ["Layers", LayersPanel],
  sky: ["Sky", SkyPanel],
  events: ["Events", EventsPanel],
  key: ["Key", KeyPanel],
};

// The map canvas and SVG overlay belong to the engine's renderer: React creates them once
// and never renders children into them. Everything else floats over the map.
export default function MapView({ backUrl, initialState, onSave }) {
  const app = useAtlas("state");
  const world = useWorld();
  const containerRef = useRef(null);
  const canvasRef = useRef(null);
  const overlayRef = useRef(null);
  const tooltipRef = useRef(null);
  const brushRef = useRef(null);
  const [openPanel, setOpenPanel] = useState(null);
  const togglePanel = useCallback(
    (id) => setOpenPanel((current) => (current === id ? null : id)),
    [],
  );
  const closePanel = useCallback(() => setOpenPanel(null), []);

  useEffect(
    () =>
      app.mount(
        {
          container: containerRef.current,
          canvas: canvasRef.current,
          overlay: overlayRef.current,
          tooltip: tooltipRef.current,
          brush: brushRef.current,
        },
        initialState,
      ),
    [app, initialState],
  );

  const panel = openPanel && app.state && PANELS[openPanel];
  const PanelContent = panel && (openPanel === "sky" && world.sky ? OrbitalSkyPanel : panel[1]);

  return (
    <div className="map-wrap" id="mapWrap" ref={containerRef}>
      <canvas id="map" aria-label={world.name + " map"} ref={canvasRef}></canvas>
      <svg
        id="overlay"
        aria-hidden="false"
        role="img"
        aria-label="Map labels, routes and markers"
        ref={overlayRef}
      ></svg>
      <div className="brush" id="brush" aria-hidden="true" ref={brushRef}></div>
      <div className="tooltip" id="tooltip" role="status" aria-live="polite" ref={tooltipRef}></div>
      <TopBar backUrl={backUrl} onSave={onSave} />
      {app.state && (
        <>
          <ToolRail openPanel={openPanel} onTogglePanel={togglePanel} onClosePanel={closePanel} />
          {/* the open panel, with the brush settings below it while painting or erasing */}
          <div className="side-stack">
            {panel && (
              <ToolPanel id={openPanel} title={panel[0]} onClose={closePanel}>
                <PanelContent />
              </ToolPanel>
            )}
            <BrushFlyout />
          </div>
          <BottomStrip />
        </>
      )}
      <Cartouche />
      <SeamInset />
      <ZoomControls />
      <Inspector />
      <JourneyPanel />
      <LoadingOverlay />
      <Toast />
    </div>
  );
}

function Cartouche() {
  const { realm } = useAtlas("view").view;
  const world = useWorld();
  const view = world.views.find((candidate) => candidate.id === realm) || world.views[0];
  const title = view.title || view.label;
  const subtitle = view.subtitle;

  return (
    <div className="cartouche map-ui" title={subtitle}>
      <svg className="rose" viewBox="-30 -30 60 60" width="34" height="34" aria-hidden="true">
        <circle r="20" className="rose-ring" />
        <path d="M0 -27 L4 0 L0 27 L-4 0Z" className="rose-ns" />
        <path d="M-27 0 L0 -4 L27 0 L0 4Z" className="rose-ew" />
        <path d="M0 -27 L4 0 L-4 0Z" className="rose-n" />
        <text y="-21" textAnchor="middle" className="rose-t">
          N
        </text>
      </svg>
      <div className="cart-title" id="cartTitle">
        {title}
      </div>
    </div>
  );
}

function SeamInset() {
  const app = useAtlas("world", "view");
  const world = useWorld();
  const canvasRef = useRef(null);
  const isShown = app.hasFeature("seamWrap", app.view.realm);
  const seam = app.seamContinent();
  const seamName = seam ? (A9.rules.entities[seam.id] || { name: seam.id }).name : "";

  // redraw whenever the world or the view changes (this component re-renders only then)
  useEffect(() => {
    if (isShown) {
      app.drawInset(canvasRef.current);
    }
  });

  return (
    <button
      className="inset map-ui"
      id="seamInset"
      hidden={!isShown}
      title={world.features.seamWrap ? world.features.seamWrap.label : undefined}
      onClick={app.toggleRoll}
    >
      <canvas id="insetCanvas" width="250" height="104" ref={canvasRef}></canvas>
      <span className="inset-cap">{seamName} · both map edges</span>
    </button>
  );
}

function ZoomControls() {
  const app = useAtlas("status");

  return (
    <div className="zoom map-ui" role="group" aria-label="Zoom">
      <span className="detail-info" id="detailInfo">
        {app.status.detailInfo}
      </span>
      <span className="zoom-level" id="zoomLevel">
        {app.status.zoomLevel}
      </span>
      <div className="zoom-buttons">
        <button
          className="icon-btn"
          id="zoomIn"
          aria-label="Zoom in"
          title="Zoom in (+)"
          onClick={() => app.zoomBy(1.5)}
        >
          <Plus size={16} />
        </button>
        <button
          className="icon-btn"
          id="zoomOut"
          aria-label="Zoom out"
          title="Zoom out (−)"
          onClick={() => app.zoomBy(1 / 1.5)}
        >
          <Minus size={16} />
        </button>
        <button
          className="icon-btn"
          id="zoomFit"
          aria-label="Fit current view"
          title="Fit current view (0)"
          onClick={app.zoomFit}
        >
          <Maximize2 size={15} />
        </button>
      </div>
    </div>
  );
}

function LoadingOverlay() {
  const app = useAtlas("progress");
  const { loading, loadingText, loadingProgress } = app.status;

  return (
    <div className="loading" id="loading" hidden={!loading}>
      <div className="loading-box">
        <div className="loading-orb"></div>
        <div id="loadingText">{loadingText}</div>
        <div className="bar">
          <i id="loadingBar" style={{ width: Math.round(loadingProgress * 100) + "%" }}></i>
        </div>
      </div>
    </div>
  );
}

function Toast() {
  const app = useAtlas("status");

  return (
    <div
      className={clsx("toast", app.status.toastVisible && "show")}
      id="toast"
      role="status"
      aria-live="polite"
    >
      {app.status.toast}
    </div>
  );
}
