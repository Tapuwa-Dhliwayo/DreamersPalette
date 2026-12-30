// The application supplies verified byte storage. No filenames, database or DOM here.
(function (A9) {
  "use strict";

  const types = { f32: Float32Array, u16: Uint16Array, u8: Uint8Array };
  const terrain = { F: "f32", H: "f32", id: "u16", bio: "u8" };
  const drainage = { lake: "u8", lakeF: "f32", land: "u8", acc: "f32" };
  const tile = 64;
  const engine = "atlas-3";

  function requireValue(ok, code, message) {
    if (!ok) throw Object.assign(new Error(message), { code });
  }

  // Convert typed arrays to plain data only for metadata, never for field bytes.
  function canonical(value) {
    return JSON.stringify(value, (_, item) => {
      if (!item || typeof item !== "object" || Array.isArray(item)) return item;
      return Object.fromEntries(Object.keys(item).sort().map(key => [key, item[key]]));
    });
  }

  function dimensions(w, h) {
    requireValue(Number.isSafeInteger(w) && Number.isSafeInteger(h) && w > 0 && h > 0 && w * h <= 16777216,
      "invalid_manifest", "Unsupported atlas grid size");
    requireValue(new Uint8Array(new Uint16Array([1]).buffer)[0] === 1,
      "unsupported_version", "Atlas fields require little-endian storage");
  }

  function read(get, hash, length) {
    requireValue(typeof hash === "string" && /^[0-9a-f]{64}$/.test(hash), "invalid_manifest", "Invalid field digest");
    const bytes = get(hash);
    requireValue(bytes, "missing_buffer", "Missing atlas field " + hash);
    requireValue(bytes instanceof Uint8Array && bytes.byteLength === length, "invalid_buffer", "Incorrect field length for " + hash);
    return bytes;
  }

  function fieldsFor(w, h, visit) {
    dimensions(w, h);
    for (let y = 0; y < h; y += tile) {
      for (let x = 0; x < w; x += tile) {
        visit(y * w + x, Math.min(tile, w - x), Math.min(tile, h - y));
      }
    }
  }

  function storeGrid(grid, layout, put) {
    const { w, h, x0, y0, px, cell } = grid;
    const fields = {};
    for (const [key, type] of Object.entries(layout)) {
      const source = grid[key];
      requireValue(source?.length === w * h, "invalid_buffer", "Missing field " + key);
      const tiles = [];
      fieldsFor(w, h, (start, width, height) => {
        const block = new types[type](width * height);
        for (let row = 0; row < height; row++) {
          const i = start + row * w;
          block.set(source.subarray(i, i + width), row * width);
        }
        tiles.push(put(new Uint8Array(block.buffer)));
      });
      fields[key] = { type, tiles };
    }
    return { w, h, x0, y0, ...(px ? { px } : { cell }), fields };
  }

  function loadGrid(meta, layout, get) {
    const { w, h, fields, ...position } = meta;
    dimensions(w, h);
    const grid = { ...position, w, h };
    for (const [key, type] of Object.entries(layout)) {
      const field = fields?.[key];
      requireValue(field?.type === type && field.tiles?.length === Math.ceil(w/tile) * Math.ceil(h/tile),
        "invalid_manifest", "Invalid field " + key);
      const target = grid[key] = new types[type](w * h);
      const bytes = new Uint8Array(target.buffer);
      let index = 0;
      fieldsFor(w, h, (start, width, height) => {
        const stride = width * target.BYTES_PER_ELEMENT;
        const block = read(get, field.tiles[index++], stride * height);
        for (let row = 0; row < height; row++) {
          bytes.set(block.subarray(row * stride, (row + 1) * stride), (start + row * w) * target.BYTES_PER_ELEMENT);
        }
      });
    }
    return grid;
  }

  // Each sprite is small. Keep its local fields and material flags together.
  function storeIsland({ L, ...island }, put) {
    const { w, h, x0, y0, px, F, H, bio } = A9.gen.computeLocalGrid(L, 1 / A9.gen.SPRITE_RES, 0);
    dimensions(w, h);
    const n = w * h;
    const packed = new Uint8Array(10 * n);
    packed.set(new Uint8Array(F.buffer));
    packed.set(new Uint8Array(H.buffer), n * 4);
    packed.set(bio, n * 8);
    for (let i = 0; i < n; i++) {
      const x = x0 + (i % w + 0.5) * px;
      const y = y0 + (Math.floor(i / w) + 0.5) * px;
      packed[9*n+i] = (L.lagoonFn?.(x,y) ? 1 : 0) | (L.reefFn?.(x,y) ? 2 : 0);
    }
    return { ...island, size: L.size, grid: { w, h, x0, y0, px, hash: put(packed) } };
  }

  function loadIsland(island, get) {
    const { w, h, x0, y0, px, hash } = island.grid;
    dimensions(w, h);
    const n = w * h;
    const bytes = Uint8Array.from(read(get, hash, n * 10));
    const flags = (x, y) => bytes[9*n + Math.floor((y-y0)/px)*w + Math.floor((x-x0)/px)];
    return {
      grid: { w, h, x0, y0, px, F: new Float32Array(bytes.buffer, 0, n),
        H: new Float32Array(bytes.buffer, 4*n, n), bio: bytes.subarray(8*n, 9*n) },
      L: { size: island.size, lagoonFn: (x,y) => flags(x,y) & 1, reefFn: (x,y) => flags(x,y) & 2 },
    };
  }

  function savedState(input) {
    if (!input) return A9.stateSchema.defaultState();
    const state = structuredClone(input);
    // PHP encodes empty keyed maps as arrays.
    for (const key of ["gen", "params", "locks", "placements", "anchorsOverride", "layers", "edits"]) {
      if (Array.isArray(state[key])) state[key] = {};
    }
    for (const section of [state.gen, state.params, state.anchorsOverride]) {
      for (const [key, entry] of Object.entries(section || {})) if (Array.isArray(entry)) section[key] = {};
    }
    return A9.stateSchema.normalise(state);
  }

  async function build(definition, input, { put }) {
    requireValue(definition?.kind === "multi-realm", "unsupported_version", "Expected a multi-realm atlas");
    A9.openWorld(structuredClone(definition));
    const state = savedState(input);
    const world = await A9.gen.buildWorld(state);
    requireValue(!world.aerials.length, "unsupported_version", "Animated aerial paths require a separate snapshot format");
    const realms = {};
    for (const id of A9.realms.ids()) {
      const { grid, hyd, landmasses, territory } = world[id];
      const realm = realms[id] = {
        owners: landmasses.map(l => l.id),
        ...freezeTerrain(grid, hyd, put),
        islands: world.islands.filter(o => o.realm === id).map(o => storeIsland(o, put)),
      };
      if (territory) {
        realm.territory = {
          ...storeGrid({ ...grid, owner: territory.owner }, { owner: "u16" }, put),
          owners: territory.footprints.map(r => r.id),
          totals: territory.footprints.map(r => r.total),
          targets: territory.footprints.map(r => r.target),
        };
      }
    }
    return { contract: 1, engine, definition, state, realms, vortices: world.medium.vortices,
      settlements: world.features.settlements, routes: world.routes, sites: world.sites };
  }

  function loadRealm(manifest, realm, get) {
    requireValue(manifest?.contract === 1 && manifest.engine === engine, "unsupported_version", "Unknown atlas snapshot format");
    requireValue(Object.hasOwn(manifest.realms || {}, realm), "invalid_manifest", "Unknown realm");
    const data = manifest.realms[realm];
    const grid = loadGrid(data.grid, terrain, get);
    const hyd = { ...loadGrid(data.hyd, drainage, get), rivers: data.hyd.rivers };
    const territory = data.territory ? loadGrid(data.territory, { owner: "u16" }, get) : null;
    return { grid, hyd, territory, owners: data.owners };
  }

  // Composite at chart positions. Drift animation must not move a saved preview.
  function paint(rgba, width, height, frame, grid, pixels, home = { x: 0, y: 0 }) {
    const sx = frame.w * frame.px / width;
    const sy = frame.h * frame.px / height;
    const left = grid.x0 + home.x;
    const top = grid.y0 + home.y;
    const right = Math.min(width, Math.ceil((left + grid.w * grid.px) / sx));
    const bottom = Math.min(height, Math.ceil((top + grid.h * grid.px) / sy));
    for (let y = Math.max(0, Math.floor(top / sy)); y < bottom; y++) {
      const row = Math.floor(((y + 0.5) * sy - top) / grid.px);
      if (row < 0 || row >= grid.h) continue;
      for (let x = Math.max(0, Math.floor(left / sx)); x < right; x++) {
        const col = Math.floor(((x + 0.5) * sx - left) / grid.px);
        if (col < 0 || col >= grid.w) continue;
        const i = (row * grid.w + col) * 4;
        const j = (y * width + x) * 4;
        const layer = pixels.land[i + 3] ? pixels.land : pixels.water;
        const alpha = layer[i + 3] / 255;
        for (let c = 0; c < 3; c++) rgba[j+c] = Math.round(layer[i+c]*alpha + rgba[j+c]*(1-alpha));
        rgba[j+3] = 255;
      }
    }
  }

  async function render(manifest, { get, realm, width = 512, height = 320 }) {
    dimensions(width, height);
    const { grid, hyd } = loadRealm(manifest, realm, get);
    A9.openWorld(structuredClone(manifest.definition));
    const palette = A9.realms.tone(realm);
    const rgba = new Uint8Array(width * height * 4);
    const depthW = A9.gen.depthField({ grid }).map(d => d * grid.px);
    const pixels = await A9.raster.shade(grid, {
      pixelsOnly: true, realm, palette, depthW, hyd, vortices: manifest.vortices,
      chartAreas: A9.realms.get(realm)?.chartAreas?.map(area => ({ ...area, ...manifest.state?.placements?.[area.id] })),
    });
    paint(rgba, width, height, grid, grid, pixels);
    for (const island of manifest.realms[realm].islands) {
      const local = loadIsland(island, get);
      const depth = A9.gen.depthField(local).map(d => d * local.grid.px);
      const sprite = await A9.raster.shade(local.grid, {
        pixelsOnly: true, palette, depthW: depth, sprite: true, L: local.L,
      });
      paint(rgba, width, height, grid, local.grid, sprite, island.home);
    }
    return { width, height, rgba };
  }

  // Retain ownership and biome classifications at every scale. Interpolate relief
  // only within the same landmass so that distant zoom never changes a coast.
  function detail(source, frame) {
    const { w, h, x0, y0, px } = frame;
    dimensions(w, h);
    const grid = { ...frame };
    for (const [key, type] of Object.entries(terrain)) grid[key] = new types[type](w*h);
    for (let y = 0; y < h; y++) {
      const sy = (y0 + (y+.5)*px - source.y0)/source.px;
      const row = Math.max(0, Math.min(source.h-1, Math.floor(sy)));
      for (let x = 0; x < w; x++) {
        const sx = (x0 + (x+.5)*px - source.x0)/source.px;
        const col = Math.max(0, Math.min(source.w-1, Math.floor(sx)));
        const i = row*source.w + col, j = y*w + x;
        grid.F[j] = source.F[i];
        grid.id[j] = source.id[i];
        grid.bio[j] = source.bio[i];
        if (source.F[i] <= 0) continue;
        const dx = sx - col - .5, dy = sy - row - .5;
        const right = col + Math.sign(dx);
        const below = row + Math.sign(dy);
        const ix = right < 0 || right >= source.w ? 0 : Math.sign(dx);
        const iy = below < 0 || below >= source.h ? 0 : Math.sign(dy)*source.w;
        const a = heightAt(source, i, i+ix), b = heightAt(source, i, i+iy);
        const c = heightAt(source, i, i+ix+iy);
        const u = Math.min(1, Math.abs(dx)), v = Math.min(1, Math.abs(dy));
        grid.H[j] = (source.H[i]*(1-u) + a*u)*(1-v) + (b*(1-u) + c*u)*v;
      }
    }
    return grid;
  }

  function heightAt(grid, centre, target) {
    return grid.F[target] > 0 && grid.id[target] === grid.id[centre] ? grid.H[target] : grid.H[centre];
  }

  function restoreClaims(record, R) {
    const { owner } = R.territory;
    const specs = A9.rules.geography.territories;
    const totals = new Map();
    const { grid } = R;
    const regions = record.owners.map((id, j) => {
      const spec = specs.find(s => s.id === id);
      requireValue(spec, "invalid_manifest", "Unknown territory " + id);
      return { ...spec, total: record.totals?.[j], target: record.targets?.[j], cells: [], boundary: "" };
    });
    requireValue(owner.length === grid.F.length, "invalid_manifest", "Territory dimensions differ from the surface");
    for (let i = 0; i < owner.length; i++) {
      if (owner[i]) {
        const region = regions[owner[i]-1];
        requireValue(region, "invalid_manifest", "Unknown territory index");
        region.cells.push(i);
      }
      if (!record.totals && grid.F[i] > 0 && A9.gen.lakeCover(R.hyd,
        (i % grid.w + .5)*grid.px, (Math.floor(i/grid.w)+.5)*grid.px) <= .5) {
        const host = R.owners[grid.id[i]];
        totals.set(host, (totals.get(host) || 0) + 1);
      }
    }
    for (const region of regions) region.total ??= totals.get(region.host) || 0;
    return A9.geography.boundaries(regions, owner, grid);
  }

  async function restore(manifest, { get }) {
    return restoreFields(manifest, get, false);
  }

  async function restoreFields(manifest, get, mounted) {
    const start = performance.now();
    requireValue(manifest?.contract === 1 && manifest.engine === engine, "unsupported_version", "Unknown atlas snapshot format");
    if (!mounted) A9.openWorld(structuredClone(manifest.definition));
    const state = savedState(manifest.state);
    const world = { seed: state.seed, built: Date.now(), frozen: true, islands: [], aerials: [],
      establishedSettlements: manifest.settlements };
    for (const realm of A9.realms.ids()) {
      const record = manifest.realms[realm];
      const R = world[realm] = loadRealm(manifest, realm, get);
      R.realm = realm;
      R.landmasses = A9.gen.landmassesFor(state, realm);
      requireValue(canonical(R.landmasses.map(l => l.id)) === canonical(R.owners),
        "invalid_manifest", "Landmass lookup differs from the stored definition");
      R.ctx = A9.gen.realmCtx(state, realm, R.landmasses);
      R.stats = A9.gen.stats(R.grid, R.ctx);
      if (R.territory) R.territory = restoreClaims(record.territory, R);
      for (const island of record.islands) {
        const { grid, L } = loadIsland(island, get);
        grid.id = new Uint16Array(grid.w * grid.h);
        L.frozenGrid = grid;
        L.bbox = [grid.x0, grid.y0, grid.x0 + grid.px*grid.w, grid.y0 + grid.px*grid.h];
        L.F = (x, y) => A9.gen.sampleGrid(grid, x, y)?.F ?? -999;
        world.islands.push({ ...structuredClone(island), L });
      }
    }
    if (world.surface && A9.rules.baseline && !A9.rules.baseline.mask && globalThis.crypto?.subtle) {
      const { F } = world.surface.grid;
      const bits = new Uint8Array(Math.ceil(F.length / 8));
      for (let i = 0; i < F.length; i++) if (F[i] > 0) bits[i >> 3] |= 1 << (i & 7);
      const digest = new Uint8Array(await crypto.subtle.digest("SHA-256", bits));
      world.savedSurfaceHash = Array.from(digest, byte => byte.toString(16).padStart(2, "0")).join("");
    }
    A9.gen.finishWorld(state, world);
    world.medium.vortices = structuredClone(manifest.vortices);
    if (manifest.routes) world.routes = structuredClone(manifest.routes);
    if (manifest.sites) world.sites = structuredClone(manifest.sites);
    world.timing = performance.now() - start;
    return world;
  }

  let attachment;
  function attach(manifest, options) {
    requireValue(!attachment, "invalid_manifest", "Detach the previous atlas first");
    const current = { manifest, options };
    attachment = current;
    return () => { if (attachment === current) attachment = null; };
  }

  function openAttached() {
    requireValue(attachment && A9.world.id === attachment.manifest.definition.id,
      "invalid_manifest", "The requested snapshot belongs to another map");
    // The host already installed this definition and configured its views.
    return restoreFields(attachment.manifest, attachment.options.get, true);
  }

  function freezeTerrain(grid, hyd, put) {
    return {
      grid: storeGrid(grid, terrain, put),
      hyd: { ...storeGrid(hyd, drainage, put), rivers: hyd.rivers },
    };
  }

  A9.foundation = { freezeTerrain, build, render, canonical, loadRealm, restore, detail, attach, openAttached,
    attached: () => !!attachment };
})((window.A9 = window.A9 || {}));
