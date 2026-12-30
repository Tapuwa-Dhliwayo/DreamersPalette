import { drawProjectionOverlay } from "./projectionOverlay.js";
import { drawChartAreas } from "./chartAreas.js";

/* renderer — composes realm rasters, moving sprites, the aerial layer and
 * effects onto the main canvas each frame, and maintains the SVG overlay
 * (zones, routes, glyphs, labels) in sync with the view. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const NS = "http://www.w3.org/2000/svg";
  const renderer = {};
  renderer.view = { s: 0.6, ox: 0, oy: 0, realm: null, roll: false };
  renderer.fx = []; // transient effects
  renderer.tiles = {};
  let canvas,
    ctx,
    svg,
    gWorld,
    gScreen,
    dpr = 1;
  let rasters = null; // { <realm id>: raster, medium: raster }
  let isOverlayDirty = true;
  const el = (tag, attrs, parent) => {
    const e = document.createElementNS(NS, tag);
    if (attrs) {
      for (const k in attrs) {
        e.setAttribute(k, attrs[k]);
      }
    }
    if (parent) {
      parent.appendChild(e);
    }
    return e;
  };
  renderer.el = el;
  renderer.init = function (canvasEl, svgEl) {
    canvas = canvasEl;
    ctx = canvas.getContext("2d");
    svg = svgEl;
    gWorld = el("g", { id: "ov-world" }, svg);
    gScreen = el("g", { id: "ov-screen" }, svg);
    renderer.resize();
  };
  renderer.dispose = function () {
    clearTimeout(settleTimer);
    gWorld?.remove();
    gScreen?.remove();
    canvas = ctx = svg = gWorld = gScreen = null;
    renderer.fx.length = 0;
    renderer.tiles = {};
    renderer.view = { s: 0.6, ox: 0, oy: 0, realm: null, roll: false };
    renderer.setRasters(null);
    A9.labels.clear();
    Object.assign(baseCache, { under: null, over: null, key: "", tile: null });
    for (const layer of Object.keys(L)) {
      delete L[layer];
    }
    renderer.requestFrame();
  };
  renderer.resize = function () {
    const r = canvas.parentElement.getBoundingClientRect();
    dpr = Math.min(2, window.devicePixelRatio || 1);
    canvas.width = Math.max(1, Math.round(r.width * dpr));
    canvas.height = Math.max(1, Math.round(r.height * dpr));
    canvas.style.width = r.width + "px";
    canvas.style.height = r.height + "px";
    svg.setAttribute("width", r.width);
    svg.setAttribute("height", r.height);
    renderer.size = { w: r.width, h: r.height };
    isOverlayDirty = true;
  };
  let rasterVersion = 0;
  renderer.setRasters = function (r) {
    rasters = r;
    rasterVersion++;
    isOverlayDirty = true;
  };
  renderer.getRasters = () => rasters;

  // ---------- coordinate helpers ----------
  renderer.mapY = function (realm, y) {
    // seam-centred roll for the realm that wraps top to bottom
    if (renderer.view.roll && A9.realms.isWrapped(realm)) {
      return (((y + H / 2) % H) + H) % H;
    }
    return y;
  };
  renderer.toScreen = (x, y) => [
    x * renderer.view.s + renderer.view.ox,
    y * renderer.view.s + renderer.view.oy,
  ];
  renderer.toWorld = (sx, sy) => [
    (sx - renderer.view.ox) / renderer.view.s,
    (sy - renderer.view.oy) / renderer.view.s,
  ];
  renderer.unroll = function (realm, y) {
    if (renderer.view.roll && A9.realms.isWrapped(realm)) {
      return (((y - H / 2) % H) + H) % H;
    }
    return y;
  };
  renderer.fit = function () {
    const m = 20;
    const contain = Math.min((renderer.size.w - m * 2) / W, (renderer.size.h - m * 2) / H);
    let s = contain;
    // portrait phones: fill most of the height and pan sideways rather than show a postage stamp
    if (renderer.size.h > renderer.size.w * 1.2) {
      s = Math.min((renderer.size.h - 170) / H, (renderer.size.w * 2.3) / W);
    }
    renderer.view.s = s;
    renderer.view.ox = (renderer.size.w - W * s) / 2;
    renderer.view.oy = (renderer.size.h - H * s) / 2;
    renderer.minS = contain * 0.8;
    renderer.fitS = s;
    isOverlayDirty = true;
  };
  renderer.fitSky = function (world, realm) {
    renderer.fit();
    if (!world?.[realm]) return;
    const bounds = [Infinity, Infinity, -Infinity, -Infinity];
    const include = (left, top, right, bottom) => {
      bounds[0] = Math.min(bounds[0], left);
      bounds[1] = Math.min(bounds[1], top);
      bounds[2] = Math.max(bounds[2], right);
      bounds[3] = Math.max(bounds[3], bottom);
    };
    for (const region of Object.values(world[realm].stats.byId)) {
      if (region.cells > 0) {
        include(region.minX, region.minY, region.maxX, region.maxY);
      }
    }
    for (const island of world.islands) {
      if (island.realm !== realm) continue;
      const { x, y } = island.home;
      const [left, top, right, bottom] = island.L.bbox;
      include(x + left, y + top, x + right, y + bottom);
    }
    for (const aerial of world.aerials) {
      if (aerial.realm !== realm) continue;
      for (const [x, y] of aerial.route) {
        include(x - 50, y - 50, x + 50, y + 50);
      }
    }
    if (!bounds.every(Number.isFinite)) return;
    const [left, top, right, bottom] = bounds;
    const scale = Math.min(
      renderer.fitS * 3,
      (renderer.size.w * 0.82) / Math.max(1, right - left),
      (renderer.size.h * 0.76) / Math.max(1, bottom - top),
    );
    if (scale > renderer.fitS) renderer.flyTo((left + right) / 2, (top + bottom) / 2, scale);
  };
  renderer.zoomAt = function (sx, sy, f) {
    const v = renderer.view;
    const ns = A9.clamp(v.s * f, renderer.minS || 0.2, 14);
    const k = ns / v.s;
    v.ox = sx - (sx - v.ox) * k;
    v.oy = sy - (sy - v.oy) * k;
    v.s = ns;
    renderer.clampView();
    isOverlayDirty = true;
  };
  renderer.pan = function (dx, dy) {
    renderer.view.ox += dx;
    renderer.view.oy += dy;
    renderer.clampView();
    isOverlayDirty = true;
  };
  renderer.clampView = function () {
    const v = renderer.view,
      S = renderer.size;
    const mw = W * v.s,
      mh = H * v.s;
    const padX = S.w * 0.4,
      padY = S.h * 0.4;
    v.ox =
      mw < S.w ? A9.clamp(v.ox, -padX, S.w - mw + padX) : A9.clamp(v.ox, S.w - mw - padX, padX);
    v.oy =
      mh < S.h ? A9.clamp(v.oy, -padY, S.h - mh + padY) : A9.clamp(v.oy, S.h - mh - padY, padY);
  };
  renderer.flyTo = function (x, y, s) {
    const v = renderer.view;
    const target = s || Math.max(v.s, (renderer.minS || 0.5) * 2.2);
    v.s = target;
    v.ox = renderer.size.w / 2 - x * target;
    v.oy = renderer.size.h / 2 - y * target;
    renderer.clampView();
    isOverlayDirty = true;
  };
  renderer.visibleRect = function () {
    const a = renderer.toWorld(0, 0),
      b = renderer.toWorld(renderer.size.w, renderer.size.h);
    return [a[0], a[1], b[0], b[1]];
  };
  let redraw = true;
  renderer.markDirty = () => {
    isOverlayDirty = true;
    redraw = true;
  };
  renderer.requestFrame = () => {
    redraw = true;
  };
  // draw only when something changed: idle frames would otherwise steal time from generation
  renderer.needsFrame = () =>
    redraw ||
    isOverlayDirty ||
    renderer.fx.length > 0 ||
    A9.sim.playing ||
    (A9.sim.forceAnimate || 0) > performance.now();
  renderer.zoomRel = () => renderer.view.s / (renderer.fitS || renderer.view.s);

  // ---------- drawing helpers ----------
  function drawCanvasWorld(c, x0, y0, wW, hW, alpha) {
    if (!c) {
      return;
    }
    if (alpha !== undefined) {
      ctx.globalAlpha = alpha;
    }
    ctx.drawImage(c, x0, y0, wW, hW);
    ctx.globalAlpha = 1;
  }
  function drawRolled(c, alpha) {
    if (!c) {
      return;
    }
    if (!renderer.view.roll) {
      return drawCanvasWorld(c, 0, 0, W, H, alpha);
    }
    const h2 = c.height / 2;
    ctx.globalAlpha = alpha === undefined ? 1 : alpha;
    ctx.drawImage(c, 0, h2, c.width, c.height - h2, 0, 0, W, H / 2);
    ctx.drawImage(c, 0, 0, c.width, h2, 0, H / 2, W, H / 2);
    ctx.globalAlpha = 1;
  }
  const tintCache = new WeakMap();
  function tinted(c, colour) {
    let m = tintCache.get(c);
    if (!m) {
      m = {};
      tintCache.set(c, m);
    }
    if (!m[colour]) {
      const t = document.createElement("canvas");
      t.width = c.width;
      t.height = c.height;
      const tc = t.getContext("2d");
      tc.drawImage(c, 0, 0);
      tc.globalCompositeOperation = "source-atop";
      tc.fillStyle = colour;
      tc.fillRect(0, 0, t.width, t.height);
      m[colour] = t;
    }
    return m[colour];
  }
  let cloud = null;
  function cloudSprite() {
    if (cloud) {
      return cloud;
    }
    cloud = document.createElement("canvas");
    cloud.width = cloud.height = 128;
    const c = cloud.getContext("2d");
    for (let i = 0; i < 7; i++) {
      const x = 30 + Math.random() * 68,
        y = 44 + Math.random() * 40,
        r = 18 + Math.random() * 22;
      const g = c.createRadialGradient(x, y, 0, x, y, r);
      g.addColorStop(0, "rgba(255,255,255,0.55)");
      g.addColorStop(1, "rgba(255,255,255,0)");
      c.fillStyle = g;
      c.beginPath();
      c.arc(x, y, r, 0, Math.PI * 2);
      c.fill();
    }
    return cloud;
  }
  let curtain = null;
  function curtainSprite() {
    if (curtain) {
      return curtain;
    }
    curtain = document.createElement("canvas");
    curtain.width = 4;
    curtain.height = 256;
    const c = curtain.getContext("2d");
    const g = c.createLinearGradient(0, 0, 0, 256);
    g.addColorStop(0, "rgba(255,255,255,0)");
    g.addColorStop(0.55, "rgba(255,255,255,0.35)");
    g.addColorStop(0.9, "rgba(255,255,255,0.9)");
    g.addColorStop(1, "rgba(255,255,255,0)");
    c.fillStyle = g;
    c.fillRect(0, 0, 4, 256);
    return curtain;
  }
  const curtainTint = {};
  function curtainColour(col) {
    if (!curtainTint[col]) {
      curtainTint[col] = tinted(curtainSprite(), col);
    }
    return curtainTint[col];
  }

  // ---------- frame ----------
  renderer.frame = function (now) {
    const S = renderer.size;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.fillStyle = getComputedStyle(document.body).getPropertyValue("--map-bg") || "#06101a";
    ctx.fillRect(0, 0, S.w, S.h);
    const world = A9.app && A9.app.world;
    if (!rasters || !world) {
      return;
    }
    const v = renderer.view;
    ctx.setTransform(dpr * v.s, 0, 0, dpr * v.s, dpr * v.ox, dpr * v.oy);
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = "high";
    const realm = v.realm;
    const L = A9.app.state.layers;
    const sim = A9.sim;

    // still layers come from the base cache; moving ones are drawn every frame
    const seasons = A9.world.features && A9.world.features.seasons;
    const winterAlpha = seasons && realm === seasons.realm ? winterOverlayAlpha(L, sim) : 0;
    updateBaseCache(realm, L, winterAlpha);
    blitBase(baseCache.under);
    drawMovers(world, realm, L, now);
    if (A9.rules.topology) drawProjectionOverlay(ctx, A9, world, v, L);
    if (A9.kind().drawDynamic) {
      A9.kind().drawDynamic(ctx, now, v);
    }

    // sky-state light over the map (illustrative)
    drawSkyTint(realm);
    if (L.aerial) {
      drawAerials(world, realm, now);
    }
    drawFx(now);

    // neatline
    ctx.lineWidth = 2 / v.s;
    ctx.strokeStyle = "rgba(214,200,160,0.55)";
    ctx.strokeRect(0, 0, W, H);
    ctx.lineWidth = 1 / v.s;
    ctx.strokeStyle = "rgba(214,200,160,0.25)";
    ctx.strokeRect(-6 / v.s, -6 / v.s, W + 12 / v.s, H + 12 / v.s);
    if (isOverlayDirty) {
      renderer.updateOverlay();
      isOverlayDirty = false;
    }
    renderer.updateDynamic(now);
    redraw = false;
  };
  // the islands that move: each realm shows its own; the overlap view tints them by realm,
  // and the medium view shows them as silhouettes over the currents
  function drawMovers(world, realm, L, now) {
    if (A9.realms.has(realm)) {
      drawIslands(world, realm, 1, null);
      const surface = A9.realms.get(realm);
      if (L.projection && surface.layer === "Surface") {
        const sky = A9.realms.list().find(other => other.space === surface.space && other.layer === "Sky");
        if (sky) {
          const above = rasters[sky.id]?.land;
          if (above) {
            ctx.save();
            ctx.globalAlpha = 0.38;
            if (A9.realms.isWrapped(realm) && renderer.view.roll) drawRolled(above);
            else drawCanvasWorld(above, 0, 0, W, H);
            ctx.restore();
          }
          drawIslands(world, sky.id, 0.52, true, true);
        }
      }
      return;
    }
    switch (realm) {
      case "overlap":
        drawIslands(world, null, 0.7, true);
        break;
      case A9.realms.mediumId():
        if (L.currents) {
          drawCurrents(world, now);
        }
        blitBase(baseCache.over, 0.9);
        drawIslands(world, null, 0.6, true, true);
        break;
      default:
        break;
    }
  }
  // the colour a realm's land and moving islands take in the overlap and medium views
  const TINTS = {
    gold: "rgba(242,207,115,0.35)",
    violet: "rgba(176,140,255,0.38)",
    teal: "rgba(96,200,190,0.36)",
    ember: "rgba(240,140,96,0.36)",
  };
  const SILHOUETTE_TINTS = {
    gold: "rgba(246,214,130,0.75)",
    violet: "rgba(196,160,250,0.75)",
    teal: "rgba(130,214,204,0.75)",
    ember: "rgba(244,170,130,0.75)",
  };
  // ---------- base-layer cache ----------
  // A realm's still layers (neatline shadow, water, land, rivers, detail tile, tints, the
  // seasonal overlay) are drawn into screen-sized caches only when what they show changes;
  // each frame copies them in one unscaled blit. Redrawing them costs far more than the
  // blit, mostly in high-quality image smoothing, so while the view is moving the cache is
  // redrawn at low quality and once the view has been still for SETTLE_MS it is redrawn
  // crisply. In the medium view the animated currents sit between water and land, so
  // the land goes into a second cache drawn over them.
  const SETTLE_MS = 150;
  const baseCache = { under: null, over: null, key: "", tile: null };
  let lastMotionKey = "",
    lastMotionAt = 0,
    settleTimer = null;
  // the seasonal overlay alpha, in 50 steps so a playing simulation rarely redraws the cache
  function winterOverlayAlpha(L, sim) {
    const seasons = A9.world.features.seasons;
    if (!L.season || !rasters[seasons.realm].winter) {
      return 0;
    }
    const w = Math.round(sim.winterAmount(seasons.realm) * 50) / 50;
    return w > 0.01 ? w * 0.75 : 0;
  }
  function sizedCache(c) {
    if (c && c.width === canvas.width && c.height === canvas.height) {
      return c;
    }
    const fresh = document.createElement("canvas");
    fresh.width = canvas.width;
    fresh.height = canvas.height;
    return fresh;
  }
  function updateBaseCache(realm, L, winterAlpha) {
    const v = renderer.view;
    const now = performance.now();
    const motionKey = [v.s, v.ox, v.oy, v.roll, canvas.width, canvas.height].join("|");
    if (motionKey !== lastMotionKey) {
      lastMotionKey = motionKey;
      lastMotionAt = now;
    }
    const isCrisp = now - lastMotionAt >= SETTLE_MS;
    const key = [realm, motionKey, rasterVersion, JSON.stringify(L), winterAlpha, isCrisp].join(
      "|",
    );
    const tile = renderer.tiles[realm] || null;
    if (key === baseCache.key && tile === baseCache.tile) {
      return;
    }
    baseCache.key = key;
    baseCache.tile = tile;
    if (!isCrisp) {
      clearTimeout(settleTimer);
      settleTimer = setTimeout(renderer.requestFrame, SETTLE_MS);
    }
    baseCache.under = sizedCache(baseCache.under);
    baseCache.over = realm === A9.realms.mediumId() ? sizedCache(baseCache.over) : null;
    const frameCtx = ctx;
    try {
      ctx = startCache(baseCache.under, isCrisp);
      drawBaseUnder(realm, L, winterAlpha);
      if (baseCache.over) {
        ctx = startCache(baseCache.over, isCrisp);
        // opaque here; the frame applies its 0.9 alpha in one compositing step as before
        drawCanvasWorld(rasters.medium.land, 0, 0, W, H);
      }
    } finally {
      ctx = frameCtx;
    }
  }
  function startCache(cache, isCrisp) {
    const v = renderer.view;
    const c = cache.getContext("2d");
    c.setTransform(1, 0, 0, 1, 0, 0);
    c.clearRect(0, 0, cache.width, cache.height);
    c.setTransform(dpr * v.s, 0, 0, dpr * v.s, dpr * v.ox, dpr * v.oy);
    c.imageSmoothingEnabled = true;
    c.imageSmoothingQuality = isCrisp ? "high" : "low";
    return c;
  }
  function drawBaseUnder(realm, L, winterAlpha) {
    const v = renderer.view;
    // neatline shadow
    ctx.fillStyle = "rgba(0,0,0,0.35)";
    ctx.fillRect(6 / v.s, 8 / v.s, W, H);
    if (A9.realms.has(realm)) {
      drawRealmBase(realm, L, winterAlpha);
      return;
    }
    switch (realm) {
      case "overlap":
        drawOverlapBase();
        break;
      case A9.realms.mediumId():
        drawCanvasWorld(rasters.medium.water, 0, 0, W, H);
        break;
      default:
        if (A9.kind().drawBase) {
          A9.kind().drawBase(ctx, renderer.view);
        } else if (rasters[realm]) {
          // a generated world's single realm
          drawSurface(realm, L, rasters[realm], false);
        }
    }
  }
  // water, land, rivers and any detail tile of a realm; a wrapped realm is drawn rolled
  function drawSurface(realm, L, raster, wrapped) {
    const v = renderer.view;
    const draw = wrapped ? drawRolled : (canvasEl) => drawCanvasWorld(canvasEl, 0, 0, W, H);
    const areas = A9.app.world.chartAreas?.[realm] || A9.realms.get(realm)?.chartAreas;
    const tile = !(wrapped && v.roll) && renderer.tiles[realm];
    draw(raster.water);
    // Both levels of water sit behind chart markings. The land mask and coast
    // ink then cover them, including when a high-resolution tile arrives.
    if (areas?.length) {
      if (tile) drawTile(tile.water, tile.rect);
      drawChartAreas(ctx, A9, realm, areas, "water", v.s);
    }
    draw(raster.land);
    if (L.rivers) {
      draw(raster.rivers);
    }
    if (tile) {
      if (!areas?.length) drawTile(tile.water, tile.rect);
      drawTile(tile.land, tile.rect);
    }
    if (areas?.length) drawChartAreas(ctx, A9, realm, areas, "land", v.s);
  }
  function drawRealmBase(realm, L, winterAlpha) {
    drawSurface(realm, L, rasters[realm], A9.realms.isWrapped(realm));
    if (winterAlpha) {
      drawCanvasWorld(rasters[realm].winter, 0, 0, W, H, winterAlpha);
    }
  }
  // every realm's land over the shared water, each tinted by its realm's tone
  function drawOverlapBase() {
    drawCanvasWorld(rasters.medium.water, 0, 0, W, H);
    A9.realms.ids().forEach((realm, i) => {
      const tinted_ = tinted(rasters[realm].land, TINTS[A9.realms.tone(realm)]);
      const alpha = i === 0 ? 0.78 : 0.62;
      if (A9.realms.isWrapped(realm)) {
        drawRolled(tinted_, alpha);
      } else {
        drawCanvasWorld(tinted_, 0, 0, W, H, alpha);
      }
    });
  }
  // copies a cache onto the frame at device pixels, then restores the world transform
  function blitBase(cache, alpha) {
    if (!cache) {
      return;
    }
    const v = renderer.view;
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.globalAlpha = alpha === undefined ? 1 : alpha;
    ctx.drawImage(cache, 0, 0);
    ctx.globalAlpha = 1;
    ctx.setTransform(dpr * v.s, 0, 0, dpr * v.s, dpr * v.ox, dpr * v.oy);
  }
  function drawTile(layer, r) {
    ctx.drawImage(layer, r[0], r[1], r[2] - r[0], r[3] - r[1]);
  }
  // islands of one realm (`realm`), or of every realm tinted by their own (`realm` null)
  function drawIslands(world, realm, alpha, tintByRealm, silhouette) {
    const t = A9.sim.time;
    const vr = renderer.visibleRect();
    for (const o of world.islands) {
      if (!o.sprite || (realm && o.realm !== realm)) {
        continue;
      }
      const tone = A9.realms.tone(o.realm);
      const tint = tintByRealm ? (silhouette ? SILHOUETTE_TINTS : TINTS)[tone] : null;
      const p = A9.sim.islandPos(o, t);
      const s = o.sprite;
      const a = alpha * p.alpha;
      if (a <= 0.01) {
        continue;
      }
      const y = renderer.mapY(o.realm, p.y);
      const x0 = p.x + s.x0,
        y0 = y + s.y0,
        ww = s.w * s.px,
        hh = s.h * s.px;
      if (x0 > vr[2] || y0 > vr[3] || x0 + ww < vr[0] || y0 + hh < vr[1]) {
        continue;
      } // off-screen
      if (o.behaviour === "phase" && !silhouette && A9.app.state.layers.unstable) {
        // stale chart: where it was last seen
        const lc = A9.sim.lastCharted(o);
        if (lc && (lc.x !== p.x || lc.y !== p.y)) {
          ctx.save();
          ctx.globalAlpha = 0.45 * alpha;
          ctx.strokeStyle = "rgba(125,255,230,0.8)";
          ctx.lineWidth = 1 / renderer.view.s;
          ctx.setLineDash([3 / renderer.view.s, 4 / renderer.view.s]);
          ctx.beginPath();
          ctx.arc(lc.x, renderer.mapY(o.realm, lc.y), (o.L.size || 8) * 1.1, 0, Math.PI * 2);
          ctx.stroke();
          ctx.restore();
        }
      }
      if (silhouette) {
        drawCanvasWorld(tinted(s.sil, tint), x0, y0, ww, hh, a * 0.8);
        continue;
      }
      drawCanvasWorld(tint ? tinted(s.combo, tint) : s.combo, x0, y0, ww, hh, a);
      if (o.behaviour === "frozen") {
        // a faint stillness halo
        ctx.save();
        ctx.globalAlpha = 0.5 * alpha;
        ctx.strokeStyle = "rgba(240,220,160,0.8)";
        ctx.lineWidth = 1.2 / renderer.view.s;
        ctx.setLineDash([2 / renderer.view.s, 5 / renderer.view.s]);
        ctx.beginPath();
        ctx.arc(p.x, y, o.L.size * 1.9, 0, Math.PI * 2);
        ctx.stroke();
        ctx.beginPath();
        ctx.arc(p.x, y, o.L.size * 2.3, 0, Math.PI * 2);
        ctx.stroke();
        ctx.restore();
      }
    }
  }
  // aerial isles ride above their realm; the overlap view shows them fainter
  function drawAerials(world, realm, now) {
    world.aerials.forEach((aerial) => {
      if (realm === aerial.realm) {
        drawAerial(aerial, now, 1);
      } else if (realm === "overlap") {
        drawAerial(aerial, now, 0.75);
      }
    });
  }
  function drawAerial(aerial, now, alpha) {
    const v = renderer.view;
    const cl = cloudSprite();
    for (const f of aerial.isles) {
      if (!f.sprite) {
        continue;
      }
      const p = A9.sim.aerialPos(aerial, f);
      const s = f.sprite;
      const ww = s.w * s.px,
        hh = s.h * s.px;
      // ground shadow, offset by altitude (sun from the north-west)
      const off = 34 * f.alt;
      ctx.globalAlpha = 0.32 * alpha;
      ctx.drawImage(
        f.shadow,
        p.x + s.x0 + off - 20 * s.px,
        p.y + s.y0 + off * 1.2 - 20 * s.px,
        f.shadow.width * s.px,
        f.shadow.height * s.px,
      );
      ctx.globalAlpha = 0.5 * alpha;
      ctx.strokeStyle = "rgba(220,245,240,0.7)";
      ctx.lineWidth = 1 / v.s;
      ctx.setLineDash([2 / v.s, 4 / v.s]);
      ctx.beginPath();
      ctx.moveTo(p.x, p.y);
      ctx.lineTo(p.x + off, p.y + off * 1.2);
      ctx.stroke();
      ctx.setLineDash([]);
      ctx.globalAlpha = alpha;
      ctx.drawImage(f.under, p.x + s.x0 + 1.5, p.y + s.y0 + 5, ww, hh);
      ctx.drawImage(s.land, p.x + s.x0, p.y + s.y0, ww, hh);
      // high-cloud wisps drifting past
      const ph = (now / 9000 + f.u0 * 7) % 1;
      ctx.globalAlpha = 0.5 * alpha;
      ctx.drawImage(cl, p.x - 40 + ph * 30, p.y - 10, 70, 70);
      ctx.drawImage(cl, p.x + 8 - ph * 20, p.y - 36, 54, 54);
      ctx.globalAlpha = 1;
    }
  }
  function drawCurrents(world, now) {
    const v = renderer.view;
    ctx.save();
    const mood = A9.sim.mediumAgitation();
    ctx.lineWidth = (0.9 + mood * 0.8) / v.s;
    ctx.strokeStyle = "rgba(150,225,215," + (0.16 + mood * 0.2) + ")";
    ctx.setLineDash([10 / v.s, 14 / v.s]);
    const off = (-(now / 60) * (1 + mood * 2)) / v.s;
    for (const c of world.medium.currents) {
      ctx.lineDashOffset = off * c.speed;
      ctx.beginPath();
      c.pts.forEach((p, i) => (i ? ctx.lineTo(p[0], p[1]) : ctx.moveTo(p[0], p[1])));
      ctx.stroke();
    }
    ctx.restore();
  }
  // the light the suns and moons put over a realm (illustrative); the medium has none
  function drawSkyTint(realm) {
    if (realm === A9.realms.mediumId() || !A9.world.calendar) {
      return;
    }
    const shown = realm === "overlap" ? A9.realms.first() : realm;
    const summer = A9.sim.hasSun(shown, "summer"),
      winter = A9.sim.hasSun(shown, "winter");
    ctx.save();
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    const S = renderer.size;
    if (!summer && winter) {
      ctx.globalCompositeOperation = "multiply";
      ctx.fillStyle = "rgba(200,150,160,0.32)";
      ctx.fillRect(0, 0, S.w, S.h);
    } else if (!summer && !winter) {
      ctx.globalCompositeOperation = "multiply";
      ctx.fillStyle = "rgba(120,130,170,0.4)";
      ctx.fillRect(0, 0, S.w, S.h);
    } else if (summer) {
      ctx.globalCompositeOperation = "soft-light";
      ctx.fillStyle = "rgba(255,220,150,0.18)";
      ctx.fillRect(0, 0, S.w, S.h);
    }
    ctx.globalCompositeOperation = "source-over";
    if (A9.sim.effectActive("vignette", shown)) {
      const g = ctx.createRadialGradient(
        S.w / 2,
        S.h / 2,
        Math.min(S.w, S.h) * 0.25,
        S.w / 2,
        S.h / 2,
        Math.max(S.w, S.h) * 0.75,
      );
      g.addColorStop(0, "rgba(0,0,0,0)");
      g.addColorStop(1, "rgba(0,0,8,0.55)");
      ctx.fillStyle = g;
      ctx.fillRect(0, 0, S.w, S.h);
    }
    if (A9.sim.effectActive("mediumGlow", shown)) {
      ctx.globalCompositeOperation = "screen";
      ctx.fillStyle = "rgba(70,140,160,0.12)";
      ctx.fillRect(0, 0, S.w, S.h);
    }
    ctx.restore();
  }

  // ---------- transient effects ----------
  renderer.addFx = function (fx) {
    fx.t0 = performance.now();
    renderer.fx.push(fx);
  };
  function drawFx(now) {
    const v = renderer.view;
    renderer.fx = renderer.fx.filter((f) => now - f.t0 < f.dur);
    for (const f of renderer.fx) {
      const t = (now - f.t0) / f.dur;
      const env = Math.sin(Math.PI * Math.min(1, t));
      if (f.type === "aurora") {
        drawAurora(now, env * (f.intensity || 1), f.palette);
      } else if (f.type === "local") {
        drawLocalAurora(f, now, env);
      } else if (f.type === "moonfall") {
        drawMoonfall(f, env);
      }
    }
    // Nexus tears are part of the simulation (persist while open)
    if (A9.app.state.layers.nexus) {
      for (const n of A9.sim.activeTears(v.realm)) {
        drawTear(n, now);
      }
    }
  }
  function drawAurora(now, k, palette) {
    if (k <= 0.01) {
      return;
    }
    const S = renderer.size;
    ctx.save();
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.globalCompositeOperation = "lighter";
    const cols = palette || ["#5dffe0", "#9b7dff", "#f4da78"];
    const step = 11;
    for (let b = 0; b < cols.length; b++) {
      const img = curtainColour(cols[b]);
      const base = S.h * (0.16 + b * 0.09);
      const amp = S.h * 0.08;
      for (let x = -step; x < S.w + step; x += step) {
        const ph = (x / S.w) * 6.28 * (1.2 + b * 0.35) + now / (1800 + b * 700);
        const y = base + amp * Math.sin(ph) + amp * 0.5 * Math.sin(ph * 2.3 + b);
        const hgt = S.h * (0.14 + 0.08 * Math.sin(ph * 1.7 + now / 900));
        const a = k * (0.22 + 0.2 * Math.sin(x * 0.05 + now / 300 + b)) * (b === 2 ? 0.5 : 1);
        if (a <= 0) {
          continue;
        }
        ctx.globalAlpha = Math.min(1, a);
        ctx.drawImage(img, x, y - hgt, step + 1, hgt);
      }
    }
    ctx.restore();
  }
  function drawLocalAurora(f, now, env) {
    const v = renderer.view;
    const img = curtainColour(f.colour || "#7dffe6");
    ctx.save();
    ctx.globalCompositeOperation = "lighter";
    const y0 = renderer.mapY(f.realm, f.y);
    const n = 26;
    for (let i = 0; i < n; i++) {
      const a = (i / n) * Math.PI * 2;
      const r = f.r * (1 + 0.15 * Math.sin(a * 3 + now / 300));
      const x = f.x + Math.cos(a) * r,
        y = y0 + Math.sin(a) * r * 0.6;
      const hgt = f.r * (0.8 + 0.4 * Math.sin(a * 5 + now / 200));
      ctx.globalAlpha = env * 0.55;
      ctx.drawImage(img, x - 2 / v.s, y - hgt, 5 / v.s + f.r * 0.12, hgt);
    }
    ctx.restore();
  }
  function drawMoonfall(f, env) {
    const S = renderer.size;
    ctx.save();
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    const r = Math.min(S.w, S.h) * (0.28 + 0.12 * env);
    const x = S.w * 0.72,
      y = S.h * 0.1 + r * 0.2;
    ctx.globalAlpha = 0.55 * env;
    const g = ctx.createRadialGradient(x - r * 0.3, y - r * 0.3, r * 0.1, x, y, r);
    g.addColorStop(0, "#fff7e2");
    g.addColorStop(0.7, "#cfc6b4");
    g.addColorStop(1, "rgba(150,140,130,0)");
    ctx.fillStyle = g;
    ctx.beginPath();
    ctx.arc(x, y, r, 0, Math.PI * 2);
    ctx.fill();
    ctx.globalCompositeOperation = "lighter";
    ctx.globalAlpha = 0.35 * env;
    ctx.strokeStyle = "#8affea";
    ctx.lineWidth = 10;
    ctx.beginPath();
    ctx.arc(x, y, r * 1.02, 0, Math.PI * 2);
    ctx.stroke();
    ctx.restore();
  }
  function drawTear(n, now) {
    const v = renderer.view;
    const t = n.age;
    const env = Math.sin(Math.PI * A9.clamp(t, 0, 1));
    const y0 = renderer.mapY(n.realm, n.y);
    ctx.save();
    ctx.translate(n.x, y0);
    // darkening beneath the tear
    const g = ctx.createRadialGradient(0, 0, 0, 0, 0, n.r * 1.3);
    g.addColorStop(0, "rgba(10,0,6," + 0.55 * env + ")");
    g.addColorStop(1, "rgba(10,0,6,0)");
    ctx.fillStyle = g;
    ctx.beginPath();
    ctx.arc(0, 0, n.r * 1.3, 0, Math.PI * 2);
    ctx.fill();
    // shock rings
    for (let q = 0; q < 3; q++) {
      const rr = n.r * ((t * 1.6 + q / 3) % 1) * 1.4;
      ctx.strokeStyle = "rgba(255,110,100," + 0.5 * env * (1 - rr / (n.r * 1.4)) + ")";
      ctx.lineWidth = 1.5 / v.s;
      ctx.beginPath();
      ctx.arc(0, 0, rr, 0, Math.PI * 2);
      ctx.stroke();
    }
    // jagged fracture (re-jittered each frame: violent, not seamless)
    const flick = 0.75 + 0.25 * Math.sin(now / 37 + n.x);
    const jag = n.path.map((p) => [
      p[0] * env + (Math.random() - 0.5) * 2.5,
      p[1] * env + (Math.random() - 0.5) * 2.5,
    ]);
    const stroke = (w, c) => {
      ctx.lineWidth = w / v.s;
      ctx.strokeStyle = c;
      ctx.beginPath();
      jag.forEach((p, i) => (i ? ctx.lineTo(p[0], p[1]) : ctx.moveTo(p[0], p[1])));
      ctx.stroke();
    };
    ctx.lineJoin = "miter";
    ctx.globalCompositeOperation = "lighter";
    stroke(9, "rgba(255,40,60," + 0.25 * env * flick + ")");
    stroke(4, "rgba(255,90,200," + 0.55 * env * flick + ")");
    stroke(1.4, "rgba(255,255,255," + 0.95 * env + ")");
    ctx.restore();
  }

  // ---------- SVG overlay ----------
  const L = {}; // layer groups
  renderer.buildOverlay = function (world) {
    while (gWorld.firstChild) {
      gWorld.removeChild(gWorld.firstChild);
    }
    while (gScreen.firstChild) {
      gScreen.removeChild(gScreen.firstChild);
    }
    // defs
    const defs = el("defs", null, gWorld);
    const pat = el(
      "pattern",
      {
        id: "bridgePat",
        width: 9,
        height: 9,
        patternUnits: "userSpaceOnUse",
        patternTransform: "rotate(-12)",
      },
      defs,
    );
    el(
      "path",
      {
        d: "M1 9 L2 1 M5 9 L5.6 2 M8 9 L7.4 3",
        stroke: "rgba(170,230,190,0.55)",
        "stroke-width": 0.9,
        fill: "none",
      },
      pat,
    );
    const hat = el(
      "pattern",
      {
        id: "nexusPat",
        width: 10,
        height: 10,
        patternUnits: "userSpaceOnUse",
        patternTransform: "rotate(35)",
      },
      defs,
    );
    el("path", { d: "M0 5 H10", stroke: "rgba(255,110,110,0.32)", "stroke-width": 1 }, hat);
    const glow = el(
      "filter",
      { id: "selGlow", x: "-20%", y: "-20%", width: "140%", height: "140%" },
      defs,
    );
    el("feGaussianBlur", { stdDeviation: 3, result: "b" }, glow);
    const fm = el("feMerge", null, glow);
    el("feMergeNode", { in: "b" }, fm);
    el("feMergeNode", { in: "SourceGraphic" }, fm);
    const clip = el("clipPath", { id: "mapClip" }, defs);
    el("rect", { x: 0, y: 0, width: W, height: H }, clip);
    const gc = el("g", { "clip-path": "url(#mapClip)" }, gWorld);
    ["grid", "zones", "bridge", "nexus", "routes", "aerial", "rhumb", "select", "journey"].forEach(
      (n) => {
        L[n] = el("g", { class: "ly-" + n }, gc);
      },
    );
    ["glyphs", "labels", "dyn"].forEach((n) => {
      L[n] = el("g", { class: "ly-" + n }, gScreen);
    });
    renderer.overlayWorld = world;
    buildGrid();
    if (A9.kind().overlay) {
      A9.kind().overlay(world, L, el);
    }
    if (A9.rules.geography) drawGeography(world);
    A9.labels.build(world, gScreen);
    isOverlayDirty = true;
  };
  function drawGeography(world) {
    const layer = realm => el("g", {"data-realm": realm, "pointer-events": "none"}, L.routes);
    for (const realm of A9.realms.ids()) {
      const territory = world[realm]?.territory;
      if (!territory) continue;
      const group = layer(realm);
      for (const region of territory.footprints) {
        const line = el("path", { d: region.boundary, transform: "scale("+territory.px+")",
          fill:"none", stroke:region.biome === "forest" ? "#cbeea7" : "#f3cd93",
          "stroke-width":0.72, opacity:0.82 }, group);
        el("title", {}, line).textContent = A9.rules.entities[region.id].name;
      }
    }
    for (const network of world.routes) {
      const g = layer(network.realm);
      const sky = network.realm === "sky";
      const colour = sky ? "#ffdb96" : "#cbb6e9";
      const position = id => network.nodes[id];
      for (const [a,b] of network.edges) {
        const start = position(a), end = position(b);
        if (!start || !end) continue;
        const d = pathD([start,end]);
        el("path", {d, fill:"none", stroke:"#151322", "stroke-width":sky ? 4 : 10, opacity:.7}, g);
        el("path", {d, fill:"none", stroke:colour, "stroke-width":sky ? 2 : 3,
          "stroke-dasharray":sky ? "10 6" : "5 7", "stroke-linecap":"round"}, g);
      }
      for (const key of Object.keys(network.nodes)) {
        const [cx,cy] = position(key);
        el("circle", {cx,cy,r:5,fill:"#211b2d",stroke:colour,"stroke-width":2},g);
      }
    }
    for (const def of A9.anchors.landmasses) {
      if (def.chartReference) {
        const [cx,cy] = def.chartReference;
        const g = layer("sky");
        el("circle",{cx,cy,r:def.anchor.r+15,fill:"none",stroke:"#d8edf1","stroke-dasharray":"2 9","stroke-width":1.5},g);
      }
    }
    for (const f of world.sites) {
      const g = layer(f.realm);
      const host = world.features.settlements.find(t => t.id === f.host);
      const [x,y] = host ? [host.x,host.y] : f.at;
      el("circle",{cx:x,cy:y,r:9,stroke:"#9ee6ea",fill:"none","stroke-width":2},g);
    }
  }

  function meanY(pts) {
    let s = 0;
    pts.forEach((p) => {
      s += p[1];
    });
    return (s / Math.max(1, pts.length)).toFixed(0);
  }
  function pathD(pts, closed) {
    return (
      pts.map((p, i) => (i ? "L" : "M") + p[0].toFixed(1) + " " + p[1].toFixed(1)).join("") +
      (closed ? "Z" : "")
    );
  }
  renderer.pathD = pathD;
  function buildGrid() {
    const g = L.grid;
    let d = "";
    for (let x = 128; x < W; x += 128) {
      d += "M" + x + " 0V" + H;
    }
    for (let y = 128; y < H; y += 128) {
      d += "M0 " + y + "H" + W;
    }
    el("path", { d: d, class: "graticule" }, g);
  }

  // smooth blob around a set of points (stable-drift zones)
  function blob(points, pad, seed) {
    const hull = A9.convexHull(points);
    if (hull.length < 3) {
      const p = points[0];
      return A9.catmull(
        [
          [p[0] - pad, p[1]],
          [p[0], p[1] - pad],
          [p[0] + pad, p[1]],
          [p[0], p[1] + pad],
        ],
        true,
        8,
      );
    }
    const cx = hull.reduce((s, p) => s + p[0], 0) / hull.length,
      cy = hull.reduce((s, p) => s + p[1], 0) / hull.length;
    const n = new A9.Noise(seed);
    const out = hull.map((p) => {
      const dx = p[0] - cx,
        dy = p[1] - cy,
        l = Math.hypot(dx, dy) || 1;
      const k = pad * (1 + 0.12 * n.n2(p[0] / 50, p[1] / 50));
      return [p[0] + (dx / l) * k, p[1] + (dy / l) * k];
    });
    return A9.catmull(out, true, 10);
  }
  function zoneOf(world, filter, padExtra, seed) {
    const isl = world.islands.filter(filter);
    if (!isl.length) {
      return null;
    }
    const pts = [];
    isl.forEach((o) => {
      const r = (o.L.size || 8) + (o.drift ? o.drift.A : 0);
      for (let a = 0; a < 6; a++) {
        pts.push([o.home.x + Math.cos(a) * r, o.home.y + Math.sin(a) * r]);
      }
    });
    return blob(pts, padExtra, seed);
  }
  // data attributes that place an overlay item in a realm and let it roll with the seam
  const placed = (realm, cy) => ({
    "data-realm": realm,
    "data-roll": A9.realms.isWrapped(realm) ? "1" : "0",
    "data-cy": cy,
  });
  // Drift zones: the territory of a group of islands, or of one family of a group, drawn
  // as a blob around where its islands may wander. A zone is listed on the group or member.
  function zoneSpecs() {
    const specs = [];
    A9.anchors.landmasses.forEach((def) => {
      if (def.zone) {
        specs.push({
          key: def.id,
          entity: def.id,
          realm: def.realm,
          zone: def.zone,
          filter: (o) => o.group === def.id,
        });
      }
      (def.members || []).forEach((member) => {
        if (member.zone) {
          specs.push({
            key: member.family,
            entity: def.id,
            realm: def.realm,
            zone: member.zone,
            filter: (o) => o.family === member.family,
          });
        }
      });
    });
    return specs;
  }
  function buildZones(world) {
    const g = L.zones;
    world.zones = {};
    world.zoneInfo = {};
    zoneSpecs().forEach((spec) => {
      const pts = zoneOf(world, spec.filter, spec.zone.pad, spec.key);
      if (!pts) {
        return;
      }
      world.zones[spec.key] = pts;
      world.zoneInfo[spec.key] = { realm: spec.realm, entity: spec.entity };
      el(
        "path",
        {
          d: pathD(pts, true),
          class: "zone zone-" + (spec.zone.style || "solid"),
          style: "--zone:" + spec.zone.colour,
          "data-key": spec.key,
          ...placed(spec.realm, meanY(pts)),
        },
        g,
      );
    });
    world.islands
      .filter((o) => o.behaviour === "alternate")
      .forEach((island) => buildAlternation(island, g));
  }
  // an alternating island: its known positions and the track between them
  function buildAlternation(island, g) {
    const [a, b] = island.positions;
    // the track is drawn as two halves so each can roll independently
    const mx = (a.x + b.x) / 2,
      my = (a.y + b.y) / 2;
    el(
      "path",
      { d: "M" + a.x + " " + a.y + "L" + mx + " " + my, class: "alt-track", ...placed(island.realm, a.y) },
      g,
    );
    el(
      "path",
      { d: "M" + mx + " " + my + "L" + b.x + " " + b.y, class: "alt-track", ...placed(island.realm, b.y) },
      g,
    );
    [a, b].forEach((p, i) =>
      el(
        "circle",
        {
          cx: p.x,
          cy: p.y,
          r: island.L.size * 2.1,
          class: "alt-pos",
          "data-key": island.group,
          id: "altpos-" + i,
          ...placed(island.realm, p.y),
        },
        g,
      ),
    );
  }
  function buildRoutes(world) {
    const g = L.routes;
    ["trade", "military", "pirate"].forEach((kind) => {
      world.features.routes[kind].forEach((r) => {
        const p = el(
          "path",
          {
            d: pathD(r.pts),
            class: "route route-" + kind,
            "data-layer": kind,
            ...placed(r.realm, meanY(r.pts)),
          },
          g,
        );
        const t = el("title", null, p);
        t.textContent = r.label + " (proposed route)";
        if (r.wraps) {
          // show the wrapped half on the other side of the map too
          const shifted = r.pts.map((q) => [
            q[0] - W * Math.sign(r.pts[r.pts.length - 1][0] - W / 2),
            q[1],
          ]);
          el(
            "path",
            {
              d: pathD(shifted),
              class: "route route-" + kind,
              "data-realm": r.realm,
              "data-layer": kind,
            },
            g,
          );
        }
      });
    });
  }
  // the migration routes of aerial isles, with direction chevrons; a landmass that records
  // an `origin` shows the ghost of what the aerial isles broke from and its fall line
  function buildAerials(world) {
    const g = L.aerial;
    world.aerials.forEach((aerial) => {
      const r = aerial.route;
      el("path", { d: pathD(r, true), class: "aerial-route", "data-realm": aerial.realm }, g);
      for (let i = 0; i < 14; i++) {
        const p = A9.pointAlong(r, i / 14, true);
        const a = (p.ang * 180) / Math.PI;
        el(
          "path",
          {
            d: "M-6 -5 L2 0 L-6 5",
            class: "aerial-chev",
            transform:
              "translate(" + p.x.toFixed(1) + " " + p.y.toFixed(1) + ") rotate(" + a.toFixed(1) + ")",
            "data-realm": aerial.realm,
          },
          g,
        );
      }
      A9.anchors.landmasses
        .filter((def) => def.origin && def.origin.aerial === aerial.id)
        .forEach((def) => buildGhost(world, def, r, g));
    });
  }
  function buildGhost(world, def, route, g) {
    const fragments = world[def.realm].landmasses.find((Lm) => Lm.id === def.id);
    if (!fragments || !fragments.rim) {
      return;
    }
    const gg = el(
      "g",
      {
        class: "ghost",
        "data-realm": def.realm,
        "data-layer": def.origin.layer,
        "data-key": def.origin.entity,
      },
      g,
    );
    el("path", { d: pathD(fragments.rim, true), class: "ghost-rim" }, gg);
    // the route point nearest the fragments
    let best = null,
      bestDistance = 1e9;
    route.forEach((p) => {
      const d = Math.hypot(p[0] - fragments.anchor.x, p[1] - fragments.anchor.y);
      if (d < bestDistance) {
        bestDistance = d;
        best = p;
      }
    });
    if (best && bestDistance > 20) {
      el(
        "path",
        {
          d: "M" + best[0] + " " + best[1] + "L" + fragments.anchor.x + " " + fragments.anchor.y,
          class: "ghost-fall",
        },
        gg,
      );
    }
  }
  // portolan rhumb lines radiating from a landmark island: the old charts' centre of the world
  function buildRhumbs(world) {
    const g = L.rhumb;
    A9.anchors.landmasses
      .filter((def) => def.rhumb)
      .forEach((def) => {
        const t = world.islands.find((o) => o.group === def.id);
        if (!t) {
          return;
        }
        const spec = def.rhumb;
        const gg = el(
          "g",
          { class: "rhumbs", "data-layer": spec.layer, ...placed(def.realm, t.home.y) },
          g,
        );
        let d = "";
        for (let i = 0; i < spec.lines; i++) {
          const a = (i / spec.lines) * Math.PI * 2;
          d +=
            "M" +
            t.home.x +
            " " +
            t.home.y +
            "L" +
            (t.home.x + Math.cos(a) * spec.reach).toFixed(0) +
            " " +
            (t.home.y + Math.sin(a) * spec.reach).toFixed(0);
        }
        el("path", { d: d, class: "rhumb" }, gg);
        for (let ring = 1; ring <= spec.rings; ring++) {
          el("circle", { cx: t.home.x, cy: t.home.y, r: 60 * ring, class: "rhumb-ring" }, gg);
        }
      });
  }
  function buildNexus() {
    const g = L.nexus;
    A9.realms.ids().forEach((realm) => {
      A9.anchors.nexusZones(realm).forEach((z, i) => {
        const pts = [];
        const n = new A9.Noise("nexus" + realm + i);
        for (let k = 0; k < 28; k++) {
          const a = (k / 28) * Math.PI * 2;
          const r = z.r * (1 + 0.22 * n.n2(Math.cos(a) * 2, Math.sin(a) * 2));
          pts.push([z.x + Math.cos(a) * r, z.y + Math.sin(a) * r]);
        }
        el(
          "path",
          { d: pathD(pts, true), class: "nexus-zone", "data-key": "nexus", ...placed(realm, z.y) },
          g,
        );
      });
    });
  }
  // what the multi-realm kind draws in the overlay
  renderer.buildWorldOverlay = function (world) {
    buildZones(world);
    buildRoutes(world);
    buildAerials(world);
    buildRhumbs(world);
    buildNexus();
  };

  // The bridge: redrawn whenever the sky state changes (not a fixed ellipse)
  renderer.updateBridge = function () {
    if (!L.bridge || !A9.anchors.bridge) {
      return;
    }
    while (L.bridge.firstChild) {
      L.bridge.removeChild(L.bridge.firstChild);
    }
    const r = A9.sim.bridge();
    if (!r) {
      return;
    }
    const g = el(
      "g",
      {
        class: "bridge",
        "data-key": A9.anchors.bridge.entity,
        "data-realm": "both",
        "data-roll": A9.realms.wrapped() ? "1" : "0",
        "data-cy": r.y.toFixed(0),
      },
      L.bridge,
    );
    el("path", { d: pathD(r.pts, true), class: "bridge-fill" }, g);
    el("path", { d: pathD(r.pts, true), class: "bridge-edge" }, g);
    if (r.prev) {
      el("path", { d: pathD(r.prev, true), class: "bridge-prev" }, g);
    }
    isOverlayDirty = true;
  };

  // selection outline from the raster grid (marching squares on landmass id)
  renderer.outlineLandmass = function (world, realm, id, rolled) {
    const R = world[realm];
    const g = R.grid;
    const idx = R.landmasses.findIndex((Lm) => Lm.id === id);
    if (idx < 0) {
      return "";
    }
    const step = 2;
    const w = Math.floor(g.w / step),
      h = Math.floor(g.h / step);
    const wrapY = A9.realms.isWrapped(realm); // a wrapped realm continues across the seam: no contour along the top/bottom edge
    const inside = (i, j) => {
      if (wrapY) {
        j = (j + h) % h;
      }
      if (i < 0 || j < 0 || i >= w || j >= h) {
        return 0;
      }
      const k = j * step * g.w + i * step;
      return g.F[k] > 0 && g.id[k] === idx ? 1 : 0;
    };
    const cw = g.px * step;
    let d = "";
    for (let j = -1; j < h; j++) {
      for (let i = -1; i < w; i++) {
        const a = inside(i, j),
          b = inside(i + 1, j),
          c = inside(i + 1, j + 1),
          e = inside(i, j + 1);
        const code = a | (b << 1) | (c << 2) | (e << 3);
        if (code === 0 || code === 15) {
          continue;
        }
        const X = (i + 0.5) * cw,
          Y = (j + 0.5) * cw;
        const T = [X + cw / 2, Y],
          R2 = [X + cw, Y + cw / 2],
          Bt = [X + cw / 2, Y + cw],
          Lf = [X, Y + cw / 2];
        const seg = (p, q) => {
          let py = p[1],
            qy = q[1];
          if (rolled) {
            py = (py + H / 2) % H;
            qy = (qy + H / 2) % H;
            if (Math.abs(py - qy) > H / 2) {
              return;
            }
          }
          d +=
            "M" +
            p[0].toFixed(1) +
            " " +
            py.toFixed(1) +
            "L" +
            q[0].toFixed(1) +
            " " +
            qy.toFixed(1);
        };
        switch (code) {
          case 1:
          case 14:
            seg(Lf, T);
            break;
          case 2:
          case 13:
            seg(T, R2);
            break;
          case 3:
          case 12:
            seg(Lf, R2);
            break;
          case 4:
          case 11:
            seg(R2, Bt);
            break;
          case 6:
          case 9:
            seg(T, Bt);
            break;
          case 7:
          case 8:
            seg(Lf, Bt);
            break;
          case 5:
            seg(Lf, T);
            seg(R2, Bt);
            break;
          case 10:
            seg(T, R2);
            seg(Lf, Bt);
            break;
        }
      }
    }
    return d;
  };
  renderer.setSelection = function (sel) {
    if (!L.select) {
      return;
    }
    while (L.select.firstChild) {
      L.select.removeChild(L.select.firstChild);
    }
    renderer.selection = sel;
    if (!sel) {
      return;
    }
    const world = A9.app.world;
    if (sel.kind === "landmass") {
      const d = renderer.outlineLandmass(
        world,
        sel.realm,
        sel.id,
        A9.realms.isWrapped(sel.realm) && renderer.view.roll,
      );
      const seam = A9.anchors.landmass(sel.id)?.role === "seam-continent";
      el(
        "path",
        {
          d: d,
          class: "sel-outline" + (seam ? " sel-linked" : ""),
          "data-realm": sel.realm,
        },
        L.select,
      );
    } else if (sel.kind === "zone" && world.zones && world.zones[sel.id]) {
      el(
        "path",
        {
          d: pathD(world.zones[sel.id], true),
          class: "sel-outline",
          ...placed(world.zoneInfo[sel.id].realm, meanY(world.zones[sel.id])),
        },
        L.select,
      );
    }
    isOverlayDirty = true;
  };
  renderer.setJourney = function (paths) {
    while (L.journey.firstChild) {
      L.journey.removeChild(L.journey.firstChild);
    }
    (paths || []).forEach((p) => {
      el("path", { d: pathD(p.pts), class: "journey journey-" + p.mode }, L.journey);
      if (p.cross) {
        el(
          "circle",
          { cx: p.cross[0], cy: p.cross[1], r: 9, class: "journey-cross journey-" + p.mode },
          L.journey,
        );
      }
    });
    isOverlayDirty = true;
  };

  // visibility + transforms, recomputed when the view changes
  // A chart has a physical scale only if the author supplied a usable measurement.
  function updateScale(view) {
    const scale = A9.realms.get(view.realm)?.scale;
    const rate = scale?.kmPerUnit / view.s;
    if (!Number.isFinite(rate) || rate <= 0) {
      L.scale?.remove();
      L.scale = null;
      return;
    }
    if (!L.scale || L.scale.parentNode !== gScreen) {
      L.scale = el("g", { "pointer-events": "none", fill: "#f1e8cd" }, gScreen);
      el("rect", { width: 124, height: 36, rx: 6, fill: "#101827cc" }, L.scale);
      el("path", { stroke: "currentColor", color: "#f1e8cd", fill: "none" }, L.scale);
      el("text", { x: 62, y: 15, "font-size": 12, "text-anchor": "middle" }, L.scale);
    }
    const magnitude = 10 ** Math.floor(Math.log10(rate * 100));
    const km = [5, 2, 1].find(n => n * magnitude <= rate * 100) * magnitude;
    const half = km / rate / 2;
    L.scale.setAttribute("transform", "translate(" + (renderer.size.w - 145) + ",70)");
    L.scale.children[1].setAttribute("d", "M" + (62 - half) + " 21v5h" + (2 * half) + "v-5");
    L.scale.lastChild.textContent = "≈ " + Number((km < 1 ? km * 1000 : km).toPrecision(4)) + (km < 1 ? " m" : " km");
  }

  renderer.updateOverlay = function () {
    const v = renderer.view,
      world = A9.app.world;
    if (!world || !L.zones) {
      return;
    }
    const lay = A9.app.state.layers;
    const realm = v.realm;
    updateScale(v);
    gWorld.setAttribute(
      "transform",
      "matrix(" + v.s + " 0 0 " + v.s + " " + v.ox + " " + v.oy + ")",
    );
    const showRealm = (r) =>
      r === "both" ||
      r === realm ||
      realm === "overlap" ||
      realm === A9.realms.mediumId();
    const set = (node, on) => {
      node.style.display = on ? "" : "none";
    };
    gWorld.querySelectorAll("[data-realm]").forEach((n) => {
      const r = n.getAttribute("data-realm");
      let on = showRealm(r);
      const layer = n.getAttribute("data-layer");
      if (layer && lay[layer] === false) {
        on = false;
      }
      set(n, on);
      // seam roll: shift a wrapped realm's vector items by half a map
      if (n.getAttribute("data-roll") === "1") {
        const cy = +n.getAttribute("data-cy");
        const rolls = v.roll && A9.realms.isWrapped(r === "both" ? realm : r);
        if (rolls) {
          n.setAttribute("transform", "translate(0 " + (cy < H / 2 ? H / 2 : -H / 2) + ")");
        } else {
          n.removeAttribute("transform");
        }
      }
    });
    set(L.zones, lay.drift);
    set(L.routes, true);
    set(L.aerial, lay.aerial);
    set(L.rhumb, true);
    set(L.nexus, lay.nexus);
    set(L.bridge, lay[A9.anchors.bridge ? A9.anchors.bridge.layer : "bridges"]);
    set(L.grid, lay.grid);
    gWorld.querySelectorAll(".route").forEach((n) => {
      const k = n.getAttribute("data-layer");
      if (lay[k] === false) {
        set(n, false);
      }
    });
    A9.labels.place();
  };
  renderer.updateDynamic = function (now) {
    A9.labels.dynamic(now);
  };
  A9.render = renderer;
})((window.A9 = window.A9 || {}));
