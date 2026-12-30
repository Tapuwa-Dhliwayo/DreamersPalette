/* renderer.raster — turns field grids into cartographic rasters.
 * Land: biome colour + procedural biome texture (canopy, dune crests, field
 * patchwork, bog pools, lava veins, salt crust) + multi-directional hillshade +
 * altitude tint + inked coastline. Water: bathymetry ramp, contour
 * lines, classic offshore ripple lines, abyssal texture and vortex spirals.
 * Same code path for the overview, zoomed detail tiles and island sprites. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const { smooth, lerp } = A9;
  const generator = A9.gen,
    BIOME = generator.BIO;
  const raster = {};
  const terrainTexture = new A9.Noise("atlas-texture");
  const detailTexture = new A9.Noise("atlas-texture-2");
  function ramp(stops) {
    const s = stops.map((p) => [p[0], A9.hexToRgb(p[1])]);
    const lut = new Float32Array(256 * 3);
    for (let i = 0; i < 256; i++) {
      const t = i / 255;
      let a = s[0],
        b = s[s.length - 1];
      for (let k = 0; k < s.length - 1; k++) {
        if (t >= s[k][0] && t <= s[k + 1][0]) {
          a = s[k];
          b = s[k + 1];
          break;
        }
      }
      const u = b[0] > a[0] ? (t - a[0]) / (b[0] - a[0]) : 0;
      for (let c = 0; c < 3; c++) {
        lut[i * 3 + c] = a[1][c] + (b[1][c] - a[1][c]) * u;
      }
    }
    return lut;
  }
  raster.palettes = {
    gold: {
      water: ramp([
        [0, "#64a19c"],
        [0.05, "#4a8a8c"],
        [0.16, "#316b78"],
        [0.38, "#1f4e66"],
        [0.68, "#163a56"],
        [1, "#102d47"],
      ]),
      shelf: [86, 146, 140],
      spriteShelf: [70, 126, 128],
      filament: [120, 190, 185],
      ink: [33, 36, 30],
      river: "rgba(48,96,112,0.95)",
      silhouette: { fill: [150, 130, 80], edge: [236, 205, 120] },
    },
    violet: {
      water: ramp([
        [0, "#7798b2"],
        [0.05, "#5a7ca1"],
        [0.16, "#415f90"],
        [0.38, "#30477a"],
        [0.68, "#233562"],
        [1, "#1b294f"],
      ]),
      shelf: [108, 140, 176],
      spriteShelf: [78, 112, 156],
      filament: [170, 150, 220],
      ink: [34, 28, 42],
      river: "rgba(70,92,140,0.95)",
      silhouette: { fill: [130, 100, 170], edge: [196, 160, 250] },
    },
    teal: {
      water: ramp([
        [0, "#6fb3a8"],
        [0.05, "#4f9690"],
        [0.16, "#347a7d"],
        [0.38, "#235d6c"],
        [0.68, "#19445c"],
        [1, "#122f48"],
      ]),
      shelf: [96, 160, 150],
      spriteShelf: [76, 136, 134],
      filament: [130, 205, 195],
      ink: [26, 38, 36],
      river: "rgba(40,110,120,0.95)",
      silhouette: { fill: [70, 140, 130], edge: [130, 214, 204] },
    },
    ember: {
      water: ramp([
        [0, "#8a9fa6"],
        [0.05, "#6f8a96"],
        [0.16, "#546f86"],
        [0.38, "#3d5272"],
        [0.68, "#2c3c5c"],
        [1, "#1f2b48"],
      ]),
      shelf: [128, 148, 150],
      spriteShelf: [100, 124, 134],
      filament: [200, 160, 140],
      ink: [40, 30, 26],
      river: "rgba(90,100,130,0.95)",
      silhouette: { fill: [170, 100, 70], edge: [244, 170, 130] },
    },
    medium: {
      water: ramp([
        [0, "#5a958f"],
        [0.08, "#3a7273"],
        [0.25, "#24505a"],
        [0.55, "#163543"],
        [1, "#0b1f2b"],
      ]),
      shelf: [80, 140, 132],
      filament: [110, 210, 200],
      ink: [20, 30, 32],
    },
  };
  // generated planets use the gold palette
  raster.palettes.surface = raster.palettes.gold;

  const LIGHT = (() => {
    const l = [-0.52, -0.66, 0.54];
    const n = Math.hypot(l[0], l[1], l[2]);
    return l.map((v) => v / n);
  })();
  const ZEX = 300; // vertical exaggeration for hillshade

  // ---------------- land colour ----------------
  function landColour(b, x, y, h, F, px, out) {
    const c = generator.BIO_RGB[b];
    let r = c[0],
      g = c[1],
      bl = c[2];
    // texture grain sized to the pixel so it never aliases at overview
    const gs = Math.max(3, px * 2.2);
    const grain = terrainTexture.n2(x / gs, y / gs);
    let m = 1 + 0.045 * grain;
    switch (b) {
      case BIOME.FOREST:
      case BIOME.JUNGLE:
      case BIOME.VFOREST: {
        const cs = Math.max(2.2, px * 1.4);
        const can =
          detailTexture.n2(x / cs, y / cs) + 0.5 * terrainTexture.n2(x / (cs * 3), y / (cs * 3));
        m = 0.9 + 0.16 * can;
        break;
      }
      case BIOME.DUNES: {
        const ph = (x * 0.42 + y * 0.9) / 9 + 2.2 * terrainTexture.fbm(x / 70, y / 70, 3);
        const crest = Math.pow(0.5 + 0.5 * Math.sin(ph * 6.283), 5);
        m = px < 5 ? 0.94 + 0.16 * crest : 1;
        break;
      }
      case BIOME.FARM: {
        const wx = x + 6 * terrainTexture.n2(x / 40, y / 40),
          wy = y + 6 * terrainTexture.n2(x / 40 + 9, y / 40);
        const ci = Math.floor(wx / 13),
          cj = Math.floor(wy / 9);
        const hsh = A9.hashStr(ci * 7919 + cj * 104729) % 5;
        const tints = [
          [1, 1, 1],
          [1.08, 1.02, 0.86],
          [0.9, 1.02, 0.88],
          [1.12, 1.05, 0.8],
          [0.95, 0.96, 1.0],
        ];
        const t = tints[hsh];
        r *= t[0];
        g *= t[1];
        bl *= t[2];
        if (px < 2.6) {
          const fx = wx / 13 - ci,
            fy = wy / 9 - cj;
          if (fx < 0.08 || fy < 0.1) {
            m = 0.82;
          }
        }
        break;
      }
      case BIOME.MARSH: {
        const p = terrainTexture.n2(x / 7, y / 7);
        m = p > 0.45 ? 0.78 : 1 + 0.08 * p;
        break;
      }
      case BIOME.BOG: {
        m = 0.95 + 0.12 * terrainTexture.n2(x / 5, y / 5);
        break;
      }
      case BIOME.LAVA: {
        const v = detailTexture.n2(x / 4, y / 4);
        r = 190 + 50 * v;
        g = 70 + 40 * v;
        bl = 30;
        break;
      }
      case BIOME.SALT: {
        const cr = Math.abs(terrainTexture.n2(x / 6, y / 6));
        m = cr < 0.06 ? 0.86 : 1.02;
        break;
      }
      case BIOME.MESA: {
        m = 0.95 + 0.1 * terrainTexture.n2(x / 12, y / 12);
        break;
      }
      case BIOME.PLAINS:
      case BIOME.GRAZE:
      case BIOME.PASTORAL: {
        m = 0.97 + 0.07 * terrainTexture.fbm(x / 28, y / 28, 2);
        break;
      }
      case BIOME.BASALT:
      case BIOME.ASH: {
        m = 0.92 + 0.14 * detailTexture.n2(x / 9, y / 9);
        break;
      }
      case BIOME.CRYSTAL: {
        m = 1 + 0.1 * Math.abs(detailTexture.n2(x / 10, y / 10));
        break;
      }
      default:
        break;
    }
    out[0] = r * m;
    out[1] = g * m;
    out[2] = bl * m;
  }

  // Both the overview and detail tiles evaluate this field in world units.
  // The proposed relief is shared by the two views of an ocean. Only the
  // recorded area extents influence where particular formations are placed.
  const soundings = ramp([
    [0, "#98d6be"], [0.09, "#4aa8a2"], [0.22, "#237e8d"],
    [0.4, "#185972"], [0.65, "#103650"], [0.84, "#0c223c"], [1, "#061329"],
  ]);
  // A site follows its chart-area centre, including manual placement. The
  // surrounding formation is an illustrative footprint in map coordinates.
  function strataSites(realm, areas) {
    const sites = [];
    for (const area of areas || []) {
      const evidence = realm.strata.sites[area.id];
      if (!evidence) continue;
      if (!Number.isFinite(area.x) || !Number.isFinite(area.y)) continue;
      const { traits } = evidence;
      const bank = traits.plateau || traits.trench || traits.deep || traits.abyssal;
      const r = Math.max(bank ? 273 : 100, area.rx || 0);
      const flooded = ["lake", "sea", "lagoon", "bay", "ocean"].includes(area.kind.toLowerCase());
      const seed = A9.Rand([realm.id, area.id, "strata"]);
      const bearing = seed.range(-0.62, 0.62);
      sites.push({
        ...area, traits, flooded,
        rx: r, ry: Math.max(r * 0.6, area.ry || 0),
        cos: Math.cos(bearing), sin: Math.sin(bearing),
      });
    }
    return sites;
  }

  function chamberField(realm, areas) {
    const noise = new A9.Noise([A9.world.seed, realm.id, "bedrock"].join("|"));
    const sites = strataSites(realm, areas);
    const passages = [];
    for (const { from, to, relation } of realm.strata.links) {
      if (relation !== "entrance" && relation !== "underground_passage") continue;
      const start = sites.find(site => site.id === from);
      const end = sites.find(site => site.id === to);
      if (start && end) passages.push([start.x, start.y, end.x, end.y]);
    }
    const ink = ramp([
      [0, "#100f1a"], [0.2, "#282335"], [0.4, "#423747"],
      [0.6, "#796052"], [0.78, "#b28258"], [1, "#efc889"],
    ]);
    return (x, y, px, pixels, k) => {
      const folds = noise.fbm(x / 322, y / 243, 4);
      const ribs = noise.ridged(x / 181, y / 127, 4);
      const stone = noise.fbm(x / 61, y / 48, 3);
      const u = x + 63 * folds + stone * 8;
      const v = y + 46 * noise.fbm(x / 195 + 3, y / 187, 3);
      let clearance = -256, runnerUp = -Infinity, pool = -256;
      for (const site of sites) {
        const broad = site.traits.cavern || site.traits.network ? 1.25 : 1;
        const rx = Math.max(244, site.rx) * broad;
        const ry = Math.max(152, site.ry) * broad;
        if (Math.abs(x - site.x) > rx * 2.6 || Math.abs(y - site.y) > ry * 2.8) continue;
        const dx = u - site.x, dy = v - site.y;
        const along = (dx * site.cos + dy * site.sin) / rx;
        const across = (dy * site.cos - dx * site.sin) / ry;
        // The root hall is always at the mapped site. Spur chambers use
        // the same fractured rock, with no joins to other named sites.
        const main = 0.79 - Math.hypot(along, across);
        const galleries = Math.min(1.4 - Math.abs(along), 0.24 - Math.abs(across + 0.68 * folds));
        const lobes = 0.48 - Math.hypot((Math.abs(along) - 0.82) * 1.32, across - 0.54 * site.sin);
        const plan = A9.smax(main, A9.smax(galleries, lobes, 0.14), 0.18);
        const wall = plan + 0.16 * stone + 0.23 * (ribs - 0.5);
        const distance = ry * wall;
        if (site.flooded) {
          const waterline = 0.72 - Math.hypot(along * 0.97, across * 1.17) + 0.12 * stone;
          pool = Math.max(pool, Math.min(waterline * ry, distance - 9));
        }
        runnerUp = Math.max(runnerUp, Math.min(distance, clearance));
        clearance = Math.max(clearance, distance);
      }
      // Retain a dividing wall at overlaps. Only recorded passages cross it.
      clearance = Math.min(clearance, (clearance - runnerUp) * 0.5 - 6);
      for (const segment of passages) {
        // Use the same rock warp as the chamber walls to meet their floors.
        clearance = Math.max(clearance, 19 + stone * 7 - generator.polyDist(u, v, segment));
      }
      const grain = detailTexture.n2(x / 7, y / 7);
      const bedding = v + x * 0.42 + 93 * folds;
      const band = Math.cos(bedding / 8);
      const fissure = smooth(0.038, 0.005, Math.abs(Math.sin(bedding / 19)));
      const detail = smooth(2, 0.4, px) * noise.ridged(u / 6, v / 6, 3);
      const crust = 0.16 + 0.14 * folds + 0.16 * ribs + 0.048 * band - 0.05 * fissure;
      const edge = smooth(-18, -12, clearance) - smooth(-12, 16, clearance);
      const steps = Math.cos(clearance * 0.41);
      const wall = smooth(0, -34, clearance) * smooth(-108, -32, clearance);
      const floor = 0.6 + 0.14 * folds + 0.11 * stone + 0.12 * smooth(8, 86, clearance);
      const value = lerp(crust, floor, smooth(-3, 23, clearance)) + wall * (0.15 + 0.05 * steps);
      const cut = Math.exp(-Math.abs(clearance + 1) / 4);
      const tone = value - 0.32 * cut + 0.22 * edge + 0.042 * grain + 0.06 * detail;
      const index = Math.round(A9.clamp(tone, 0, 1) * 255) * 3;
      const bank = smooth(-2, 1, pool);
      const shelf = Math.exp(-Math.abs(pool - 1) / 10);
      const ripple = 4 * Math.cos(y / 3 + stone * 4) + 6 * folds;
      pixels[k] = lerp(ink[index], 9 + 41 * shelf + ripple, bank);
      pixels[k + 1] = lerp(ink[index + 1], 47 + 74 * shelf + ripple, bank);
      pixels[k + 2] = lerp(ink[index + 2], 64 + 69 * shelf + ripple, bank);
      pixels[k + 3] = 255;
    };
  }

  function marineField(realm, chartAreas = realm.chartAreas) {
    const noise = new A9.Noise([A9.world.seed, realm.space || realm.id, "seafloor"].join("|"));
    const floor = realm.seabed === "floor";
    const sites = (realm.strata ? strataSites(realm, chartAreas) : chartAreas || []).filter(a =>
      a.rx > 0 && a.ry > 0 && ["site", "reef", "basin", "trench", "range", "sea", "current"].includes(a.style));
    return function water(x, y, coast, px, pixels, k) {
      // Parallel fault belts share a warped coordinate system, so banks,
      // scarps and deep trenches follow the same fold at every resolution.
      const u = x + 49 * noise.fbm(x / 510, y / 470, 2);
      const v = y + 65 * noise.fbm(x / 490 + 11, y / 424, 3);
      const folds = (u * 0.54 + v) / 880 + 0.085 * noise.fbm(u / 368, v / 460, 3);
      const fault = Math.abs(folds - Math.round(folds));
      const seam = smooth(0.048, 0, Math.abs(fault - 0.25));
      const coarse = noise.fbm(u / 416, v / 321, 3);
      const scarps = noise.ridged(u / 94, v / 65, 4);
      const fine = noise.n2(x / 14, y / 16);
      let ridge = smooth(0.105, 0, fault);
      let depth = 0.73 + 0.19 * coarse + 0.2 * seam - ridge * (0.17 + 0.17 * scarps);
      let reef = 0, flow = 0, vents = 0;
      for (const site of sites) {
        const dx = (x - site.x) / site.rx, dy = (y - site.y) / site.ry;
        if (Math.abs(dx) > 1.5 || Math.abs(dy) > 1.5) continue;
        const extent = smooth(1.18, 0.12, Math.hypot(dx, dy) + 0.28 * coarse + 0.08 * fine);
        if (!extent) continue;
        if (site.traits) {
          const { traits } = site;
          const along = dx * site.cos + dy * site.sin;
          const across = dy * site.cos - dx * site.sin + 0.28 * coarse;
          const edge = Math.hypot(along, across) + 0.08 * fine;
          if (traits.plateau) {
            const table = smooth(1.1, 0.54, edge + 0.19 * coarse);
            depth = lerp(depth, 0.23 + fine * 0.045, table);
            ridge = Math.max(ridge, 4 * table * (1 - table));
          }
          if (traits.trench || traits.abyssal || traits.deep) {
            const gully = Math.abs(across + 0.12 * Math.sin(3 * along) + 0.045 * fine);
            const rim = smooth(0.22, 0.025, Math.abs(gully - 0.5));
            const groove = smooth(0.41, 0.02, gully);
            depth += extent * (0.48 * groove - 0.48 * rim);
            ridge = Math.max(ridge, extent * rim);
          }
          if (traits.shallow) depth -= 0.32 * extent;
          if (traits.terraces) {
            const bench = Math.floor(edge * 5) / 5;
            depth -= 0.29 * extent * (1 - bench);
            ridge = Math.max(ridge, extent * smooth(0.83, 0.97, (edge - bench) * 5));
          }
          if (traits.chain) {
            const hollow = Math.hypot((along * 2.25 - Math.round(along * 2.25)) * 2.4, across * 1.7);
            depth += extent * (0.18 * smooth(0.85, 0.18, hollow) - 0.22 * smooth(0.48, 0.85, hollow));
          }
          if (traits.vents) {
            const axis = Math.abs(across + 0.11 * fine);
            vents = Math.max(vents, extent * smooth(0.17, 0, axis) * smooth(0.2, 0.75, scarps));
          }
          if (site.style === "site") {
            // A mapped landmark in otherwise unspecified water contributes
            // texture without assigning either a reef or a depression.
            ridge = Math.max(ridge, extent * 0.62);
          }
        }
        switch (site.style) {
          case "sea":
            depth -= 0.25 * extent;
            break;
          case "basin":
            depth += 0.31 * extent;
            break;
          case "trench":
            depth += 0.43 * extent * smooth(0.34, 0, Math.abs(dy + 0.3 * coarse));
            break;
          case "range":
            ridge = Math.max(ridge, extent);
            depth -= 0.67 * extent * (0.43 + scarps);
            break;
          case "reef":
            reef = Math.max(reef, extent * smooth(0.21, 0.86, scarps + fine * 0.28));
            break;
          case "current":
            flow = Math.max(flow, extent);
            break;
          case "site":
            break;
          default:
            throw new Error("Unknown marine feature: " + site.style);
        }
      }
      const shelf = 14 + 19 * (1 + noise.fbm(x / 130, y / 117, 3));
      const offshore = smooth(0, shelf * 2.6, coast);
      const shallows = smooth(0, shelf, coast) * 0.33;
      depth = lerp(shallows, depth, offshore) - reef * 0.56;
      const band = Math.min(255, Math.max(0, Math.round(depth * 255))) * 3;
      const strata = (scarps - 0.38) * (floor ? 45 : 17) * offshore * (ridge + 0.13);
      const surf = smooth(4.4, 0, coast) * 26;
      const stream = flow * Math.sin(v / 3.8 + coarse * 29 + fine * 0.7) * 3.2;
      const detail = smooth(2, 0.45, px) * (detailTexture.ridged(x / 5, y / 4, 2) - 0.35);
      const glint = surf + strata + stream + detail * 13 + reef * (42 + 37 * fine);
      pixels[k] = soundings[band] + glint + 208 * vents;
      pixels[k + 1] = soundings[band + 1] + glint + reef * 23 + 100 * vents;
      pixels[k + 2] = soundings[band + 2] + glint * 0.77 + 19 * vents;
      pixels[k + 3] = 255;
    };
  }

  // ---------------- main shading pass ----------------
  // Feather only the paint across a biome boundary. The categorical biome,
  // territory ownership and land mask still come from the original cell.
  function reliefColour(grid, k, i, j, x, y, rgb) {
    const { w, h, px, id, bio, H: heights } = grid;
    const stride = Math.max(1, Math.round(3 / px));
    const radius = Math.max(1, Math.round(6 / px));
    const left = k - Math.min(i, radius), right = k + Math.min(w - i - 1, radius);
    const above = k - Math.min(j, radius) * w, below = k + Math.min(h - j - 1, radius) * w;
    // Valleys reflect less sky than the neighbouring spurs, even where the
    // local slope is flat. Lightening crests gives the ridge network depth.
    const prominence = heights[k] - (heights[left] + heights[right] + heights[above] + heights[below]) * 0.25;
    const texture = detailTexture.fbm(x / 14, y / 14, 3);
    const light = A9.clamp(prominence * 135, -18, 22) + texture * 15;
    const local = generator.BIO_RGB[bio[k]];
    const blend = index => {
      if (id[index] !== id[k] || bio[index] === bio[k]) return;
      const other = generator.BIO_RGB[bio[index]];
      const q = 0.2 + 0.06 * texture;
      rgb[0] += (other[0] - local[0]) * q;
      rgb[1] += (other[1] - local[1]) * q;
      rgb[2] += (other[2] - local[2]) * q;
    };
    if (i >= stride) blend(k - stride);
    if (i < w - stride) blend(k + stride);
    if (j >= stride) blend(k - stride * w);
    if (j < h - stride) blend(k + stride * w);
    const fine = smooth(2, 0.45, px) * (terrainTexture.ridged(x / 7, y / 5, 3) - 0.45);
    const grain = light + fine * (12 + heights[k] * 28);
    rgb[0] += grain;
    rgb[1] += grain;
    rgb[2] += grain * 0.87;
  }

  // opts: { palette, depthW: Float32Array (world units), hyd, sprite: bool, L (sprite landmass), vortices, realm }
  raster.shade = async function (grid, opts) {
    const w = grid.w,
      h = grid.h,
      px = grid.px;
    const F = grid.F,
      Hh = grid.H,
      bio = grid.bio;
    const pal = raster.palettes[opts.palette || "gold"];
    const image = () => opts.pixelsOnly ? { data: new Uint8ClampedArray(w * h * 4) } : new ImageData(w, h);
    const land = image(), water = image();
    const L8 = land.data,
      W8 = water.data;
    const depth = opts.depthW;
    const col = [0, 0, 0];
    const vort = opts.vortices || [];
    const sprite = !!opts.sprite;
    const SL = opts.L;
    let t0 = performance.now();
    const ink = pal.ink;
    const realm = !sprite && A9.realms.get(opts.realm);
    const relief = realm && A9.anchors.inRealm(realm.id).filter(def =>
      generator.SURFACE_ROLES.includes(def.role)).map(def => def.naturalRelief);
    const marine = realm && (realm.seabed || realm.oceanic) ? marineField(realm, opts.chartAreas) : null;
    const sky = realm?.layer === "Sky" && !sprite;
    const substrate = realm?.substrate === "rock" || (opts.realm === "underground" && A9.rules.geography);
    const chambers = realm?.strata && realm.substrate === "rock"
      ? chamberField(realm, opts.chartAreas || realm.chartAreas) : null;
    const seas = substrate ? A9.anchors.inRealm(opts.realm).flatMap(def => def.inlandSeas || []) : [];
    // a 1-px water pixel squeezed between land on both sides
    const hair = (n, ni, nj) =>
      (ni > 0 && ni < w - 1 && F[n - 1] > 0 && F[n + 1] > 0) ||
      (nj > 0 && nj < h - 1 && F[n - w] > 0 && F[n + w] > 0);
    for (let j = 0; j < h; j++) {
      const y = grid.y0 + (j + 0.5) * px;
      for (let i = 0; i < w; i++) {
        const k = j * w + i;
        const x = grid.x0 + (i + 0.5) * px;
        const f = F[k];
        const o = k * 4;
        if (f > 0) {
          const hk = Hh[k];
          let b = bio[k];
          // lakes from hydrology (filled depressions)
          const lc = opts.hyd
            ? generator.lakeCover(opts.hyd, x, y) + 0.12 * terrainTexture.n2(x / 7, y / 7)
            : 0;
          if (lc > 0.5) {
            const edge = lc < 0.6;
            L8[o] = edge ? 60 : 72;
            L8[o + 1] = edge ? 96 : 118;
            L8[o + 2] = edge ? 100 : 124;
            L8[o + 3] = 255;
            W8[o] = pal.shelf[0];
            W8[o + 1] = pal.shelf[1];
            W8[o + 2] = pal.shelf[2];
            W8[o + 3] = sprite ? 0 : 255;
            continue;
          }
          if (sprite && SL && SL.lagoonFn && SL.lagoonFn(x, y) && f < 1.2) {
            b = BIOME.CORAL;
          }
          landColour(b, x, y, hk, f, px, col);
          const modeled = relief && relief[grid.id[k]];
          if (modeled) reliefColour(grid, k, i, j, x, y, col);
          // hillshade from neighbouring heights
          const il = i > 0 ? k - 1 : k,
            ir = i < w - 1 ? k + 1 : k;
          const ju = j > 0 ? k - w : k,
            jd = j < h - 1 ? k + w : k;
          const dzdx = ((Hh[ir] - Hh[il]) / ((ir - il) * px || 1)) * ZEX;
          const dzdy = ((Hh[jd] - Hh[ju]) / (((jd - ju) / w) * px || 1)) * ZEX;
          const nl = 1 / Math.sqrt(dzdx * dzdx + dzdy * dzdy + 1);
          const sh = (-dzdx * LIGHT[0] - dzdy * LIGHT[1] + LIGHT[2]) * nl;
          // a second, softer light from the south-west keeps shadowed slopes legible
          const sh2 = (dzdx * 0.45 - dzdy * 0.25 + 0.86) * nl;
          let s = 0.4 + 0.62 * sh + 0.14 * sh2;
          if (modeled) {
            // Include ambient skylight on cliffs and a weaker reflected fill.
            s = 0.7 + 0.43 * sh + 0.15 * sh2;
          }
          const alt = b === BIOME.ICE ? 0 : A9.smooth(0.42, 0.95, hk);
          let r = col[0] * s,
            g = col[1] * s,
            bl = col[2] * s;
          // Diffuse light from the snowpack keeps shaded snow blue-white.
          if (b === BIOME.ICE) {
            s = 0.73 + 0.31 * s;
            r = col[0] * s;
            g = col[1] * s;
            bl = col[2] * s;
          }
          // Exposed rock lightens with altitude.
          r += (178 - r) * alt * 0.35;
          g += (168 - g) * alt * 0.35;
          bl += (150 - bl) * alt * 0.35;
          // inked coastline: any 4-neighbour in real water (hairline straits are drawn as creeks, not ink)
          const coast =
            (i > 0 && F[k - 1] <= 0 && !hair(k - 1, i - 1, j)) ||
            (i < w - 1 && F[k + 1] <= 0 && !hair(k + 1, i + 1, j)) ||
            (j > 0 && F[k - w] <= 0 && !hair(k - w, i, j - 1)) ||
            (j < h - 1 && F[k + w] <= 0 && !hair(k + w, i, j + 1));
          if (coast) {
            r = r * 0.35 + ink[0] * 0.65;
            g = g * 0.35 + ink[1] * 0.65;
            bl = bl * 0.35 + ink[2] * 0.65;
          }
          L8[o] = r;
          L8[o + 1] = g;
          L8[o + 2] = bl;
          L8[o + 3] = 255;
          W8[o] = pal.shelf[0];
          W8[o + 1] = pal.shelf[1];
          W8[o + 2] = pal.shelf[2];
          W8[o + 3] = sprite ? 0 : 255;
        } else {
          L8[o + 3] = 0;
          if (!sprite && hair(k, i, j)) {
            // creek-like strait
            L8[o] = 62;
            L8[o + 1] = 104;
            L8[o + 2] = 116;
            L8[o + 3] = 255;
            W8[o] = 62;
            W8[o + 1] = 104;
            W8[o + 2] = 116;
            W8[o + 3] = 255;
            continue;
          }
          const d = depth ? depth[k] : 400;
          if (sprite) {
            // island shelf halo + lagoon + reef, transparent beyond
            const shelfW = Math.max(5, SL && SL.size ? Math.min(16, SL.size * 0.45) : 7);
            const sh = pal.spriteShelf || pal.shelf;
            let a = 0,
              r = sh[0],
              g = sh[1],
              bl = sh[2];
            if (SL && SL.lagoonFn && SL.lagoonFn(x, y)) {
              r = 86;
              g = 176;
              bl = 170;
              a = 0.9;
            } else if (d < shelfW) {
              a = 0.62 * Math.pow(1 - d / shelfW, 1.6);
            }
            if (SL && SL.reefFn && SL.reefFn(x, y) && terrainTexture.n2(x / 2.5, y / 2.5) > 0.2) {
              r = 150;
              g = 205;
              bl = 192;
              a = Math.max(a, 0.8);
            }
            const rip = d - 2.4 * px;
            if (Math.abs(rip) < 0.45 * px) {
              r += 40;
              g += 40;
              bl += 36;
              a = Math.max(a, 0.55);
            }
            W8[o] = r;
            W8[o + 1] = g;
            W8[o + 2] = bl;
            W8[o + 3] = 255 * a;
            continue;
          }
          if (sky) {
            const u = x / 205, v = y / 124;
            const shear = 0.4 * terrainTexture.n2(u, v);
            const cloud = Math.max(0, 0.24 + detailTexture.n2(u + shear, v - shear)
              + 0.3 * terrainTexture.n2(u * 3, v * 4 + shear)
              + 0.12 * detailTexture.n2(u * 9, v * 8));
            const haze = 0.45 + y / H * 0.42 + 0.18 * terrainTexture.n2(x / 320, y / 310);
            const shade = 1 - 0.42 * Math.exp(-d / 23);
            W8[o] = (28 + 54 * haze + 86 * cloud) * shade;
            W8[o + 1] = (49 + 65 * haze + 77 * cloud) * shade;
            W8[o + 2] = (83 + 78 * haze + 60 * cloud) * shade;
            W8[o + 3] = 255;
            continue;
          }
          if (marine) {
            marine(x, y, d, px, W8, o);
            continue;
          }
          if (substrate) {
            const sea = seas.some(s => Math.hypot((x-s.at[0])/s.rx, (y-s.at[1])/s.ry) < 1.18);
            if (chambers && !sea) {
              chambers(x, y, px, W8, o);
              continue;
            }
            const strata = terrainTexture.fbm(x / 110, y / 51, 3);
            const bands = Math.sin(y/6 + 11 * strata) * 2.8 + strata * 12 + 16 * Math.exp(-d / 9);
            W8[o] = sea ? 15 : 35 + bands;
            W8[o+1] = sea ? 62 + bands : 29 + bands;
            W8[o+2] = sea ? 77 + bands : 44 + bands;
            W8[o+3] = 255;
            continue;
          }
          const t = 1 - Math.exp(-d / 120);
          const li = Math.min(255, (t * 255) | 0) * 3;
          const lut = pal.water;
          let r = lut[li],
            g = lut[li + 1],
            bl = lut[li + 2];
          let m = 1 + 0.06 * terrainTexture.fbm(x / 160, y / 160, 3);
          if (t > 0.5) {
            m += 0.05 * (detailTexture.ridged(x / 240, y / 240, 3) - 0.5) * (t - 0.5) * 2;
          }
          // luminous filaments: open water is alive — kept faint
          const fil = detailTexture.ridged(x / 95 + 13, y / 95, 2);
          if (fil > 0.93) {
            const q = ((fil - 0.93) / 0.07) * 0.22 * (0.4 + t);
            r += (pal.filament[0] - r) * q;
            g += (pal.filament[1] - g) * q;
            bl += (pal.filament[2] - bl) * q;
          }
          r *= m;
          g *= m;
          bl *= m;
          // bathymetric contours
          const cs = [14, 40, 95, 190];
          for (let c = 0; c < cs.length; c++) {
            if (Math.abs(d - cs[c]) < 0.5 * px) {
              r += 16;
              g += 18;
              bl += 18;
            }
          }
          // classic offshore ripple lines (screen-constant spacing)
          for (let q = 1; q <= 3; q++) {
            const rd = q * 2.6 * px * (px < 1.5 ? 1.5 : 1);
            if (Math.abs(d - rd) < 0.42 * px) {
              const a = 0.32 - q * 0.07;
              r += (230 - r) * a;
              g += (236 - g) * a;
              bl += (228 - bl) * a;
            }
          }
          if (d < 0.8 * px) {
            r += (220 - r) * 0.5;
            g += (232 - g) * 0.5;
            bl += (222 - bl) * 0.5;
          }
          // standing vortices: spiral arms
          for (let v = 0; v < vort.length; v++) {
            const V = vort[v];
            const dx = x - V.x,
              dy = y - V.y;
            const dr = Math.sqrt(dx * dx + dy * dy);
            if (dr > V.r * 1.6) {
              continue;
            }
            const ang = Math.atan2(dy, dx);
            const arm = 0.5 + 0.5 * Math.cos(3 * ang * V.spin + dr / (V.r * 0.12));
            const fall = Math.pow(1 - dr / (V.r * 1.6), 1.5);
            const q = (arm - 0.5) * 0.35 * fall;
            r *= 1 + q;
            g *= 1 + q;
            bl *= 1 + q * 1.1;
            if (dr < V.r * 0.12) {
              r *= 0.55;
              g *= 0.55;
              bl *= 0.6;
            }
          }
          W8[o] = r;
          W8[o + 1] = g;
          W8[o + 2] = bl;
          W8[o + 3] = 255;
        }
      }
      if (!sprite && performance.now() - t0 > 14) {
        if (opts.cancelled && opts.cancelled()) {
          return null;
        }
        await A9.yieldFrame();
        t0 = performance.now();
      }
    }
    if (opts.pixelsOnly) return { land: L8, water: W8 };
    const lc = document.createElement("canvas");
    lc.width = w;
    lc.height = h;
    lc.getContext("2d").putImageData(land, 0, 0);
    const wc = document.createElement("canvas");
    wc.width = w;
    wc.height = h;
    wc.getContext("2d").putImageData(water, 0, 0);
    return { land: lc, water: wc, x0: grid.x0, y0: grid.y0, px: px, w: w, h: h };
  };

  // ---------------- rivers ----------------
  raster.drawRivers = function (ctx2d, rivers, x0, y0, px, colour, minW) {
    ctx2d.save();
    ctx2d.lineCap = "round";
    ctx2d.lineJoin = "round";
    ctx2d.strokeStyle = colour;
    rivers.forEach((r) => {
      const p = r.pts;
      // draw in pieces so width grows downstream
      const n = p.length;
      const pieces = Math.max(1, Math.floor(n / 6));
      for (let s = 0; s < pieces; s++) {
        const a = Math.floor((s / pieces) * (n - 1)),
          b = Math.floor(((s + 1) / pieces) * (n - 1));
        const flow = r.flow[Math.min(r.flow.length - 1, b)] || r.T;
        const wW = r.natural ? 0.75 + 0.62 * Math.sqrt(flow / r.T) : 0.55 + 0.42 * Math.sqrt(flow / r.T);
        ctx2d.lineWidth = Math.max(minW || 0.6, wW / px);
        ctx2d.beginPath();
        for (let i = a; i <= b; i++) {
          const X = (p[i][0] - x0) / px,
            Y = (p[i][1] - y0) / px;
          if (i === a) {
            ctx2d.moveTo(X, Y);
          } else {
            ctx2d.lineTo(X, Y);
          }
        }
        if (r.natural) {
          const width = ctx2d.lineWidth;
          ctx2d.strokeStyle = "rgba(18,44,49,0.54)";
          ctx2d.lineWidth += Math.min(1.5, 0.85 / px);
          ctx2d.stroke();
          ctx2d.lineWidth = width;
          ctx2d.strokeStyle = "#63b2bc";
        }
        ctx2d.stroke();
      }
    });
    ctx2d.restore();
  };

  // ---------------- overview realm raster ----------------
  const paletteOf = (realm) => A9.realms.tone(realm);
  raster.renderRealm = async function (world, realm, onProgress) {
    const R = world[realm];
    const g = R.grid;
    const depthW = new Float32Array(g.w * g.h);
    const dp = world.depthRender[realm];
    for (let k = 0; k < depthW.length; k++) {
      depthW[k] = dp[k] * g.px;
    }
    const palette = A9.world.kind === "multi-realm" ? paletteOf(realm) : realm;
    const out = await raster.shade(g, {
      palette: palette,
      chartAreas: world.chartAreas?.[realm],
      depthW: depthW,
      hyd: R.hyd,
      vortices: world.medium.vortices,
      realm: realm,
    });
    const rc = document.createElement("canvas");
    rc.width = g.w;
    rc.height = g.h;
    raster.drawRivers(
      rc.getContext("2d"),
      R.hyd.rivers,
      0,
      0,
      g.px,
      raster.palettes[palette].river,
      0.7,
    );
    out.rivers = rc;
    const seasons = A9.world.features && A9.world.features.seasons;
    if (seasons && seasons.realm === realm) {
      out.winter = seasonalMask(R, g, seasons);
    }
    return out;
  };
  // A seasonal mask: the biomes of one landmass that the cold season reclaims.
  function seasonalMask(R, g, seasons) {
    const idx = R.landmasses.findIndex((L) => L.id === seasons.landmass);
    const biomes = new Set(seasons.biomes.map(generator.biomeId));
    const mc = document.createElement("canvas");
    mc.width = g.w;
    mc.height = g.h;
    const mctx = mc.getContext("2d");
    const im = mctx.createImageData(g.w, g.h);
    for (let k = 0; k < g.w * g.h; k++) {
      if (g.id[k] === idx && g.F[k] > 0 && biomes.has(g.bio[k])) {
        const n = terrainTexture.n2((k % g.w) / 9, ((k / g.w) | 0) / 9);
        im.data[k * 4] = 222;
        im.data[k * 4 + 1] = 228;
        im.data[k * 4 + 2] = 232;
        im.data[k * 4 + 3] = 150 + 70 * n;
      }
    }
    mctx.putImageData(im, 0, 0);
    return mc;
  }

  // The medium's own view: the water that is open in every realm, and the land of any realm
  // as a flat silhouette so the water is the subject.
  raster.renderMedium = async function (world) {
    const ids = A9.realms.ids();
    const grids = ids.map((realm) => world[realm].grid);
    const { w, h, px } = grids[0];
    const depthW = new Float32Array(w * h);
    for (let k = 0; k < w * h; k++) {
      let deepest = Infinity;
      for (const realm of ids) {
        deepest = Math.min(deepest, world.depthRender[realm][k]);
      }
      depthW[k] = deepest * px;
    }
    const fF = new Float32Array(w * h);
    for (let k = 0; k < w * h; k++) {
      fF[k] = grids.some((grid) => grid.F[k] > 0) ? 1 : -1;
    }
    const fake = {
      x0: 0,
      y0: 0,
      px: px,
      w: w,
      h: h,
      F: fF,
      H: new Float32Array(w * h),
      bio: new Uint8Array(w * h),
    };
    const out = await raster.shade(fake, {
      palette: "medium",
      depthW: depthW,
      vortices: world.medium.vortices,
    });
    out.water.getContext("2d").drawImage(out.land, 0, 0);
    const sc = document.createElement("canvas");
    sc.width = w;
    sc.height = h;
    const sctx = sc.getContext("2d");
    const im = sctx.createImageData(w, h);
    const tones = ids.map((realm) => raster.palettes[paletteOf(realm)].silhouette);
    const isShore = (F, k) =>
      (k % w > 0 && F[k - 1] <= 0) ||
      F[k + 1] <= 0 ||
      (k >= w && F[k - w] <= 0) ||
      (k + w < w * h && F[k + w] <= 0);
    for (let k = 0; k < w * h; k++) {
      let r = 0,
        g = 0,
        b = 0,
        a = 0,
        covered = 0,
        edge = null;
      grids.forEach((grid, i) => {
        if (grid.F[k] <= 0) {
          return;
        }
        covered++;
        r += tones[i].fill[0];
        g += tones[i].fill[1];
        b += tones[i].fill[2];
        a += 0.16;
        if (isShore(grid.F, k)) {
          edge = tones[i].edge;
        }
      });
      if (!covered) {
        continue;
      }
      if (covered > 1) {
        r *= 0.6;
        g *= 0.6;
        b *= 0.6;
      }
      if (edge) {
        r = edge[0];
        g = edge[1];
        b = edge[2];
        a = 0.85;
      }
      im.data[k * 4] = r;
      im.data[k * 4 + 1] = g;
      im.data[k * 4 + 2] = b;
      im.data[k * 4 + 3] = Math.min(1, a) * 255;
    }
    sctx.putImageData(im, 0, 0);
    out.land = sc;
    return out;
  };

  // ---------------- sprites ----------------
  raster.renderSprite = async function (L, res, palette, opts) {
    opts = opts || {};
    const px = 1 / res;
    const g = L.frozenGrid || generator.computeLocalGrid(L, px, opts.pad || 0);
    const mask = new Uint8Array(g.w * g.h);
    for (let k = 0; k < mask.length; k++) {
      mask[k] = g.F[k] > 0 ? 1 : 0;
    }
    const dpx = generator.edt(mask, g.w, g.h);
    const depthW = new Float32Array(g.w * g.h);
    for (let k = 0; k < depthW.length; k++) {
      depthW[k] = dpx[k] * px;
    }
    const out = await raster.shade(g, { palette: palette, depthW: depthW, sprite: true, L: L });
    out.grid = g;
    // one pre-composited canvas (shelf + land) so a frame costs one drawImage per island
    const combo = document.createElement("canvas");
    combo.width = g.w;
    combo.height = g.h;
    const cc = combo.getContext("2d");
    cc.drawImage(out.water, 0, 0);
    cc.drawImage(out.land, 0, 0);
    out.combo = combo;
    // silhouette (for floating-isle undersides & shadows, and phase glints)
    const sil = document.createElement("canvas");
    sil.width = g.w;
    sil.height = g.h;
    const sctx = sil.getContext("2d");
    const im = sctx.createImageData(g.w, g.h);
    for (let k = 0; k < mask.length; k++) {
      if (mask[k]) {
        im.data[k * 4 + 3] = 255;
      }
    }
    sctx.putImageData(im, 0, 0);
    out.sil = sil;
    return out;
  };
  raster.renderIslands = async function (world, onProgress, cancelled) {
    const list = world.islands;
    let t0 = performance.now();
    for (let i = 0; i < list.length; i++) {
      const o = list[i];
      if (o.sprite) {
        continue;
      }
      o.sprite = await raster.renderSprite(o.L, generator.SPRITE_RES, paletteOf(o.realm));
      if (performance.now() - t0 > 24) {
        onProgress && onProgress(i / list.length);
        await A9.yieldFrame();
        if (cancelled && cancelled()) {
          return false;
        }
        t0 = performance.now();
      }
    }
    return true;
  };
  raster.renderAerials = async function (world) {
    for (const aerial of world.aerials) {
      for (const f of aerial.isles) {
        await renderAerialIsle(f, paletteOf(aerial.realm));
      }
    }
  };
  async function renderAerialIsle(f, palette) {
    {
      f.sprite = await raster.renderSprite(f.L, generator.SPRITE_RES, palette);
      const s = f.sprite;
      // underside: rocky keel visible beneath the rim
      const u = document.createElement("canvas");
      u.width = s.w;
      u.height = s.h;
      const uc = u.getContext("2d");
      uc.drawImage(s.sil, 0, 0);
      uc.globalCompositeOperation = "source-in";
      uc.fillStyle = "#4a3f33";
      uc.fillRect(0, 0, s.w, s.h);
      f.under = u;
      const sh = document.createElement("canvas");
      sh.width = s.w + 40;
      sh.height = s.h + 40;
      const shc = sh.getContext("2d");
      shc.filter = "blur(7px)";
      shc.drawImage(s.sil, 20, 20);
      shc.globalCompositeOperation = "source-in";
      shc.fillStyle = "rgba(6,14,18,1)";
      shc.fillRect(0, 0, sh.width, sh.height);
      f.shadow = sh;
    }
  }

  // ---------------- detail tiles (true multi-scale re-evaluation) ----------------
  raster.renderTile = async function (world, realm, rect, res, cancelled) {
    const R = world[realm];
    const px = 1 / res;
    const x0 = Math.max(0, rect[0]),
      y0 = Math.max(0, rect[1]),
      x1 = Math.min(W, rect[2]),
      y1 = Math.min(H, rect[3]);
    const w = Math.max(2, Math.ceil((x1 - x0) / px)),
      h = Math.max(2, Math.ceil((y1 - y0) / px));
    const oct = Math.min(12, 7 + Math.log2(Math.max(1, 1 / generator.RES / px)));
    const grid = world.frozen
      ? A9.foundation.detail(R.grid, { x0, y0, px, w, h })
      : await generator.computeGrid(R.ctx, x0, y0, px, w, h, oct, {
      cancelled: cancelled,
      coarse: res > 1.6 ? 2 : 1,
      coastBand: 5,
    });
    if (!grid) {
      return null;
    }
    // depth: local EDT inside the tile, capped by the overview depth so tile edges stay consistent
    const mask = new Uint8Array(w * h);
    for (let k = 0; k < mask.length; k++) {
      mask[k] = grid.F[k] > 0 ? 1 : 0;
    }
    const dpx = generator.edt(mask, w, h);
    const og = R.grid,
      od = world.depthRender[realm];
    const depthW = new Float32Array(w * h);
    for (let j = 0; j < h; j++) {
      for (let i = 0; i < w; i++) {
        const k = j * w + i;
        const x = x0 + (i + 0.5) * px,
          y = y0 + (j + 0.5) * px;
        const oi = Math.min(og.w - 1, Math.floor(x / og.px)),
          oj = Math.min(og.h - 1, Math.floor(y / og.px));
        depthW[k] = Math.min(dpx[k] * px, od[oj * og.w + oi] * og.px + 2);
      }
    }
    const palette = A9.world.kind === "multi-realm" ? paletteOf(realm) : realm;
    const out = await raster.shade(grid, {
      realm,
      palette: palette,
      chartAreas: world.chartAreas?.[realm],
      depthW: depthW,
      hyd: R.hyd,
      vortices: world.medium.vortices,
      cancelled: cancelled,
    });
    if (!out) {
      return null;
    }
    raster.drawRivers(
      out.land.getContext("2d"),
      R.hyd.rivers,
      x0,
      y0,
      px,
      raster.palettes[palette].river,
      0.8,
    );
    out.rect = [x0, y0, x0 + w * px, y0 + h * px];
    out.realm = realm;
    out.res = res;
    return out;
  };
  A9.raster = raster;
})((window.A9 = window.A9 || {}));
