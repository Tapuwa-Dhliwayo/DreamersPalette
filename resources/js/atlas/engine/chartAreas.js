// Approximate extents use washes and broken survey lines, leaving actual
// coastline ink, terrain and the interactive place names to the map engine.
const colours = {
  sea: ["#238eb5", "#9ae5e5"],
  basin: ["#030929", "#68afdb"],
  reef: ["#26b5a3", "#c6f5d5"],
  cavern: ["#392841", "#ddb889"],
  range: ["#725038", "#f5d9ae"],
  wetland: ["#648f53", "#b3d88a"],
  forest: ["#124634", "#b8d779"],
};

// Paths are world coordinates, so panning or refining a tile reuses the same
// survey. Dropping a definition releases its paths along with its area records.
const geometry = new WeakMap();

function contours(noise, area) {
  const paths = [];
  const rings = area.style === "basin" ? 7 : 5;
  for (let ring = rings; ring > 0; ring--) {
    const fraction = ring / rings;
    const outline = new Path2D();
    for (let i = 0; i < 128; i++) {
      const theta = i * Math.PI / 64;
      const x = Math.cos(theta), y = Math.sin(theta);
      const warp = noise.fbm(x, y, 3);
      const reach = fraction * (0.81 + warp * 0.29 + 0.1 * noise.n2(x * 3, y * 3 + fraction));
      outline.lineTo(area.rx * x * reach, area.ry * y * reach);
    }
    outline.closePath();
    paths.push(outline);
  }
  return paths;
}

function currents(random, { rx, ry }, relief, noise) {
  const lines = new Path2D();
  if (relief) {
    // Short drifting traces indicate flow without assigning a bearing or
    // suggesting that the centre of a charted area is a navigable route.
    const step = Math.max(52, Math.sqrt(rx * ry / 35));
    for (let row = -ry; row < ry; row += step) {
      for (let col = -rx; col < rx; col += step * 1.7) {
        const x = col + random.range(0.1, 1.6) * step;
        const y = row + random.range(0.2, 0.9) * step;
        if (Math.hypot(x / rx, y / ry) > 0.95) continue;
        const length = Math.max(16, step * random.range(0.42, 1.04));
        const turn = noise.fbm(x / 372, y / 270, 3) * 2.1;
        const dx = Math.cos(turn) * length, dy = Math.sin(turn) * length;
        const curl = random.range(-0.24, 0.24);
        lines.moveTo(x - dx, y - dy);
        lines.quadraticCurveTo(x - dy * curl, y + dx * curl, x + dx, y + dy);
        lines.moveTo(x + 0.23 * dx, y + 0.23 * dy);
        lines.lineTo(x + 0.23 * dx + dy * 0.04, y + 0.23 * dy - dx * 0.04);
      }
    }
    return lines;
  }
  const spacing = Math.max(48, ry / 4);
  for (let y = -ry + spacing / 2; y < ry; y += spacing) {
    const span = rx * Math.sqrt(1 - (y / ry) ** 2) * random.range(0.72, 1);
    const turn = random.range(-0.6, 0.6) * spacing;
    const end = y + random.range(-0.25, 0.25) * spacing;
    const tip = span * random.range(-0.4, 0.45);
    lines.moveTo(-span, y);
    lines.bezierCurveTo(-span * 0.55, y + turn, tip - span * 0.24, end, tip, end);
    lines.bezierCurveTo(tip + span * 0.21, end, span * 0.72, end - turn, span, end - turn / 2);
  }
  return lines;
}

