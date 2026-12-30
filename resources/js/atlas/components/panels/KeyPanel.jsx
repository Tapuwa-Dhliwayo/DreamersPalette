import { useAtlas, A9 } from "../../hooks/useAtlas.js";

function Swatch({ className, label }) {
  return (
    <li>
      <svg width="34" height="14" aria-hidden="true">
        <path d="M2 7 H32" className={className} />
      </svg>
      <span>{label}</span>
    </li>
  );
}

function Glyph({ kind, label, className = "" }) {
  return (
    <li>
      <svg width="34" height="18" viewBox="-17 -9 34 18" aria-hidden="true">
        <g className={"glyph glyph-" + kind + " " + className}>
          <path d={A9.labels.GLYPH[kind]} />
        </g>
      </svg>
      <span>{label}</span>
    </li>
  );
}

function Area({ className, label }) {
  return (
    <li>
      <svg width="34" height="16" aria-hidden="true">
        <rect x="3" y="2" width="28" height="12" rx="5" className={className} />
      </svg>
      <span>{label}</span>
    </li>
  );
}

export default function KeyPanel() {
  const app = useAtlas("view", "world");
  if (app.kind.legend) {
    return <BiomeKey entries={app.world ? app.kind.legend(app.world) : []} />;
  }
  return <RealmKey realm={app.view.realm} />;
}

// A generated world's biomes, most common first.
function BiomeKey({ entries }) {
  return (
    <ul className="legend" id="legend">
      {entries.map((entry) => (
        <li key={entry.label}>
          <svg width="34" height="16" aria-hidden="true">
            {entry.round ? (
              <circle cx="17" cy="8" r="6" fill={entry.colour} />
            ) : (
              <rect x="3" y="2" width="28" height="12" rx="3" fill={entry.colour} />
            )}
          </svg>
          <span>{entry.label}</span>
        </li>
      ))}
    </ul>
  );
}

// What a realm's map shows, listed from the world's own data: its routes, markers, zones,
// aerial migrations and the symbols of what the generator proposed.
function realmEntries(realm) {
  const anchors = A9.anchors;
  const defs = anchors.inRealm(realm);
  const routes = new Set((anchors.routes || []).filter((r) => r.realm === realm).map((r) => r.kind));
  const entries = [];
  if (A9.realms.get(realm)?.labels?.length) {
    entries.push(["glyph", "site", "Mapped location (proposed position)"]);
  }
  const entityName = (id) => (A9.rules.entities[id] || { name: id }).name;
  defs
    .filter((def) => def.role === "aerial")
    .forEach((def) =>
      entries.push(["swatch", "aerial-route", entityName(def.id) + " aerial route (dotted)"]),
    );
  const kinds = [
    ["trade", "Trade route (proposed)"],
    ["military", "Military lane (proposed)"],
    ["pirate", "Pirate run (proposed)"],
  ];
  kinds
    .filter(([kind]) => routes.has(kind))
    .forEach(([kind, label]) => entries.push(["swatch", "route route-" + kind, label]));
  defs.forEach((def) => {
    (def.markers || []).forEach((marker) => entries.push(["glyph", marker.glyph, marker.label.replace(/ \(site proposed\)/, "")]));
    if (def.outposts) {
      entries.push(["glyph", def.outposts.glyph, def.outposts.caption]);
    }
    if (def.relief && def.relief.volcanoBelts) {
      entries.push(["glyph", "volcano", "Volcano / caldera", "glyph-active"]);
    }
    if (def.zone) {
      entries.push(["area", "zone zone-" + (def.zone.style || "solid"), "Stable drift zone (islands move inside)"]);
    }
    if (def.role === "phase-isles" || (def.members || []).some((m) => m.behaviour === "phase")) {
      entries.push(["glyph", "pin", "Unstable phase isle", "glyph-unstable"]);
    }
    if (def.role === "alternating-island") {
      entries.push(["area", "alt-pos", entityName(def.id) + ": two known positions"]);
    }
    if (def.role === "landmark" && def.glyph) {
      entries.push(["glyph", def.glyph.kind, def.glyph.label + (def.rhumb ? " & rhumb lines" : "")]);
    }
    if (def.centre) {
      entries.push(["glyph", def.centre.glyph, def.centre.label.split(" — ")[0] + " (on the seam)"]);
    }
  });
  if (A9.app.world && A9.app.world.features.ports.some((p) => p.realm === realm)) {
    entries.push(["glyph", "port", "Port (proposed site)"]);
  }
  return entries;
}
const unique = (entries) => {
  const seen = new Set();
  return entries.filter(([, , label]) => !seen.has(label) && seen.add(label));
};

function RealmKey({ realm }) {
  const medium = A9.realms.medium();
  const isMedium = !!medium && realm === medium.id;
  const realms = A9.realms.has(realm) ? [realm] : isMedium ? [] : A9.realms.ids();
  const entries = unique(realms.flatMap(realmEntries));
  const bridge = A9.anchors.bridge;

  return (
    <ul className="legend" id="legend">
      {entries.map(([type, name, label, className]) => {
        switch (type) {
          case "swatch":
            return <Swatch key={label} className={name} label={label} />;
          case "glyph":
            return <Glyph key={label} kind={name} label={label} className={className} />;
          case "area":
            return <Area key={label} className={name} label={label} />;
          default:
            throw new Error("Unknown key entry: " + type);
        }
      })}
      {isMedium && (
        <>
          <Swatch className="journey journey-gate" label="Gate: stable, controlled crossing" />
          {bridge && (
            <Swatch className="journey journey-bridge" label={"Bridge: shared water (" + bridge.title + ")"} />
          )}
          <Swatch className="journey journey-nexus" label="Nexus: violent tear" />
          <Swatch className="journey journey-barrier" label="Barrier: the long way around" />
          <Glyph kind="vortex" label="Standing vortex (proposed)" />
          <Swatch className="legend-current" label={medium.name + " current (proposed)"} />
        </>
      )}
      <Glyph kind="gate" label="Gate (stable crossing)" />
      <Area className="nexus-zone" label="Nexus activity zone" />
      {bridge && <Area className="bridge-fill" label={bridge.title + ": current manifestation"} />}
    </ul>
  );
}
