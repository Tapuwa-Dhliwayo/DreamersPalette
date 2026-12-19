import { useCallback, useRef, useState } from "react";
import clsx from "clsx";
import {
  Check,
  Download,
  FileJson,
  ArrowLeft,
  Image,
  Redo2,
  Save,
  TriangleAlert,
  Undo2,
} from "lucide-react";
import { atlas } from "../../engine/index.js";
import { useAtlas } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";
import { useDismiss } from "../../hooks/useDismiss.js";
import Search from "../map/Search.jsx";

export default function TopBar({ backUrl, onSave }) {
  const world = useWorld();
  const app = useAtlas("status", "history");
  const { canUndo, canRedo, undoLabel } = app.history;

  return (
    <header className="top-bar map-ui">
      <div className="top-lead">
        {backUrl && (
          <a className="chip-btn back-link" href={backUrl} aria-label="Back to maps">
            <ArrowLeft size={15} />
            <span>Back to maps</span>
          </a>
        )}
        <div className="world-title">
          <div className="world-title-text">
            <h1>{world.name}</h1>
            <span id="buildInfo">{app.status.buildInfo}</span>
          </div>
        </div>
      </div>
      <Search />
      <div className="top-actions">
        <div className="icon-pair" role="group" aria-label="History">
          <button
            className="icon-btn"
            id="undoBtn"
            disabled={!canUndo}
            aria-label="Undo"
            title={canUndo ? "Undo " + undoLabel + " (Ctrl+Z)" : "Nothing to undo"}
            onClick={() => app.undo(false)}
          >
            <Undo2 size={17} />
          </button>
          <button
            className="icon-btn"
            id="redoBtn"
            disabled={!canRedo}
            aria-label="Redo"
            title="Redo (Ctrl+Shift+Z)"
            onClick={() => app.undo(true)}
          >
            <Redo2 size={17} />
          </button>
        </div>
        {world.features.canonChecks && <CanonStatus />}
        {onSave ? (
          <SaveMap onSave={onSave} />
        ) : (
          <span className="chip-btn read-only-chip" title="Add new places from the Atlas page. Nothing already on this map moves.">
            {atlas.readOnlyLabel || "Read only"}
          </span>
        )}
        <ExportMenu />
      </div>
    </header>
  );
}

function SaveMap({ onSave }) {
  const app = useAtlas("progress");
  const [isSaving, setIsSaving] = useState(false);
  const buttonRef = useRef(null);

  const save = async () => {
    setIsSaving(true);
    try {
      const didSave = await onSave(app.state);
      if (buttonRef.current) {
        app.toast(didSave ? "Map saved." : "No changes to save.");
      }
    } catch (error) {
      if (buttonRef.current) {
        app.toast(error.message || "Map could not be saved.");
      }
    } finally {
      if (buttonRef.current) {
        setIsSaving(false);
      }
    }
  };

  return (
    <button
      ref={buttonRef}
      type="button"
      className="chip-btn"
      aria-label="Save map"
      title="Save map"
      disabled={isSaving || !app.canCaptureImage()}
      onClick={save}
    >
      <Save size={15} />
      <span>{isSaving ? "Saving…" : "Save"}</span>
    </button>
  );
}

function CanonStatus() {
  const app = useAtlas("world");
  const [isOpen, setIsOpen] = useState(false);
  const ref = useRef(null);
  const close = useCallback(() => setIsOpen(false), []);
  useDismiss(ref, isOpen, close);
  const checks = app.checks;
  const passed = checks.filter((check) => check.ok).length;
  const isAllPassing = checks.length > 0 && passed === checks.length;

  return (
    <div className="menu-anchor" ref={ref}>
      <button
        className={clsx("chip-btn", isAllPassing ? "chip-ok" : "chip-warn")}
        id="checkSummary"
        aria-expanded={isOpen}
        title="Canon checks"
        onClick={() => setIsOpen(!isOpen)}
      >
        {isAllPassing ? <Check size={15} /> : <TriangleAlert size={15} />}
        <span>
          {passed}/{checks.length} canon
        </span>
      </button>
      {isOpen && (
        <div className="menu canon-menu" role="dialog" aria-label="Canon checks">
          <ul className="checks" id="checks">
            {checks.map((check) => (
              <li key={check.id || check.label} className={check.ok ? "ok" : "bad"}>
                <span className="ic">{check.ok ? "✓" : "⚠"}</span>
                <div>
                  <b>{check.label}</b> <em>{check.rule}</em>
                  <small>{check.detail}</small>
                </div>
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
}

function ExportMenu() {
  const app = useAtlas("world", "progress");
  const [isOpen, setIsOpen] = useState(false);
  const ref = useRef(null);
  const close = useCallback(() => setIsOpen(false), []);
  useDismiss(ref, isOpen, close);
  const run = (action) => () => {
    setIsOpen(false);
    action();
  };
  return (
    <div className="menu-anchor" ref={ref}>
      <button
        className="chip-btn"
        id="exportBtn"
        aria-expanded={isOpen}
        aria-haspopup="menu"
        onClick={() => setIsOpen(!isOpen)}
      >
        <Download size={15} />
        <span>Export</span>
      </button>
      <div className="menu export-menu" role="menu" hidden={!isOpen}>
        <button role="menuitem" id="exPNG" onClick={run(app.exportPNG)} disabled={!app.canCaptureImage()}>
          <Image size={15} /> Image (PNG)
        </button>
        {app.canExportSVG() && (
          <button role="menuitem" id="exSVG" onClick={run(app.exportSVG)} disabled={!app.canCaptureImage()}>
            <Image size={15} /> Vector image (SVG)
          </button>
        )}
        <button
          role="menuitem"
          id="exJSON"
          onClick={run(() => app.exportJSON({ includeDefinition: true }))}
          disabled={!app.world}
        >
          <FileJson size={15} /> World file (JSON)
        </button>
      </div>
    </div>
  );
}
