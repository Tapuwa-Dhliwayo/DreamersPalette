import clsx from "clsx";
import {
  BookOpen,
  Brush,
  Circle,
  Dices,
  Lasso,
  Layers,
  Moon,
  Mountain,
  MousePointer2,
  Palette,
  RotateCcw,
  TrendingDown,
  Waves,
  Zap,
} from "lucide-react";
import { atlas } from "../../engine/index.js";
import { useAtlas } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";

const TOOLS = [
  { id: "select", label: "Select", icon: MousePointer2, key: "Esc" },
  { id: "paint", label: "Land", icon: Brush, key: "B" },
  { id: "erase", label: "Sea", icon: Waves, key: "E" },
  { id: "terrain", label: "Terrain", icon: Palette, key: "T" },
];
const RESHAPE_ICONS = { raise: Mountain, lower: TrendingDown, restore: RotateCcw };

function RailButton({ icon: Icon, label, shortcut, isActive, onClick, ...rest }) {
  return (
    <button
      className={clsx("rail-btn", isActive && "active")}
      aria-pressed={isActive}
      title={shortcut ? label + " (" + shortcut + ")" : label}
      onClick={onClick}
      {...rest}
    >
      <Icon size={18} strokeWidth={1.75} aria-hidden="true" />
      <span>{label}</span>
    </button>
  );
}

// Tools act on the map; panel buttons open one panel at a time beside the rail. Choosing
// an editing tool closes the open panel so the brush settings take its place.
export default function ToolRail({ openPanel, onTogglePanel, onClosePanel }) {
  const app = useAtlas("tool", "view");
  const world = useWorld();
  const canEdit = app.canEdit();
  const panels = [
    // established geography is not regenerated from here
    !atlas.frozen && { id: "generate", label: "Generate", icon: Dices },
    { id: "layers", label: "Layers", icon: Layers },
    (world.calendar || world.sky) && { id: "sky", label: "Sky", icon: Moon },
    world.events && world.events.length > 0 && { id: "events", label: "Events", icon: Zap },
    { id: "key", label: "Key", icon: BookOpen },
  ].filter(Boolean);

  return (
    <nav className="tool-rail map-ui" aria-label="Map tools">
      {world.editableViews.length > 0 && (
        <div className="rail-group" role="group" aria-label="Tool">
          {TOOLS.map((tool) => (
            <RailButton
              key={tool.id}
              icon={tool.icon}
              label={tool.label}
              shortcut={tool.key}
              data-tool={tool.id}
              isActive={app.editingTool.tool === tool.id}
              disabled={tool.id !== "select" && !canEdit}
              onClick={() => {
                if (tool.id !== "select") {
                  onClosePanel();
                }
                app.chooseTool(tool.id);
              }}
            />
          ))}
        </div>
      )}
      <div className="rail-group" role="group" aria-label="Panels">
        {panels.map((panel) => (
          <RailButton
            key={panel.id}
            icon={panel.icon}
            label={panel.label}
            data-panel={panel.id}
            isActive={openPanel === panel.id}
            onClick={() => onTogglePanel(panel.id)}
          />
        ))}
      </div>
    </nav>
  );
}

// The editing tool's settings, shown beside the rail: brush or area, the brush size, the
// terrain to paint, and clearing this view's edits.
export function BrushFlyout() {
  const app = useAtlas("tool", "state", "view");
  const { tool, shape: currentShape, brush, isEditing } = app.editingTool;
  if (!isEditing) {
    return null;
  }
  const isArea = currentShape === "area";
  const isTerrain = tool === "terrain";

  return (
    <div className="brush-flyout map-ui" role="group" aria-label="Brush">
      <div className="choice-buttons shape-choice" role="radiogroup" aria-label="Shape">
        {[
          ["brush", "Brush", Circle],
          ["area", "Area", Lasso],
        ].map(([shape, label, Icon]) => (
          <button
            key={shape}
            className={clsx("choice-btn", currentShape === shape && "active")}
            role="radio"
            aria-checked={currentShape === shape}
            data-shape={shape}
            title={shape === "area" ? "Outline a shape to fill (A)" : "Paint along a path (A)"}
            onClick={() => app.setBrushShape(shape)}
          >
            <Icon size={14} aria-hidden="true" />
            {label}
          </button>
        ))}
      </div>
      {!isArea && (
        <label className="flyout-range">
          <span>Size</span>
          <input
            type="range"
            id="brushSize"
            min="10"
            max="120"
            value={brush}
            onChange={(event) => app.setBrush(+event.target.value)}
          />
          <output id="brushOut">{brush}</output>
        </label>
      )}
      {isTerrain && <TerrainSwatches />}
      <button
        className="text-btn"
        id="clearEdits"
        onClick={() => app.clearEdits(isTerrain ? "terrain" : "land")}
      >
        {isTerrain ? "Clear painted terrain" : "Clear land and sea edits"}
      </button>
    </div>
  );
}

const capitalise = (text) => text.charAt(0).toUpperCase() + text.slice(1);

function TerrainSwatches() {
  const app = useAtlas("tool", "view");
  const palette = app.terrainPalette();
  const current = app.terrainEntry().id;

  return (
    <div className="terrain-swatches" role="radiogroup" aria-label="Terrain">
      {palette.map((entry) => {
        const Icon = RESHAPE_ICONS[entry.id];
        return (
          <button
            key={entry.id}
            className={clsx(
              "swatch-btn",
              current === entry.id && "active",
              Icon && "swatch-reshape",
            )}
            role="radio"
            aria-checked={current === entry.id}
            data-terrain={entry.id}
            title={capitalise(entry.biome || entry.label)}
            onClick={() => app.setTerrain(entry.id)}
          >
            <span
              className="swatch-chip"
              style={entry.colour ? { background: entry.colour } : undefined}
            >
              {Icon && <Icon size={13} strokeWidth={2} aria-hidden="true" />}
            </span>
            <span className="swatch-label">{entry.label}</span>
          </button>
        );
      })}
    </div>
  );
}
