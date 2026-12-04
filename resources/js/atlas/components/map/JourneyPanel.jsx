import { useState } from "react";
import { useAtlas, A9 } from "../../hooks/useAtlas.js";

export default function JourneyPanel() {
  const app = useAtlas("view", "world", "journey");
  if (!app.hasFeature("journeys")) {
    return null;
  }
  const isShown = app.hasFeature("journeys", app.view.realm);

  return (
    <section
      className="journey-panel map-ui"
      id="journeyPanel"
      hidden={!isShown}
      aria-label="How journeys between realms work"
    >
      <h2>Crossing between realms</h2>
      {/* keyed by world so a rebuilt world offers its own ports and hubs */}
      {app.world && <JourneyForm key={app.world.built} />}
      <div id="journeyOut" className="jout">
        {app.status.journey && (
          <>
            {app.status.journey.map((journey) => (
              <div key={journey.mode} className={"jmode jm-" + journey.mode}>
                <b>{journey.name}</b> <em>{journey.rule}</em>
                <ol>
                  {journey.steps.map((step) => (
                    <li key={step}>{step}</li>
                  ))}
                </ol>
              </div>
            ))}
            <p className="muted small">
              Generated sea lanes · the rules fix no distances or travel times
            </p>
          </>
        )}
      </div>
    </section>
  );
}

function JourneyForm() {
  const app = useAtlas();
  const places = app.journeyPlaces();
  const journey = A9.anchors.journey;
  const [fromId, setFromId] = useState(places.from[0] && places.from[0].id);
  const [toId, setToId] = useState(places.to[0] && places.to[0].id);

  return (
    <>
      <div className="jrow">
        <label>
          From ({A9.realms.get(journey.from).label}){" "}
          <select id="jFrom" value={fromId} onChange={(event) => setFromId(event.target.value)}>
            {places.from.map((place) => (
              <option key={place.id} value={place.id}>
                {place.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          To ({A9.realms.get(journey.to).label}){" "}
          <select id="jTo" value={toId} onChange={(event) => setToId(event.target.value)}>
            {places.to.map((place) => (
              <option key={place.id} value={place.id}>
                {place.name}
              </option>
            ))}
          </select>
        </label>
      </div>
      <div className="row-btns">
        <button
          className="btn sm primary"
          id="journeyGo"
          onClick={() => app.runJourney(fromId, toId)}
        >
          Compare the four ways
        </button>
        <button className="btn sm" id="journeyClear" onClick={app.clearJourney}>
          Clear
        </button>
      </div>
    </>
  );
}
