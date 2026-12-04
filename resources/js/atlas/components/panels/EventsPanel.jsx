import { Shuffle, Sparkles, Zap } from "lucide-react";
import { useAtlas } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";

const ICONS = { sparkles: Sparkles, zap: Zap, shuffle: Shuffle };

export default function EventsPanel() {
  const app = useAtlas("sim", "state");
  const world = useWorld();
  // what each kind of event in the world's definition does when pressed
  const actions = {
    aurora: app.phasingAurora,
    tear: app.nexusTear,
    alternate: app.shiftAlternating,
  };

  return (
    <>
      <div className="action-list">
        {world.events.map((event) => {
          const Icon = ICONS[event.icon] || Zap;
          return (
            <button
              key={event.id}
              className="action"
              id={event.id + "Btn"}
              onClick={actions[event.action]}
            >
              <Icon size={16} /> {event.label}
            </button>
          );
        })}
      </div>
      <h3 className="panel-h">While playing</h3>
      <label className="flyout-range">
        <span>Speed</span>
        <input
          type="range"
          id="speed"
          min="0.2"
          max="6"
          step="0.1"
          value={app.motion.speed}
          onChange={(event) => app.setSpeed(+event.target.value)}
        />
        <output id="speedOut">{app.motion.speed.toFixed(1)}×</output>
      </label>
      {world.calendar && (
        <>
          <label className="toggle-row">
            <span>Months advance</span>
            <input
              type="checkbox"
              className="toggle"
              id="advMonths"
              checked={!!app.state.sim.advanceMonths}
              onChange={(event) => app.setSimFlag("advanceMonths", event.target.checked)}
            />
          </label>
          <label className="toggle-row">
            <span>Moons phase by themselves</span>
            <input
              type="checkbox"
              className="toggle"
              id="autoMoons"
              checked={!!app.state.sim.autoMoons}
              onChange={(event) => app.setSimFlag("autoMoons", event.target.checked)}
            />
          </label>
        </>
      )}
    </>
  );
}
