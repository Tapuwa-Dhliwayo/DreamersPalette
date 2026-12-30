/* interaction — pointer/keyboard navigation, picking, tooltips, paint/erase
 * editing, the search index and the journey explainer. The React UI renders the
 * inspector and search box; this module emits 'selection', 'tool' and
 * 'focusSearch' for it. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const interaction = {};
  interaction.tool = "select"; // select | paint (land) | erase (sea) | terrain
  interaction.brush = 40;
  interaction.shape = "brush"; // brush: paint along a path · area: outline a shape to fill
  interaction.terrain = "forest"; // the terrain palette entry the terrain tool paints
  const EDIT_TOOLS = ["paint", "erase", "terrain"];
  interaction.isEditTool = (tool) => EDIT_TOOLS.indexOf(tool) >= 0;
  let mapContainer, tooltip, brushIndicator;
  const pointers = new Map();
  let drag = null,
    pinch = null,
    stroke = null,
    hasPointerMoved = false;
  interaction.init = function (elements, signal) {
    mapContainer = elements.container;
    tooltip = elements.tooltip;
    brushIndicator = elements.brush;
    mapContainer.addEventListener("pointerdown", onPointerDown, { signal });
    mapContainer.addEventListener("pointermove", onPointerMove, { signal });
    mapContainer.addEventListener("pointerup", onPointerUp, { signal });
    mapContainer.addEventListener("pointercancel", onPointerUp, { signal });
    mapContainer.addEventListener(
      "pointerleave",
      () => {
        tooltip.style.opacity = 0;
        brushIndicator.style.display = "none";
      },
      { signal },
    );
    mapContainer.addEventListener(
      "wheel",
      (e) => {
        e.preventDefault();
        const r = mapContainer.getBoundingClientRect();
        const f = Math.exp(-e.deltaY * (e.ctrlKey ? 0.01 : 0.0018));
        A9.render.zoomAt(e.clientX - r.left, e.clientY - r.top, f);
        A9.app.viewChanged();
      },
      { passive: false, signal },
    );
    mapContainer.addEventListener(
      "dblclick",
      (e) => {
        const r = mapContainer.getBoundingClientRect();
        A9.render.zoomAt(e.clientX - r.left, e.clientY - r.top, e.shiftKey ? 0.5 : 2);
        A9.app.viewChanged();
      },
      { signal },
    );
    document.addEventListener("keydown", onKeyDown, { signal });
  };
  interaction.dispose = function () {
    mapContainer?.classList.remove("editing", "dragging");
    pointers.clear();
    drag = pinch = stroke = null;
    hasPointerMoved = false;
    mapContainer = tooltip = brushIndicator = null;
    Object.assign(interaction, { tool: "select", brush: 40, shape: "brush", terrain: "forest" });
  };
  function pointerPosition(e) {
    const r = mapContainer.getBoundingClientRect();
    return [e.clientX - r.left, e.clientY - r.top];
  }
  let pressedTarget = null;
  function onPointerDown(e) {
    if (e.target.closest(".map-ui")) {
      return;
    }
    // pointer capture retargets the release to the map, so remember what was pressed
    pressedTarget = e.target;
    mapContainer.setPointerCapture(e.pointerId);
    pointers.set(e.pointerId, pointerPosition(e));
    hasPointerMoved = false;
    if (pointers.size === 2) {
      const [a, b] = [...pointers.values()];
      pinch = {
        d: Math.hypot(a[0] - b[0], a[1] - b[1]),
        c: [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2],
      };
      drag = null;
      stroke = null;
      return;
    }
    const p = pointerPosition(e);
    if (interaction.isEditTool(interaction.tool) && e.button === 0 && A9.app.canEdit()) {
      const realm = A9.app.editRealm();
      const w = A9.render.toWorld(p[0], p[1]);
      w[1] = A9.render.unroll(realm, w[1]);
      stroke = {
        tool: interaction.tool,
        shape: interaction.shape,
        r: interaction.brush,
        pts: [[Math.round(w[0]), Math.round(w[1])]],
        realm: realm,
      };
      A9.app.previewStroke(stroke);
      return;
    }
    drag = { x: p[0], y: p[1] };
  }
  function onPointerMove(e) {
    const p = pointerPosition(e);
    if (pointers.has(e.pointerId)) {
      pointers.set(e.pointerId, p);
    }
    if (interaction.isEditTool(interaction.tool) && interaction.shape === "brush") {
      const r = interaction.brush * A9.render.view.s;
      brushIndicator.style.display = "block";
      brushIndicator.style.width = brushIndicator.style.height = r * 2 + "px";
      brushIndicator.style.transform = "translate(" + (p[0] - r) + "px," + (p[1] - r) + "px)";
      brushIndicator.className = "brush brush-" + interaction.tool;
    } else {
      brushIndicator.style.display = "none";
    }
    if (pinch && pointers.size === 2) {
      const [a, b] = [...pointers.values()];
      const d = Math.hypot(a[0] - b[0], a[1] - b[1]);
      const c = [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2];
      A9.render.pan(c[0] - pinch.c[0], c[1] - pinch.c[1]);
      A9.render.zoomAt(c[0], c[1], d / pinch.d);
      pinch = { d: d, c: c };
      hasPointerMoved = true;
      A9.app.viewChanged();
      return;
    }
    if (stroke) {
      const w = A9.render.toWorld(p[0], p[1]);
      w[1] = A9.render.unroll(stroke.realm, w[1]);
      const last = stroke.pts[stroke.pts.length - 1];
      if (Math.hypot(w[0] - last[0], w[1] - last[1]) > pointSpacing(stroke)) {
        stroke.pts.push([Math.round(w[0]), Math.round(w[1])]);
        A9.app.previewStroke(stroke);
      }
      return;
    }
    if (drag) {
      const dx = p[0] - drag.x,
        dy = p[1] - drag.y;
      if (Math.abs(dx) + Math.abs(dy) > 2) {
        hasPointerMoved = true;
      }
      A9.render.pan(dx, dy);
      drag = { x: p[0], y: p[1] };
      mapContainer.classList.add("dragging");
      A9.app.viewChanged();
      return;
    }
    // hover tooltip
    const hit = interaction.pick(p[0], p[1], e.target);
    if (hit) {
      tooltip.textContent = hit.title + (hit.sub ? " · " + hit.sub : "");
      tooltip.style.opacity = 1;
      const r = mapContainer.getBoundingClientRect();
      tooltip.style.transform =
        "translate(" + Math.min(p[0] + 14, r.width - 220) + "px," + (p[1] + 16) + "px)";
    } else {
      tooltip.style.opacity = 0;
    }
  }
  // How far the pointer moves before a stroke takes its next point: outlines follow it
  // closely (6 screen pixels), brushes every third of a radius.
  function pointSpacing(stroke) {
    switch (stroke.shape) {
      case "area":
        return 6 / A9.render.view.s;
      case "brush":
        return stroke.r * 0.3;
      default:
        throw new Error("Unknown stroke shape: " + stroke.shape);
    }
  }
  function onPointerUp(e) {
    const p = pointerPosition(e);
    pointers.delete(e.pointerId);
    mapContainer.classList.remove("dragging");
    if (pointers.size < 2) {
      pinch = null;
    }
    if (stroke) {
      const s = stroke;
      stroke = null;
      A9.app.commitStroke(s);
      return;
    }
    if (drag && !hasPointerMoved && A9.app.placing && e.type === "pointerup") {
      drag = null;
      const [x, y] = A9.render.toWorld(...p);
      A9.app.correctPlacement(A9.app.placing, { x, y: A9.render.unroll(A9.app.view.realm, y) });
      return;
    }
    if (drag && !hasPointerMoved) {
      const hit = interaction.pick(p[0], p[1], pressedTarget);
      interaction.select(hit);
    }
    drag = null;
  }
  function onKeyDown(e) {
    if (e.target.matches?.("input, select, textarea, [contenteditable]")) {
      if (e.key === "Escape") {
        e.target.blur();
      }
      return;
    }
    const R = A9.render,
      S = R.size;
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "z") {
      e.preventDefault();
      A9.app.undo(e.shiftKey);
      return;
    }
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "y") {
      e.preventDefault();
      A9.app.undo(true);
      return;
    }
    const key = e.key;
    if (/^[1-9]$/.test(key)) {
      A9.app.activateView(Number(key) - 1);
      return;
    }
    switch (key) {
      case "+":
      case "=":
        R.zoomAt(S.w / 2, S.h / 2, 1.4);
        break;
      case "-":
      case "_":
        R.zoomAt(S.w / 2, S.h / 2, 1 / 1.4);
        break;
      case "0":
        A9.app.zoomFit();
        return;
      case "ArrowLeft":
        R.pan(80, 0);
        break;
      case "ArrowRight":
        R.pan(-80, 0);
        break;
      case "ArrowUp":
        R.pan(0, 80);
        break;
      case "ArrowDown":
        R.pan(0, -80);
        break;
      case "/":
        e.preventDefault();
        A9.emit("focusSearch");
        return;
      case "Escape":
        if (A9.app.placing) return A9.app.beginPlacement(null);
        interaction.select(null);
        interaction.setTool("select");
        return;
      case " ":
        e.preventDefault();
        A9.app.togglePlay();
        return;
      case "b":
      case "e":
      case "t": {
        const tool = { b: "paint", e: "erase", t: "terrain" }[key];
        A9.app.chooseTool(interaction.tool === tool ? "select" : tool);
        return;
      }
      case "a":
        if (interaction.isEditTool(interaction.tool)) {
          A9.app.setBrushShape(interaction.shape === "area" ? "brush" : "area");
        }
        return;
      default:
        return;
    }
    A9.app.viewChanged();
  }
  interaction.setTool = function (t) {
    interaction.tool = t;
    A9.emit("tool", t);
    mapContainer.classList.toggle("editing", t !== "select");
    if (t === "select" || interaction.shape === "area") {
      brushIndicator.style.display = "none";
    }
  };

  // ---------------- picking ----------------
  interaction.pick = function (sx, sy, target) {
    const world = A9.app.world;
    if (!world) {
      return null;
    }
    const realm = A9.render.view.realm;
    const rules = A9.rules.entities;
    if (target && target.closest) {
      const g = target.closest("[data-key]");
      if (g && g.closest("svg")) {
        const key = g.getAttribute("data-key");
        const id = g.getAttribute("data-id");
        const e = rules[key];
        const gl = id && A9.labels.glyphs().find((q) => q.id === id);
        if (gl && gl.label) {
          return { key: key, title: gl.label, ref: gl.ref, id: id };
        }
        if (e) {
          return { key: key, title: e.name, sub: e.type };
        }
        if (key === "port") {
          return { key: "port", title: "Port (proposed site)" };
        }
      }
    }
    const w = A9.render.toWorld(sx, sy);
    return A9.kind().pick(w);
  };

  // ---------------- selection & inspector ----------------
  interaction.select = function (hit) {
    A9.app.selection = hit;
    const R = A9.render;
    if (!hit) {
      R.setSelection(null);
      A9.emit("selection", null);
      return;
    }
    const kind = A9.kind();
    if (hit.landmass) {
      R.setSelection({ kind: "landmass", realm: hit.realm, id: hit.key });
    } else {
      R.setSelection(kind.selectionFor ? kind.selectionFor(hit) : null);
    }
    const def = A9.anchors.landmass(hit.key);
    if (def && def.role === "seam-continent") {
      A9.app.flashSeam();
    }
    A9.emit("selection", hit);
  };
  interaction.gridRef = function (x, y) {
    return (
      "ABCDEFGHIJKLMNOP"[A9.clamp(Math.floor(x / 128), 0, 15)] +
      (A9.clamp(Math.floor(y / 128), 0, 9) + 1)
    );
  };

  // ---------------- search ----------------
  interaction.index = function () {
    const world = A9.app.world;
    if (!world) {
      return [];
    }
    return A9.kind().searchIndex(world);
  };
  const normalise = (text) =>
    text
      .toLowerCase()
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "");
  // an exact name first, then names that start with the query, then the rest in index order
  const rank = (item, q) => {
    const name = normalise(item.name);
    return name === q ? 0 : name.startsWith(q) ? 1 : 2;
  };
  // Retain every manifestation in a topology, including places with the same name.
  interaction.search = function (query) {
    const q = normalise(query.trim());
    if (!q) {
      return [];
    }
    const matches = interaction
      .index()
      .map((item) => {
        const nameMatches = normalise(item.name).indexOf(q) >= 0;
        const aliasMatches = (item.aliases || []).some((a) => normalise(a).indexOf(q) >= 0);
        return nameMatches || aliasMatches ? Object.assign({ viaAlias: aliasMatches }, item) : null;
      })
      .filter(Boolean)
      .sort((a, b) => rank(a, q) - rank(b, q));
    return A9.rules.topology ? matches : matches.slice(0, 9);
  };
  // Switch to the place's realm, fly to it and select it.
  interaction.goTo = function (item) {
    const realm = item.realm;
    if (
      A9.render.view.realm !== realm &&
      !(A9.render.view.realm === "overlap" && realm !== A9.realms.mediumId())
    ) {
      A9.app.setRealm(realm);
    }
    let x = item.x,
      y = item.y;
    if (item.dyn) {
      const p = item.dyn();
      if (p) {
        x = p.x;
        y = p.y;
      }
    }
    y = A9.render.mapY(realm, y);
    A9.render.flyTo(x, y, item.zoomRel && item.zoomRel * A9.render.fitS);
    A9.app.viewChanged();
    interaction.select({ key: item.key, title: item.name, ref: item.ref });
  };

  // ---------------- journey explainer (medium view) ----------------
  // the kind explains crossings between realms; see kind.multiRealm.js
  interaction.journeyPlaces = () => A9.kind().journeyPlaces();
  interaction.journey = (fromId, toId) => A9.kind().journey(fromId, toId);
  A9.ix = interaction;
})((window.A9 = window.A9 || {}));
