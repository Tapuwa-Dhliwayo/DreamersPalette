import { useState } from "react";
import clsx from "clsx";
import { A9 } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";

const PHASES = [
  "new",
  "waxing crescent",
  "first quarter",
  "waxing gibbous",
  "full",
  "waning gibbous",
  "last quarter",
  "waning crescent",
];
const phaseName = (cycle) => PHASES[Math.round(cycle * 8) % 8];

// The lit part of a disc at a point of its cycle (0 = new, 0.5 = full): the lit limb is an
// outer semicircle and the terminator an ellipse arc.
function litPath(cycle) {
  const waxing = cycle <= 0.5;
  const lit = (1 - Math.cos(cycle * Math.PI * 2)) / 2;
  if (lit < 0.01) {
    return "";
  }
  const bulge = Math.abs(1 - 2 * lit) * 9;
  const limb = waxing ? 1 : 0;
  const crescent = lit < 0.5;
  const terminator = (waxing ? crescent : !crescent) ? 0 : 1;
  return "M0 -9 A9 9 0 0 " + limb + " 0 9 A" + bulge.toFixed(2) + " 9 0 0 " + terminator + " 0 -9";
}

function PhaseDisc({ cycle, colour }) {
  return (
    <svg viewBox="-11 -11 22 22" width="26" height="26" aria-hidden="true">
      <circle r="9" className="md-dark" />
      <path d={litPath(cycle)} fill={colour} />
    </svg>
  );
}

// Orbital moons: each moon's phase is a function of the day alone (its synodic period),
// and every realm sees the same sky. Nothing here is saved with the map.
export default function OrbitalSkyPanel() {
  const { sky } = useWorld();
  const yearDays = sky.months.reduce((sum, month) => sum + month.days, 0);
  const [day, setDay] = useState(1);
  let remaining = day - 1;
  let monthIndex = 0;
  while (remaining >= sky.months[monthIndex].days) {
    remaining -= sky.months[monthIndex].days;
    monthIndex++;
  }
  const weekday = sky.weekdays && sky.weekdays[(day - 1) % sky.weekdays.length];
  const quarter = sky.seasonQuarterDays && Math.floor((day - 1) / sky.seasonQuarterDays) + 1;
  const monthStart = (index) =>
    sky.months.slice(0, index).reduce((sum, month) => sum + month.days, 1);

  return (
    <>
      <div className="panel-h-row">
        <h3 className="panel-h">Year</h3>
        <span className="badge b-canon">{yearDays} DAYS</span>
      </div>
      <div className="months orbital-months" role="group" aria-label="Months">
        {sky.months.map((month, index) => (
          <button
            key={month.name}
            className={clsx("mcell", index === monthIndex && "cur")}
            aria-current={index === monthIndex ? "true" : undefined}
            onClick={() => setDay(monthStart(index))}
          >
            <b>{month.name}</b>
          </button>
        ))}
      </div>
      <input
        type="range"
        className="orbital-day"
        min="1"
        max={yearDays}
        value={day}
        aria-label="Day of the year"
        onChange={(event) => setDay(Number(event.target.value))}
      />
      <div className="small summary">
        <b>{sky.months[monthIndex].name}</b> {remaining + 1} · year day {day}
        {weekday ? " · " + weekday : ""}
        {quarter ? " · quarter " + quarter + " of " + Math.round(yearDays / sky.seasonQuarterDays) : ""}
      </div>
      {sky.suns && (
        <div className="sun-list">
          {sky.suns.map((sun) => (
            <div key={sun.id} className="sun-line">
              <i className="sun-dot sun-summer st-here" aria-hidden="true" />
              <strong>{sun.label}</strong>
              <span>{sun.note}</span>
            </div>
          ))}
        </div>
      )}
      <h3 className="panel-h">Moons</h3>
      <div className="orbital-moons">
        {sky.moons.map((moon) => {
          const cycle = ((day - 1) % moon.periodDays) / moon.periodDays;
          return (
            <div key={moon.id} className="orbital-moon">
              <PhaseDisc cycle={cycle} colour={moon.colour} />
              <div>
                <strong>{moon.label}</strong>
                <span>
                  {phaseName(cycle)} · day {Math.floor(cycle * moon.periodDays) + 1} of {moon.periodDays}
                </span>
                <em>{moon.note}</em>
              </div>
            </div>
          );
        })}
      </div>
      {sky.note && <p className="small">{sky.note}</p>}
    </>
  );
}
