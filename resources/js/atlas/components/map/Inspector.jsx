import { useEffect, useRef, useState } from "react";
import clsx from "clsx";
import { useAtlas, A9 } from "../../hooks/useAtlas.js";

const BADGES = {
  canon: ["CANON", "b-canon"],
  proposed: ["PROPOSED · EDITABLE", "b-proposed"],
  illustrative: ["ILLUSTRATIVE", "b-illus"],
  generated: ["GENERATED", "b-gen"],
};
const DEFAULT_PARAMS = { roughness: 1, promontories: 1, relief: 1, moisture: 0 };

function Badge({ status }) {
  const [label, className] = BADGES[status] || ["", ""];
  return <span className={"badge " + className}>{label}</span>;
}

export default function Inspector() {
  const app = useAtlas("selection", "state", "world", "view");
  const hit = app.selection;

  return (
    <section
      className={clsx("inspector map-ui", !hit && "empty")}
      id="inspector"
      aria-live="polite"
      aria-label="Inspector"
    >
      <button
        className="close"
        id="inspClose"
        aria-label="Close inspector"
        onClick={() => app.select(null)}
      >
        ×
      </button>
      <div id="inspBody">{hit && app.world && <InspectorBody hit={hit} />}</div>
    </section>
  );
}

function InspectorBody({ hit }) {
  const app = useAtlas();
  // each kind describes its own selections
  const described = app.kind.inspect(hit, app.world);
  const entity = A9.rules.entities[hit.key] || {
    name: hit.title,
    type: described.type || hit.sub || "",
    status: "generated",
    rules: [],
    facts: [],
  };
  const realmName = A9.rules.realms[entity.realm] ? A9.rules.realms[entity.realm].name : "";
  const generated = (
    hit.sub && hit.landmass
      ? [
          <>
            Here: <b>{hit.sub}</b>
          </>,
        ]
      : []
  ).concat(described.details);
  const region = described.region;

  return (
    <>
      <div className="insp-head">
        <div className="insp-meta">{[realmName, entity.type].filter(Boolean).join(" · ")}</div>
        <h3>{entity.name}</h3>
        <div className="badges">
          <Badge status={entity.status} />
          {entity.rules && entity.rules.length > 0 && (
            <span className="rules">{entity.rules.join(" ")}</span>
          )}
        </div>
      </div>
      {entity.aliases && (
        <p className="alias">
          Also written: {entity.aliases.join(", ")} (older spelling, kept as an import alias)
        </p>
      )}
      {entity.facts && entity.facts.length > 0 && (
        <div className="insp-sec">
          <div className="sec-t">From the world rules</div>
          <ul className="facts">
            {entity.facts.map((fact) => (
              <li key={fact}>{fact}</li>
            ))}
          </ul>
        </div>
      )}
      {generated.length > 0 && (
        <div className="insp-sec">
          <div className="sec-t">
            Generated / proposed <Badge status="proposed" />
          </div>
          <ul className="facts gen">
            {generated.map((detail, i) => (
              <li key={i}>{detail}</li>
            ))}
          </ul>
        </div>
      )}
      {region && <RegionControls region={region} tunable={described.tunable} />}
      {described.actions && described.actions.length > 0 && (
        <div className="row-btns">
          {described.actions.map((action) => (
            <button key={action.id} className="btn sm" data-act={action.id} onClick={action.run}>
              {action.label}
            </button>
          ))}
        </div>
      )}
    </>
  );
}

// tunable: what the world's kind allows for this region
function RegionControls({ region, tunable = { sliders: false } }) {
  const app = useAtlas();
  const isLocked = !!app.state.locks[region];
  const isContinental = !!tunable.promontories;
  const isTunable = tunable.sliders !== false;
  const hasCoast = tunable.coast !== false;
  const terrainLabel = tunable.terrainLabel || "New terrain";
  const params = Object.assign({}, DEFAULT_PARAMS, app.state.params[region] || {});
  const slider = (parameter, label, min, max) => (
    <ParamSlider
      key={region + parameter + params[parameter]}
      region={region}
      parameter={parameter}
      label={label}
      min={min}
      max={max}
      value={params[parameter]}
      disabled={isLocked}
    />
  );

  return (
    <div className="insp-sec">
      <div
        className="sec-t"
        title="Changes proposed detail only; identity, realm, placement and size hierarchy stay locked"
      >
        Edit this region
      </div>
      <div className="row-btns">
        <button
          className="btn sm"
          data-act="lock"
          data-region={region}
          aria-pressed={isLocked}
          onClick={() => app.toggleLock(region)}
        >
          {isLocked ? "Locked" : "Lock region"}
        </button>
        {hasCoast && (
          <button
            className="btn sm"
            data-act="regen-coast"
            data-region={region}
            disabled={isLocked}
            onClick={() => app.regen("coast", region)}
          >
            New coastline
          </button>
        )}
        <button
          className="btn sm"
          data-act="regen-terrain"
          data-region={region}
          disabled={isLocked}
          onClick={() => app.regen("terrain", region)}
        >
          {terrainLabel}
        </button>
      </div>
      {isTunable && (
        <div className="params">
          {slider("roughness", "Coast roughness", 0.3, 2)}
          {isContinental && slider("promontories", "Promontories", 0.3, 2)}
          {slider("relief", "Relief", 0.4, 1.6)}
          {tunable.moisture && slider("moisture", "Moisture", -0.6, 0.6)}
        </div>
      )}
    </div>
  );
}

// Shows the value while dragging; rebuilds once the slider has been still for 450 ms.
function ParamSlider({ region, parameter, label, min, max, value, disabled }) {
  const app = useAtlas();
  const [shownValue, setShownValue] = useState(value);
  const timerRef = useRef(null);
  useEffect(() => () => clearTimeout(timerRef.current), []);

  const onChange = (event) => {
    const nextValue = +event.target.value;
    setShownValue(nextValue);
    clearTimeout(timerRef.current);
    timerRef.current = setTimeout(() => app.setRegionParam(region, parameter, nextValue), 450);
  };

  return (
    <label className="param">
      <span>{label}</span>
      <input
        type="range"
        data-param={parameter}
        data-region={region}
        min={min}
        max={max}
        step="0.05"
        value={shownValue}
        disabled={disabled}
        onChange={onChange}
      />
      <output>{shownValue.toFixed(2)}</output>
    </label>
  );
}
