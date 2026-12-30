/* labels — cartographic typography and point glyphs.
 * Labels are placed greedily by priority in screen space with candidate
 * offsets; anything that would collide is hidden rather than overprinted.
 * Names come only from the rules; generated features get descriptive,
 * lower-case italic captions, never invented proper names. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const labels = {};
  let labelEntries = []; // labels
  let glyphs = []; // point symbols
  let labelGroup, glyphGroup;
  const GLYPH = {
    gate: "M-6 7 V0 A6 6 0 0 1 6 0 V7 M-8.5 7 H8.5 M-3 7 V2 A3 3 0 0 1 3 2 V7",
    port: "M0 -5 V5 M-4 2 A4 4 0 0 0 4 2 M-2.5 -3.5 H2.5",
    fort: "M-2.6 -2.6 H2.6 V2.6 H-2.6 Z",
    star: "M0 -9 L2.6 -3 L9 -3 L4 1.4 L6 8 L0 4.2 L-6 8 L-4 1.4 L-9 -3 L-2.6 -3 Z",
    volcano: "M-7 5 L-2 -4 L-0.8 -2.4 L0.8 -2.4 L2 -4 L7 5 Z",
    dragon:
      "M0 -6 C4 -2 9 -3 12 -8 C11 -1 6 3 2 3.5 L0 9 L-2 3.5 C-6 3 -11 -1 -12 -8 C-9 -3 -4 -2 0 -6 Z",
    tower: "M0 -18 L3 4 H6 V8 H-6 V4 H-3 Z",
    vortex: "M0 0 m-1 0 a1 1 0 1 1 2 0 a2.5 2.5 0 1 1 -5 0 a4.5 4.5 0 1 1 9 0 a6.5 6.5 0 1 1 -13 0",
    nexus: "M-6 -7 L1 -1 L-2 1 L6 8 L-1 2 L2 0 Z",
    works: "M-5 4 V-2 L0 -6 L5 -2 V4 Z M-2 4 V0 H2 V4",
    hourglass: "M-4 -6 H4 L-4 6 H4 Z",
    site: "M0 -5 A5 5 0 1 1 0 5 A5 5 0 1 1 0 -5 Z M0 -1.5 A1.5 1.5 0 1 0 0 1.5 A1.5 1.5 0 1 0 0 -1.5 Z",
    pin: "M0 8 C-5 1 -6 -2 -6 -3.5 A6 6 0 0 1 6 -3.5 C6 -2 5 1 0 8 Z",
    city: "M-5 5 V-2 H-2 V-6 H2 V-2 H5 V5 Z",
    town: "M0 0 m-3 0 a3 3 0 1 0 6 0 a3 3 0 1 0 -6 0",
    sanctuary: "M0 -6.5 C5.5 -3 5.5 3 0 6.5 C-5.5 3 -5.5 -3 0 -6.5 Z M0 -4 V4",
    skycity: "M0 -6 L5.5 0 L0 6 L-5.5 0 Z",
    undercity: "M-5 -4.5 H5 L0 5.5 Z",
    tribal: "M0 -6 L6 5 H-6 Z M0 -1 V5",
    entrance: "M-5 6 V-1 A5 5 0 0 1 5 -1 V6 M-5 6 H5 M0 6 V0",
    ruin: "M-4.5 5 V-2 L-1.5 -5 V0 L2 -2.5 V5 Z",
  };
  labels.GLYPH = GLYPH;
  function add(o) {
    labelEntries.push(
      Object.assign(
        {
          pri: 50,
          cls: "lbl-region",
          size: 12,
          minS: 0,
          maxS: 99,
          realm: "all",
          dx: 0,
          dy: 0,
          angle: 0,
          offsets: null,
        },
        o,
      ),
    );
  }
  function glyph(o) {
    glyphs.push(Object.assign({ realm: "all", minS: 0, layer: null }, o));
  }
  labels.clear = function () {
    labelEntries = [];
    glyphs = [];
    labelGroup = glyphGroup = null;
  };
  labels.build = function (world, svgScreen) {
    glyphGroup = svgScreen.querySelector(".ly-glyphs");
    labelGroup = svgScreen.querySelector(".ly-labels");
    while (glyphGroup.firstChild) {
      glyphGroup.removeChild(glyphGroup.firstChild);
    }
    while (labelGroup.firstChild) {
      labelGroup.removeChild(labelGroup.firstChild);
    }
    labelEntries = [];
    glyphs = [];
    A9.kind().labels(world, { add, glyph });
    // map frame grid references (columns A–P, rows 1–10)
    for (let i = 0; i < 16; i++) {
      add({
        id: "gref-c" + i,
        text: "ABCDEFGHIJKLMNOP"[i],
        x: i * 128 + 64,
        y: -10,
        cls: "lbl-gref",
        size: 10,
        pri: 20,
        realm: "all",
        layer: "grid",
        frame: true,
      });
    }
    for (let j = 0; j < 10; j++) {
      add({
        id: "gref-r" + j,
        text: String(j + 1),
        x: -12,
        y: j * 128 + 68,
        cls: "lbl-gref",
        size: 10,
        pri: 20,
        realm: "all",
        layer: "grid",
        frame: true,
      });
    }

    // create DOM nodes
    const NS = "http://www.w3.org/2000/svg";
    glyphs.forEach((g) => {
      const n = document.createElementNS(NS, "g");
      n.setAttribute(
        "class",
        "glyph glyph-" + g.kind + (g.cls ? " " + g.cls : "") + (g.active ? " glyph-active" : ""),
      );
      n.setAttribute("data-key", g.key);
      n.setAttribute("data-id", g.id);
      n.setAttribute("tabindex", "-1");
      n.setAttribute("role", "img");
      n.setAttribute("aria-label", g.label || g.key);
      const p = document.createElementNS(NS, "path");
      p.setAttribute("d", GLYPH[g.kind]);
      n.appendChild(p);
      if (g.kind === "volcano" && g.active) {
        const c = document.createElementNS(NS, "circle");
        c.setAttribute("cx", 0);
        c.setAttribute("cy", -6.5);
        c.setAttribute("r", 1.8);
        c.setAttribute("class", "vent");
        n.appendChild(c);
      }
      const t = document.createElementNS(NS, "title");
      t.textContent = g.label || "";
      n.appendChild(t);
      glyphGroup.appendChild(n);
      g.node = n;
    });
    labelEntries.forEach((l) => {
      const n = document.createElementNS(NS, "text");
      n.setAttribute("class", "lbl " + l.cls);
      n.setAttribute("text-anchor", "middle");
      n.setAttribute("dominant-baseline", "middle");
      n.style.fontSize = l.size + "px";
      if (l.spacing) {
        n.style.letterSpacing = l.spacing * l.size + "px";
      }
      n.textContent = l.text;
      if (l.key) {
        n.setAttribute("data-key", l.key);
      }
      labelGroup.appendChild(n);
      l.node = n;
    });
  };
  function realmVisible(r, view) {
    if (r === "all") {
      return true;
    }
    if (r === "both") {
      return true;
    }
    const medium = A9.realms.mediumId();
    if (view === "overlap") {
      return r !== medium;
    }
    if (view === medium) {
      return r === medium || r === "both";
    }
    return r === view;
  }
  function screenPos(o) {
    let x = o.x,
      y = o.y,
      text = null,
      alpha = 1;
    if (o.dyn) {
      const p = o.dyn();
      if (!p) {
        return null;
      }
      x = p.x;
      y = p.y;
      text = p.text || null;
      if (p.alpha !== undefined) {
        alpha = p.alpha;
      }
    }
    const shownRealm = o.realm === "both" ? A9.render.view.realm : o.realm;
    if (o.roll || A9.realms.isWrapped(shownRealm)) {
      y = A9.render.mapY(A9.realms.wrapped(), y);
    }
    const s = A9.render.toScreen(x, y);
    return { x: s[0], y: s[1], text: text, alpha: alpha };
  }

  // ---------------- placement ----------------
  labels.place = function () {
    const v = A9.render.view,
      S = A9.render.size;
    const lay = A9.app.state.layers;
    const sRel = A9.render.zoomRel();
    const boxes = [];
    // glyphs first (always drawn when visible; they reserve space)
    const z = A9.render.zoomRel();
    glyphs.forEach((g) => {
      let on =
        realmVisible(g.realm, v.realm) &&
        (!g.layer || lay[g.layer] !== false) &&
        (!g.minS || z >= g.minS);
      if (g.realm === A9.realms.mediumId() && v.realm !== g.realm) {
        on = false;
      }
      const p = on ? screenPos(g) : null;
      if (!p || p.x < -20 || p.y < -20 || p.x > S.w + 20 || p.y > S.h + 20) {
        g.node.style.display = "none";
        g.vis = false;
        return;
      }
      g.node.style.display = "";
      g.node.setAttribute("transform", "translate(" + p.x.toFixed(1) + " " + p.y.toFixed(1) + ")");
      g.vis = true;
      boxes.push([p.x - 7, p.y - 7, p.x + 7, p.y + 7]);
    });
    const glyphBoxes = boxes.length;
    const vis = labelEntries.filter((l) => {
      let on =
        realmVisible(l.realm, v.realm) &&
        (!l.layer || lay[l.layer] !== false) &&
        z >= l.minS &&
        z <= l.maxS;
      if (l.layer === "grid") {
        on = on && lay.grid;
      }
      const mediumId = A9.realms.mediumId();
      if (
        v.realm === mediumId &&
        mediumId &&
        l.realm !== "both" &&
        l.realm !== "all" &&
        l.realm !== mediumId &&
        l.key !== mediumId &&
        l.cls.indexOf("lbl-continent") < 0
      ) {
        on = false;
      }
      if (!lay.labels && l.layer !== "grid") {
        on = false;
      }
      if (!on) {
        l.node.style.display = "none";
        l.vis = false;
      }
      return on;
    });
    vis.sort((a, b) => b.pri - a.pri);
    const scaleK = A9.clamp(Math.pow(sRel, 0.35), 0.85, 1.5);
    for (const l of vis) {
      const p = screenPos(l);
      if (!p) {
        l.node.style.display = "none";
        l.vis = false;
        continue;
      }
      const text = p.text !== null ? p.text : l.text;
      if (p.text !== null) {
        l.node.textContent = text;
      }
      const fs =
        l.size *
        (l.cls.indexOf("lbl-continent") >= 0 || l.cls.indexOf("lbl-nation") >= 0
          ? scaleK
          : Math.min(scaleK, 1.15));
      l.node.style.fontSize = fs.toFixed(1) + "px";
      if (l.spacing) {
        l.node.style.letterSpacing = (l.spacing * fs).toFixed(1) + "px";
      }
      const padding = A9.rules.geography && l.realm !== "surface" ? 8 : 0;
      const wEst = padding * 2 +
        text.length *
          fs *
          (l.cls.indexOf("lbl-continent") >= 0 || l.cls.indexOf("lbl-nation") >= 0 ? 0.72 : 0.5) +
        (l.spacing ? l.spacing * fs * text.length : 0);
      const hEst = fs * 1.15 + padding;
      let cands = l.offsets || [[0, 0]];
      if (l.site) {
        // Keep a point's name beside its symbol as the type grows with zoom.
        const side = wEst / 2 + 11;
        const above = hEst / 2 + 11;
        cands = [...cands, [side, 0], [-side, 0], [0, -above], [0, above],
          [side, -above], [-side, above], [side, above], [-side, -above]];
      }
      let placed = false;
      for (const off of cands) {
        const cx = p.x + off[0],
          cy = p.y + off[1];
        const ca = Math.abs(Math.cos(l.angle)),
          sa = Math.abs(Math.sin(l.angle));
        const bw = wEst * ca + hEst * sa,
          bh = wEst * sa + hEst * ca;
        const box = [cx - bw / 2, cy - bh / 2, cx + bw / 2, cy + bh / 2];
        if (l.site && (box[0] < 4 || box[1] < 4 || box[2] > S.w - 4 || box[3] > S.h - 4)) continue;
        if (box[2] < 0 || box[0] > S.w || box[3] < 0 || box[1] > S.h) {
          break;
        }
        // major names (continents, nations) only yield to other labels, never to point glyphs
        const against = l.pri >= 92 ? boxes.slice(glyphBoxes) : boxes;
        if (
          !l.frame &&
          against.some((b) => !(box[2] < b[0] || box[0] > b[2] || box[3] < b[1] || box[1] > b[3]))
        ) {
          continue;
        }
        boxes.push(box);
        l.node.setAttribute(
          "transform",
          "translate(" +
            cx.toFixed(1) +
            " " +
            cy.toFixed(1) +
            ")" +
            (l.angle ? " rotate(" + ((l.angle * 180) / Math.PI).toFixed(1) + ")" : ""),
        );
        l.node.setAttribute("x", 0);
        l.node.setAttribute("y", 0);
        l.node.style.display = "";
        l.node.style.opacity = p.alpha;
        l.vis = true;
        l.off = off;
        placed = true;
        break;
      }
      if (!placed) {
        l.node.style.display = "none";
        l.vis = false;
      }
    }
    labels.lastPlace = performance.now();
  };

  // moving things: reposition without re-running collision every frame
  labels.dynamic = function (now) {
    glyphs.forEach((g) => {
      if (!g.dyn || !g.vis) {
        return;
      }
      const p = screenPos(g);
      if (!p) {
        return;
      }
      g.node.setAttribute("transform", "translate(" + p.x.toFixed(1) + " " + p.y.toFixed(1) + ")");
      g.node.style.opacity = p.alpha;
    });
    labelEntries.forEach((l) => {
      if (!l.dyn || !l.vis) {
        return;
      }
      const p = screenPos(l);
      if (!p) {
        return;
      }
      const off = l.off || [0, 0];
      l.node.setAttribute(
        "transform",
        "translate(" + (p.x + off[0]).toFixed(1) + " " + (p.y + off[1]).toFixed(1) + ")",
      );
      if (p.text) {
        l.node.textContent = p.text;
      }
    });
    if (A9.sim.playing && now - (labels.lastPlace || 0) > 700) {
      labels.place();
    }
  };
  labels.all = () => labelEntries;
  labels.glyphs = () => glyphs;
  A9.labels = labels;
})((window.A9 = window.A9 || {}));
