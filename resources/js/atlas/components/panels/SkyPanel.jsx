import clsx from "clsx";
import { useAtlas, A9 } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";
import MoonDisc from "../MoonDisc.jsx";

const sunPhrase = (state) =>
  state === A9.format.DORMANT ? "dormant" : "in the " + A9.realms.get(state).label + " sky";

export default function SkyPanel() {
  const app = useAtlas("sky", "view");
  const { calendar } = useWorld();
  const celestial = app.state.celestial;
  const { editingSchedule, pendingTwin } = app.status;
  // the realm whose sky the strip describes: the one in view, else the first
  const shown = A9.realms.has(app.view.realm) ? app.view.realm : A9.realms.first();
  const months = Array.from({ length: calendar.months }, (_, i) => i + 1);
  const longerSun = (A9.rules.canonChecks || []).find((check) => check.type === "sunLonger");
  const schedule = longerSun && A9.sim.scheduleCheck(longerSun.sun);
  const longerLabel = longerSun && calendar.suns.find((sun) => sun.id === longerSun.sun).label;

  return (
    <>
      <div className="panel-h-row">
        <h3 className="panel-h">Year</h3>
        {calendar.scheduleIsIllustrative && (
          <span className="badge b-illus" title="The rules fix no monthly split (Part C §5).">
            ILLUSTRATIVE
          </span>
        )}
      </div>
      <div
        className={clsx("months", editingSchedule && "editing")}
        id="months"
        role="group"
        aria-label="Months"
      >
        {months.map((month) => (
          <button
            key={month}
            className={clsx("mcell", month === celestial.month && "cur")}
            data-m={month}
            aria-label={"Month " + month}
            aria-current={month === celestial.month ? "true" : undefined}
            onClick={() => app.setMonth(month)}
          >
            {calendar.suns.map((sun) => {
              const value = celestial.suns[sun.id][month - 1];
              const place = value === A9.format.DORMANT ? "dormant" : value === shown ? "here" : "there";
              return (
                <i
                  key={sun.id}
                  className={"sb sun-" + sun.character + " st-" + place}
                  data-sun={sun.id}
                  title={sun.label + ", month " + month + ": " + sunPhrase(value)}
                  onClick={(event) => {
                    if (editingSchedule) {
                      event.stopPropagation();
                      app.cycleSunState(sun.id, month);
                    }
                  }}
                />
              );
            })}
            <b>{month}</b>
          </button>
        ))}
      </div>
      <div className="sun-list">
        {calendar.suns.map((sun) => (
          <div key={sun.id} className="sun-line">
            <i className={"sun-dot sun-" + sun.character + " st-here"} aria-hidden="true" />
            <strong>{sun.label}</strong>
            <span id={sun.id + "State"}>{sunPhrase(A9.sim.sunState(celestial.month)[sun.id])}</span>
          </div>
        ))}
      </div>
      <div className="row-btns">
        <button
          className={clsx("btn xs", editingSchedule && "active")}
          id="schedEdit"
          aria-pressed={editingSchedule}
          onClick={app.toggleScheduleEditing}
        >
          {editingSchedule ? "Done editing" : "Edit schedule"}
        </button>
        <button className="btn xs" id="schedReset" onClick={app.resetSchedule}>
          Reset
        </button>
        {schedule && (
          <span
            className={clsx("small", schedule.ok ? "ok" : "warn")}
            id="schedCheck"
            title={"The " + longerLabel + " must be in each sky longer than the others"}
          >
            {schedule.ok ? "Holds" : "Check"}: {longerLabel} longer
          </span>
        )}
      </div>

      <h3 className="panel-h">Moons</h3>
      <div className="moons" id="moons">
        {celestial.moons.map((moon, i) => (
          <div
            key={i}
            className={clsx(
              "moon",
              "tone-" + A9.realms.tone(moon.presence),
              celestial.twin && celestial.twin.includes(i) && "twin",
            )}
          >
            <button
              className="moon-btn"
              data-moon={i}
              title="Phase to the other realm"
              aria-label={
                "Moon " +
                app.MOON_NAMES[i] +
                ", in " +
                moon.presence +
                ". Phase to the other realm."
              }
              onClick={() => app.pickMoon(i)}
            >
              <MoonDisc illumination={moon.illum} />
              <span>{app.MOON_NAMES[i]}</span>
              <em>{A9.realms.get(moon.presence).label}</em>
            </button>
            <button
              className="illum-btn"
              data-illum={i}
              title="Change illumination"
              onClick={() => app.cycleIllumination(i)}
            >
              {moon.illum}
            </button>
          </div>
        ))}
      </div>
      <div className="small summary" id="moonSummary">
        {A9.realms.list().map((realm, i) => (
          <span key={realm.id}>
            {i > 0 && " · "}
            <b>{realm.label}</b> {A9.rules.skyPhrase(A9.sim.moonsIn(realm.id))}
          </span>
        ))}
      </div>
      <SkyEvents />
      <div className="row-btns">
        <button
          className="btn sm"
          id="crossBtn"
          title="Several moons phase at once"
          onClick={app.crossing}
        >
          Crossing
        </button>
        <button
          className={clsx("btn sm", pendingTwin && "active")}
          id="twinBtn"
          onClick={app.toggleTwin}
        >
          {celestial.twin ? "End twin phase" : pendingTwin ? "Pick two moons" : "Twin phase"}
        </button>
        <button className="btn sm" id="moonfallBtn" onClick={app.moonfall}>
          Moonfall
        </button>
      </div>
    </>
  );
}

function SkyEvents() {
  const app = useAtlas("sky");
  const events = A9.sim.events();
  const definitions = A9.rules.celestial.events;
  if (!events.length) {
    return null;
  }

  return (
    <div className="events" id="skyEvents">
      {events.map((event) => (
        <span key={event.id} className={"ev ev-" + event.id} title={definitions[event.id].text}>
          {definitions[event.id].name}
          {event.realm
            ? " · " + A9.realms.get(event.realm).label
            : event.moons
              ? " · " + event.moons.map((k) => app.MOON_NAMES[k]).join("+")
              : ""}
        </span>
      ))}
    </div>
  );
}
