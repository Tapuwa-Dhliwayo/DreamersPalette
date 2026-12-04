import clsx from "clsx";
import { ArrowLeftRight, ChevronLeft, ChevronRight, Pause, Play } from "lucide-react";
import { useAtlas, A9 } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";

export default function BottomStrip() {
  const world = useWorld();
  const app = useAtlas("view");
  const { realm, roll } = app.view;

  return (
    <div className="bottom-strip map-ui">
      {world.views.length > 1 && (
        <div className="view-switch" role="group" aria-label="View">
          {world.views.map((view, i) => (
            <button
              key={view.id}
              className={clsx("realm-btn", realm === view.id && "active")}
              data-tone={view.tone}
              aria-pressed={realm === view.id}
              title={view.label + " (" + (i + 1) + ")"}
              onClick={() => app.setRealm(view.id)}
            >
              {view.label}
            </button>
          ))}
        </div>
      )}
      {app.hasFeature("seamWrap", realm) && (
        <label
          className={clsx("seam-toggle", roll && "active")}
          title={world.features.seamWrap.label}
        >
          <input
            type="checkbox"
            id="rollToggle"
            checked={!!roll}
            onChange={(event) => app.setRoll(event.target.checked)}
          />
          <ArrowLeftRight size={15} aria-hidden="true" />
          <span>{world.features.seamWrap.label}</span>
        </label>
      )}
      {world.calendar && <TimeControl calendar={world.calendar} />}
      {!world.calendar && world.features.motion && <MotionControl />}
    </div>
  );
}

function TimeControl({ calendar }) {
  const app = useAtlas("sky", "sim", "view", "state");
  if (!app.state) {
    return null;
  }
  const celestial = app.state.celestial;
  const month = celestial.month;
  const shown = A9.realms.has(app.view.realm) ? app.view.realm : A9.realms.first();
  const step = (delta) =>
    app.setMonth(((month - 1 + delta + calendar.months) % calendar.months) + 1);
  const isPlaying = app.motion.playing;

  return (
    <div className="time-control" role="group" aria-label="Time">
      <button
        className="icon-btn play-btn"
        id="playBtn"
        aria-pressed={isPlaying}
        aria-label={isPlaying ? "Pause" : "Play"}
        title={(isPlaying ? "Pause" : "Play") + " (Space)"}
        onClick={app.togglePlay}
      >
        {isPlaying ? <Pause size={16} /> : <Play size={16} />}
      </button>
      <button className="icon-btn" aria-label="Previous month" onClick={() => step(-1)}>
        <ChevronLeft size={16} />
      </button>
      <div className="month-readout" id="realmStatus">
        <span>
          Month <b id="monthNum">{String(month).padStart(2, "0")}</b>
          <small> / {calendar.months}</small>
        </span>
        <span className="sun-markers" aria-label="Suns">
          {calendar.suns.map((sun) => {
            const state = celestial.suns[sun.id][month - 1];
            const place = state === A9.format.DORMANT ? "dormant" : state === shown ? "here" : "there";
            return (
              <i
                key={sun.id}
                className={"sun-dot sun-" + sun.character + " st-" + place}
                title={
                  sun.label +
                  (place === "here"
                    ? " in this sky"
                    : place === "there"
                      ? " in the other realm"
                      : " dormant")
                }
              />
            );
          })}
        </span>
      </div>
      <button className="icon-btn" aria-label="Next month" onClick={() => step(1)}>
        <ChevronRight size={16} />
      </button>
    </div>
  );
}

const SPEEDS = [1, 10, 100];

// Play, pause and speed for worlds that move without a calendar, such as orbits.
function MotionControl() {
  const app = useAtlas("sim");
  const isPlaying = app.motion.playing;

  return (
    <div className="time-control" role="group" aria-label="Motion">
      <button
        className="icon-btn play-btn"
        id="playBtn"
        aria-pressed={isPlaying}
        aria-label={isPlaying ? "Pause" : "Play"}
        title={(isPlaying ? "Pause" : "Play") + " (Space)"}
        onClick={app.togglePlay}
      >
        {isPlaying ? <Pause size={16} /> : <Play size={16} />}
      </button>
      <div className="speed-switch" role="group" aria-label="Speed">
        {SPEEDS.map((speed) => (
          <button
            key={speed}
            className={clsx("speed-btn", app.motion.speed === speed && "active")}
            aria-pressed={app.motion.speed === speed}
            onClick={() => app.setSpeed(speed)}
          >
            {speed}×
          </button>
        ))}
      </div>
    </div>
  );
}