// Small marks follow the same chart at every scale and never drift on redraw.
function symbols(area, noise, random) {
  const step = Math.max(19, Math.sqrt(area.rx * area.ry / 120));
  const marks = new Path2D();
  for (let row = -area.ry; row < area.ry; row += step) {
    for (let col = -area.rx; col < area.rx; col += step) {
      const x = col + random.range(-0.4, 0.4) * step;
      const y = row + random.range(-0.4, 0.4) * step;
      const texture = noise.n2(x / 66, y / 55);
      if (Math.hypot(x / area.rx, y / area.ry) > 0.68 + texture * 0.27) continue;
      const r = random.range(3, 8);
      switch (area.style) {
        case "range":
          marks.moveTo(x - r * random.range(1, 2), y + r);
          marks.lineTo(x, y - r);
          marks.lineTo(x + r * random.range(1, 1.7), y + r * 0.8);
          marks.moveTo(x, y - r);
          marks.lineTo(x - r * 0.3, y + r);
          break;
        case "forest":
          marks.moveTo(x, y + r);
          marks.lineTo(x, y - r);
          marks.moveTo(x - r * 0.65, y + r * 0.4);
          marks.lineTo(x, y - r);
          marks.lineTo(x + r * 0.65, y + r * 0.4);
          break;
        case "cavern":
          marks.moveTo(x, y);
          marks.lineTo(x + r, y - r);
          marks.moveTo(x + 4, y);
          marks.lineTo(x + r + 2, y - r + 2);
          break;
        case "wetland":
          marks.moveTo(x - 4, y);
          marks.lineTo(x + 4, y);
          marks.moveTo(x, y);
          marks.lineTo(x + 2, y - 5);
          break;
        case "reef":
          marks.moveTo(x - r, y);
          marks.quadraticCurveTo(x, y - r, x + r, y);
          marks.moveTo(x - r / 2, y + 3);
          marks.lineTo(x + r / 2, y + 3);
          break;
        default:
          throw new Error("Unknown chart symbol " + area.style);
      }
    }
  }
  return marks;
}

function pathsFor(A9, realm, area) {
  if (geometry.has(area)) return geometry.get(area);
  const key = ["chart", realm, area.id, area.style];
  const noise = new A9.Noise(key.join("|"));
  const paths = {};
  if (area.style === "current") {
    const profile = A9.realms.get(realm);
    paths.flow = currents(A9.Rand(key), area, profile?.seabed || profile?.oceanic, noise);
  } else {
    paths.rings = contours(noise, area);
    if (area.style !== "basin" && area.style !== "sea") {
      paths.marks = symbols(area, noise, A9.Rand(key));
    }
  }
  geometry.set(area, paths);
  return paths;
}

// Relief is illustrative. Only the relative highs and lows of recorded
// formations influence it. No depths or navigable channels are asserted.
const shelves = new WeakMap();

function seabed(A9, realm, areas) {
  if (shelves.has(areas)) return shelves.get(areas);
  const canvas = document.createElement("canvas");
  const w = canvas.width = Math.ceil(A9.W / 2);
  const h = canvas.height = Math.ceil(A9.H / 2);
  const context = canvas.getContext("2d");
  const pixels = context.createImageData(w, h);
  const noise = new A9.Noise([A9.world.seed, realm, "depth"].join("|"));
  const formations = areas.filter(a => ["range", "basin", "reef"].includes(a.style));
  const heights = new Float32Array(w * h);
  for (let y = 0; y < h; y++) {
    for (let x = 0; x < w; x++) {
      const u = x + 48 * noise.fbm(x / 205, y / 230, 3);
      const v = y + 43 * noise.fbm(x / 246 + 11, y / 204, 3);
      const ridge = 1 - Math.abs(noise.fbm(u / 170, v / 138, 5));
      let elevation = 0.3 + 0.35 * noise.fbm(u / 224, v / 180, 5) + 0.3 * ridge ** 5;
      for (const a of formations) {
        const d = ((u * 2 - a.x) / a.rx) ** 2 + ((v * 2 - a.y) / a.ry) ** 2;
        if (d < 6) elevation += (a.style === "basin" ? -0.46 : 0.46) * Math.exp(-d);
      }
      heights[y * w + x] = Math.max(0, Math.min(1, elevation));
    }
  }
  for (let i = 0; i < heights.length; i++) {
    const z = heights[i];
    const light = Math.max(-24, Math.min(24, ((heights[i + 1] ?? z) - (heights[i - 1] ?? z) +
      (heights[i + w] ?? z) - (heights[i - w] ?? z)) * 130));
    const ink = z > 0 && z < 1 && (z * 9) % 1 < 0.045 ? 7 : 0;
    pixels.data[4 * i] = 5 + 27 * z + light + ink;
    pixels.data[4 * i + 1] = 17 + 131 * z + light + ink;
    pixels.data[4 * i + 2] = 49 + 111 * z + light + ink;
    pixels.data[4 * i + 3] = 255;
  }
  context.putImageData(pixels, 0, 0);
  shelves.set(areas, canvas);
  return canvas;
}

