import { useEffect, useRef, useState } from "react";
import clsx from "clsx";
import { Dices, LockOpen, Mountain, RotateCcw, Shuffle, Waves } from "lucide-react";
import { useAtlas } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";

export default function GeneratePanel() {
  const app = useAtlas("state", "view");
  const [layerOnly, setLayerOnly] = useState(false);
  const world = useWorld();
  const lockedRegions = Object.keys(app.state.locks).filter((region) => app.state.locks[region]);
  const kind = app.kind;
  const regenerate = kind.regenerateLabels || { terrain: "New terrain", coast: "New coastlines" };

  return (
    <>
      {/* keyed by seed so undo, reset and import show the seed now in use */}
      <SeedField key={app.state.seed} seed={app.state.seed} />
      {world.rules?.topology && world.realms.length > 1 && (
        <label className="row-btns">
          <input type="checkbox" checked={layerOnly} onChange={event => setLayerOnly(event.target.checked)} />
          Only regenerate {world.realms.find(view => view.id === app.view.realm)?.name}
        </label>
      )}
      <div className="action-list">
        <button className="action" id="regenTerrain" onClick={() => app.regen("terrain", null, layerOnly)}>
          <Mountain size={16} /> {regenerate.terrain}
        </button>
        {regenerate.coast && (
          <button className="action" id="regenCoast" onClick={() => app.regen("coast", null, layerOnly)}>
            <Waves size={16} /> {regenerate.coast}
          </button>
        )}
        {world.features.unstableIslands && (
          <button className="action" id="shuffleBtn" onClick={app.shuffleUnstable}>
            <Shuffle size={16} /> Move unstable islands
          </button>
        )}
        <button className="action" id="resetBtn" onClick={app.resetToCanonical}>
          <RotateCcw size={16} /> Back to the original world
        </button>
      </div>
      {kind.settingsSpec && <WorldShape kind={kind} />}
      <h3 className="panel-h">Locked regions</h3>
      {lockedRegions.length ? (
        <ul className="lock-list" id="lockInfo">
          {lockedRegions.map((region) => (
            <li key={region}>
              <span>{world.rules?.entities?.[region]?.name || region}</span>
              <button
                className="icon-btn"
                aria-label={"Unlock " + region}
                title="Unlock"
                onClick={() => app.toggleLock(region)}
              >
                <LockOpen size={14} />
              </button>
            </li>
          ))}
        </ul>
      ) : (
        <p className="panel-empty" id="lockInfo">
          Select a region on the map to lock or tune it.
        </p>
      )}
    </>
  );
}

function SeedField({ seed }) {
  const app = useAtlas();
  const [text, setText] = useState(seed);
  const isChanged = text.trim() !== seed;

  return (
    <form
      className="seed-row"
      onSubmit={(event) => {
        event.preventDefault();
        app.applySeed(text);
      }}
    >
      <label htmlFor="seedInput">Seed</label>
      <input
        id="seedInput"
        type="text"
        spellCheck="false"
        autoComplete="off"
        value={text}
        onChange={(event) => setText(event.target.value)}
      />
      <button type="submit" className="btn sm" id="seedApply" disabled={!isChanged}>
        Apply
      </button>
      <button
        type="button"
        className="icon-btn"
        id="seedRandom"
        aria-label="Random seed"
        title="Random seed"
        onClick={app.randomSeed}
      >
        <Dices size={16} />
      </button>
    </form>
  );
}

// The template's settings for a generated world, as its kind declares them.
function WorldShape({ kind }) {
  const app = useAtlas("state");
  const settings = kind.settings(app.state);

  return (
    <>
      <h3 className="panel-h">World</h3>
      {kind.settingsSpec.map(([setting, label, min, max, step]) =>
        Array.isArray(min) ? (
          <SettingChoice
            key={setting}
            setting={setting}
            label={label}
            options={min}
            value={settings[setting]}
          />
        ) : (
          <SettingSlider
            key={setting + settings[setting]}
            setting={setting}
            label={label}
            min={min}
            max={max}
            step={step}
            value={settings[setting]}
          />
        ),
      )}
    </>
  );
}

// A setting with a few named options, applied as soon as one is chosen.
function SettingChoice({ setting, label, options, value }) {
  const app = useAtlas();
  return (
    <div className="setting-choice" role="group" aria-label={label}>
      <span className="range-label">{label}</span>
      <div className="choice-buttons">
        {options.map(([optionValue, optionLabel]) => (
          <button
            key={optionValue}
            className={clsx("choice-btn", value === optionValue && "active")}
            data-setting={setting}
            data-value={optionValue}
            aria-pressed={value === optionValue}
            onClick={() => value !== optionValue && app.setWorldSetting(setting, optionValue)}
          >
            {optionLabel}
          </button>
        ))}
      </div>
    </div>
  );
}

// Shows the value while dragging; rebuilds once the slider has been still for 450 ms.
function SettingSlider({ setting, label, min, max, step, value }) {
  const app = useAtlas();
  const [shownValue, setShownValue] = useState(value);
  const timerRef = useRef(null);
  useEffect(() => () => clearTimeout(timerRef.current), []);
  const isWhole = step >= 1;

  return (
    <label className="flyout-range">
      <span className="range-label">{label}</span>
      <input
        type="range"
        data-setting={setting}
        min={min}
        max={max}
        step={step}
        value={shownValue}
        onChange={(event) => {
          const next = +event.target.value;
          setShownValue(next);
          clearTimeout(timerRef.current);
          timerRef.current = setTimeout(() => app.setWorldSetting(setting, next), 450);
        }}
      />
      <output>{isWhole ? shownValue : shownValue.toFixed(2)}</output>
    </label>
  );
}
