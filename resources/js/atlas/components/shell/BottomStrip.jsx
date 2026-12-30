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
      {world.rules?.past?.length > 0 && <HistoricalView rules={world.rules} />}
      {world.rules?.topology && <ProjectionSwitch current={A9.realms.get(realm)} world={world} />}
      {!world.rules?.topology && world.views.length > 1 && (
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

function HistoricalView({ rules }) {
  const period = rules.past[rules.period];
  function visit(event) {
    const url = new URL(window.location.href);
    url.searchParams.delete("entry");
    url.searchParams.delete("revision");
    if (event.target.value === "") url.searchParams.delete("past");
    else url.searchParams.set("past", event.target.value);
    window.location.assign(url);
  }
  return (
    <div className="view-switch projection-switch">
      <label title={period ? period.quote : "View one past account at a time"}>
        Time
        <select aria-label="Geographical time" value={rules.period ?? ""} onChange={visit}>
          <option value="">Present</option>
          {rules.past.map(({ name, record }, index) => (
            <option key={index} value={index}>Past · {name} ({record})</option>
          ))}
        </select>
      </label>
    </div>
  );
}

function ProjectionSwitch({ current, world }) {
  const app = useAtlas("state");
  if (world.realms.length < 2) return null;
  const spaces = new Map();
  for (const realm of world.realms) {
    if (!spaces.has(realm.space)) spaces.set(realm.space, realm);
  }
  const layers = world.realms.filter(realm => realm.space === current.space);
  const passages = [];
  for (const link of world.rules.topology.links || []) {
    if (link.from !== current.space && link.to !== current.space) continue;
    const destination = spaces.get(link.from === current.space ? link.to : link.from);
    if (destination && destination.space !== current.space) {
      passages.push({ name: link.name, destination });
    }
  }
  function visit(space) {
    const matching = world.realms.find(realm => realm.space === space && realm.layer === current.layer);
    app.setRealm((matching || spaces.get(space)).id);
  }

  return (
    <div className="view-switch projection-switch" role="group" aria-label="Map view">
      {spaces.size > 1 && (
        <label>
          Space
          <select value={current.space} onChange={event => visit(event.target.value)}>
            {Array.from(spaces, ([space, realm]) => (
              <option key={space} value={space}>{realm.spaceName}</option>
            ))}
          </select>
        </label>
      )}
      {layers.length > 1 ? (
        <label>
          Layer
          <select value={current.id} onChange={event => app.setRealm(event.target.value)}>
            {layers.map(realm => (
              <option key={realm.id} value={realm.id}>{realm.layer}</option>
            ))}
          </select>
        </label>
      ) : (
        <span className="current-layer">Layer<strong>{current.layer}</strong></span>
      )}
      {current.layer === "Surface" && layers.some(layer => layer.layer === "Sky") && "projection" in app.state.layers && (
        <button type="button" aria-pressed={app.state.layers.projection}
          className={clsx("realm-btn sky-projection", app.state.layers.projection && "active")}
          title="Show the sky in projection above this surface"
          onClick={() => app.setLayer("projection", !app.state.layers.projection)}>Sky above</button>
      )}
      {passages.length > 0 && (
        <select aria-label="Linked spaces" value="" onChange={event => visit(event.target.value)}>
          <option value="" disabled>Linked spaces</option>
          {passages.map(({ name, destination }, index) => (
            <option key={index} value={destination.space}>{name} · {destination.spaceName}</option>
          ))}
        </select>
      )}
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