// Recorded underground passages are distinct from sea routes on the same
// projection. Draw the proposed centreline only between two local endpoints.
function drawGalleries(ctx, profile, areas, scale) {
  const endpoints = new Map(areas.map(area => [area.id, area]));
  const path = new Path2D();
  for (const link of profile.strata.links) {
    if (link.relation !== "underground_passage" && link.relation !== "entrance") continue;
    const from = endpoints.get(link.from), to = endpoints.get(link.to);
    if (!from || !to) continue;
    const dx = to.x - from.x, dy = to.y - from.y;
    const curve = Math.min(0.18, 74 / Math.max(1, Math.hypot(dx, dy)));
    path.moveTo(from.x, from.y);
    path.bezierCurveTo(
      from.x + 0.27 * dx - dy * curve, from.y + 0.27 * dy + dx * curve,
      to.x - 0.31 * dx - dy * curve, to.y - 0.31 * dy + dx * curve, to.x, to.y,
    );
  }
  ctx.save();
  ctx.strokeStyle = "#090f20b0";
  ctx.lineWidth = Math.max(3.2 / scale, 5);
  ctx.stroke(path);
  ctx.strokeStyle = "#ffce86";
  ctx.lineWidth = Math.max(1.3 / scale, 2.1);
  ctx.setLineDash([4 / scale, 5 / scale]);
  ctx.stroke(path);
  ctx.restore();
}

export function drawChartAreas(ctx, A9, realm, areas, layer, scale) {
  const profile = A9.realms.get(realm);
  const relief = profile?.seabed;
  const marine = relief || profile?.oceanic;
  if (profile?.strata && relief === "floor" && layer === "water" && A9.app.state.layers.passages !== false) {
    drawGalleries(ctx, profile, areas, scale);
  }
  if (layer === "water" && relief && !["floor", "shelf"].includes(relief)) {
    ctx.save();
    ctx.globalAlpha = relief === "floor" ? 0.83 : 0.48;
    ctx.drawImage(seabed(A9, realm, areas), 0, 0, A9.W, A9.H);
    ctx.restore();
  }
  for (const area of areas) {
    if (!(area.rx > 0 && area.ry > 0)) continue;
    if (profile?.strata && ["range", "cavern", "reef", "basin", "sea", "trench"].includes(area.style)) continue;
    if (marine && ["sea", "reef", "basin", "range", "trench"].includes(area.style)) continue;
    const water = ["sea", "reef", "basin", "current"].includes(area.style);
    if (water !== (layer === "water")) continue;
    if (area.style === "orbit") {
      ctx.save();
      ctx.strokeStyle = "#f4de9ab0";
      ctx.lineWidth = 1.15 / scale;
      ctx.setLineDash([8 / scale, 5 / scale]);
      ctx.beginPath();
      ctx.ellipse(area.x, area.y, area.rx, area.ry, 0, 0, Math.PI * 2);
      ctx.stroke();
      ctx.restore();
      continue;
    }
    if (area.style !== "current" && !Object.hasOwn(colours, area.style)) continue;
    const paths = pathsFor(A9, realm, area);
    ctx.save();
    ctx.beginPath();
    ctx.rect(0, 0, A9.W, A9.H);
    ctx.clip();
    ctx.translate(area.x, area.y);
    if (paths.flow) {
      const ink = ctx.createLinearGradient(-area.rx, 0, area.rx, 0);
      ink.addColorStop(0, "#8cdcd400");
      ink.addColorStop(0.5, "#8cdcd465");
      ink.addColorStop(1, "#8cdcd400");
      ctx.strokeStyle = ink;
      ctx.lineWidth = Math.max(1 / scale, 0.9);
      ctx.stroke(paths.flow);
    } else {
      const [wash, ink] = colours[area.style];
      if (water) {
        const radius = Math.max(area.rx, area.ry) * 1.55;
        const gradient = ctx.createRadialGradient(0, 0, 0, 0, 0, radius);
        gradient.addColorStop(0, wash + "c0");
        gradient.addColorStop(0.55, wash + "60");
        gradient.addColorStop(1, wash + "00");
        ctx.fillStyle = gradient;
        ctx.fillRect(-radius, -radius, radius * 2, radius * 2);
      }
      ctx.fillStyle = wash;
      ctx.strokeStyle = ink;
      ctx.lineWidth = Math.max(0.85 / scale, 0.55);
      ctx.setLineDash([7, 4, 2, 3]);
      for (const ring of paths.rings) {
        ctx.globalAlpha = 0.19;
        ctx.fill(ring);
        ctx.globalAlpha = 0.52;
        ctx.stroke(ring);
      }
      if (paths.marks) {
        ctx.setLineDash([]);
        ctx.globalAlpha = 0.63;
        ctx.lineWidth = 1.6;
        ctx.stroke(paths.marks);
      }
    }
    ctx.restore();
  }
}
