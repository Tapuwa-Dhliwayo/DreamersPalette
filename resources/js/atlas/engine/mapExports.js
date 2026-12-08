/* File output for the map's canvas, vector overlay and saved world state. */
const A9 = window.A9;

// ---------- download helpers ----------
function download(name, blob) {
  const a = document.createElement("a");
  a.href = URL.createObjectURL(blob);
  a.download = name;
  document.body.appendChild(a);
  a.click();
  setTimeout(() => {
    URL.revokeObjectURL(a.href);
    a.remove();
  }, 1000);
}
export function exportWorldFile(state, world, definition, { includeDefinition = false } = {}) {
  const derived =
    world && definition.kind === "multi-realm"
      ? {
          note: "Generated from the seed; re-derivable. Status: proposed/editable, not canon.",
          areaRelativeToLargest: Object.fromEntries(
            A9.realms.ids().map((realm) => {
              const stats = Object.values(world[realm].stats.byId).filter((s) => s.area);
              const largest = Math.max(...stats.map((s) => s.area), 1);
              return [realm, Object.fromEntries(stats.map((s) => [s.id, +(s.area / largest).toFixed(3)]))];
            }),
          ),
          ports: world.features.ports.map((p) => ({
            id: p.id,
            state: p.state,
            x: Math.round(p.x),
            y: Math.round(p.y),
          })),
          gates: world.features.gates.map((g) => ({
            id: g.id,
            realm: g.realm,
            x: Math.round(g.x),
            y: Math.round(g.y),
          })),
          outposts: world.features.outposts.map((o) => [Math.round(o.x), Math.round(o.y)]),
          islands: world.islands.map((o) => ({
            id: o.id,
            group: o.group,
            behaviour: o.behaviour,
            kind: o.kind,
            home: [Math.round(o.home.x), Math.round(o.home.y)],
            positions: o.positions ? o.positions.map((p) => [p.x, p.y]) : undefined,
          })),
          aerialRoutes: Object.fromEntries(
            world.aerials.map((aerial) => [
              aerial.id,
              aerial.ctrl.map((p) => [Math.round(p[0]), Math.round(p[1])]),
            ]),
          ),
          frame: { width: A9.W, height: A9.H, units: "abstract map units — not to scale" },
        }
      : null;
  const out = {
    format: A9.stateSchema.WORLD_FILE_FORMAT,
    version: A9.stateSchema.VERSION,
    worldId: definition.id,
    // a created world travels with its definition, so the file can recreate it elsewhere
    world: includeDefinition || definition.createdAt ? definition : undefined,
    rules: definition.rules?.SOURCE,
    exported: new Date().toISOString(),
    state: includeDefinition ? A9.persist.snapshotForStorage(state) : state,
    derived: derived,
  };
  download(
    definition.id + "-world-" + String(state.seed).replace(/[^a-z0-9-]+/gi, "_") + ".json",
    new Blob([JSON.stringify(out, null, 2)], { type: "application/json" }),
  );
}
// ---------- inline computed styles so exported SVG/PNG look like the screen ----------
const EXPORTED_STYLE_PROPERTIES = [
  "fill",
  "fill-opacity",
  "stroke",
  "stroke-width",
  "stroke-dasharray",
  "stroke-opacity",
  "stroke-linecap",
  "stroke-linejoin",
  "opacity",
  "display",
  "font-family",
  "font-size",
  "font-style",
  "font-weight",
  "letter-spacing",
  "paint-order",
  "text-anchor",
  "dominant-baseline",
  "vector-effect",
  "filter",
];
function cloneWithInlineStyles(svg) {
  const clone = svg.cloneNode(true);
  const sourceElements = svg.querySelectorAll("*"),
    clonedElements = clone.querySelectorAll("*");
  for (let i = 0; i < sourceElements.length; i++) {
    const computedStyle = getComputedStyle(sourceElements[i]);
    let inlineStyle = "";
    EXPORTED_STYLE_PROPERTIES.forEach((property) => {
      const value = computedStyle.getPropertyValue(property);
      if (value) {
        inlineStyle += property + ":" + value + ";";
      }
    });
    clonedElements[i].setAttribute("style", inlineStyle);
  }
  clone.setAttribute("xmlns", "http://www.w3.org/2000/svg");
  return clone;
}
// Draws the canvas and the vector overlay into one PNG, as the author sees the map.
// If the overlay cannot be rasterised the canvas alone is returned.
export function renderMapPNG(canvas, svg) {
  return new Promise((resolve, reject) => {
    const toBlob = (source) =>
      source.toBlob(
        (blob) => (blob ? resolve(blob) : reject(new Error("The map image could not be made."))),
        "image/png",
      );
    const clone = cloneWithInlineStyles(svg);
    const w = canvas.width,
      h = canvas.height;
    const capture = document.createElement("canvas");
    capture.width = w;
    capture.height = h;
    const context = capture.getContext("2d");
    context.drawImage(canvas, 0, 0);
    clone.setAttribute("width", w);
    clone.setAttribute("height", h);
    clone.setAttribute(
      "viewBox",
      "0 0 " + svg.getAttribute("width") + " " + svg.getAttribute("height"),
    );
    const xml = new XMLSerializer().serializeToString(clone);
    const img = new Image();
    img.onload = () => {
      context.drawImage(img, 0, 0, w, h);
      toBlob(capture);
    };
    img.onerror = () => toBlob(capture);
    img.src = "data:image/svg+xml;charset=utf-8," + encodeURIComponent(xml);
  });
}
export async function downloadMapPNG(canvas, svg, name) {
  download(name || "atlas.png", await renderMapPNG(canvas, svg));
}
export function exportMapSVG(canvas, svg, coastlines, view, metadata, name) {
  const clone = cloneWithInlineStyles(svg);
  const W = svg.getAttribute("width"),
    H = svg.getAttribute("height");
  clone.setAttribute("width", W);
  clone.setAttribute("height", H);
  clone.setAttribute("viewBox", "0 0 " + W + " " + H);
  const NS = "http://www.w3.org/2000/svg";
  const img = document.createElementNS(NS, "image");
  img.setAttribute("href", canvas.toDataURL("image/png"));
  img.setAttribute("width", W);
  img.setAttribute("height", H);
  clone.insertBefore(img, clone.firstChild);
  // vector coastlines of every landmass in the current realm (marching squares on the field grid)
  const { realm, paths } = coastlines;
  const g = document.createElementNS(NS, "g");
  g.setAttribute("id", "coastlines-vector-" + realm);
  g.setAttribute(
    "transform",
    "matrix(" + view.s + " 0 0 " + view.s + " " + view.ox + " " + view.oy + ")",
  );
  g.setAttribute(
    "style",
    "fill:none;stroke:#1b1d18;stroke-width:0.8;vector-effect:non-scaling-stroke;opacity:0.9",
  );
  paths.forEach(({ id, outline }) => {
    const p = document.createElementNS(NS, "path");
    p.setAttribute("d", outline);
    p.setAttribute("data-landmass", id);
    g.appendChild(p);
  });
  clone.insertBefore(g, img.nextSibling);
  const meta = document.createElementNS(NS, "desc");
  meta.textContent = metadata;
  clone.insertBefore(meta, clone.firstChild);
  download(
    name || "atlas.svg",
    new Blob([new XMLSerializer().serializeToString(clone)], { type: "image/svg+xml" }),
  );
}
