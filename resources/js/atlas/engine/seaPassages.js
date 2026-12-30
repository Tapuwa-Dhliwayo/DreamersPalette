// Snap each endpoint to open water facing the other endpoint. An inland lake
// or an unrelated shore on the opposite side of the chart is not a harbour.
function approach(cost, origin, destination) {
  let best = Infinity;
  let site;
  const limit = Math.max(4 * cost.c, (origin.r || 0) * 1.7);
  for (let k = 0; k < cost.cost.length; k++) {
    if (!Number.isFinite(cost.cost[k]) || (cost.comp && cost.comp[k] !== cost.main)) continue;
    const x = (k % cost.w + 0.5) * cost.c;
    const y = (Math.floor(k / cost.w) + 0.5) * cost.c;
    const distance = Math.hypot(x - origin.x, y - origin.y);
    if (distance > limit) continue;
    const score = distance + 0.8 * Math.hypot(x - destination.x, y - destination.y);
    if (score < best) {
      site = [x, y];
      best = score;
    }
  }
  return site;
}

// Check the final polyline against the generated snapshot. The navigation
// grid is coarser than the coastline and only approximates island footprints.
function clear(world, realm, line) {
  if (!line || line.length < 2) return false;
  const grid = world[realm].grid;
  const islands = world.islands.filter(o => o.realm === realm);
  for (let i = 1; i < line.length; i++) {
    const [x, y] = line[i-1];
    const dx = line[i][0] - x, dy = line[i][1] - y;
    const steps = Math.max(1, Math.ceil(Math.hypot(dx, dy)));
    for (let step = 0; step <= steps; step++) {
      const u = x + step / steps * dx, v = y + step / steps * dy;
      const a = Math.floor((u - grid.x0) / grid.px), b = Math.floor((v - grid.y0) / grid.px);
      if (a < 0 || b < 0 || a >= grid.w || b >= grid.h || grid.F[b * grid.w + a] > 0) return false;
      for (const { home, L } of islands) {
        const lx = u - home.x, ly = v - home.y;
        if (lx >= L.bbox[0] && lx <= L.bbox[2] && ly >= L.bbox[1] && ly <= L.bbox[3] && L.F(lx, ly, 5) > 0) return false;
      }
    }
  }
  return true;
}

// Use the final shoreline, including inland seas. A path over open water
// needs its own bridge or ferry evidence and cannot be proposed as a road.
function roadGrid(A9, { grid, hyd }) {
  const { w, h, px, F, H } = grid;
  const cost = new Float32Array(F.length).fill(Infinity);
  for (let i = 0; i < F.length; i++) {
    if (F[i] <= 0) continue;
    const x = (i % w + 0.5) * px, y = (Math.floor(i / w) + 0.5) * px;
    if (hyd && A9.gen.lakeCover(hyd, x, y) > 0.5) continue;
    cost[i] = 1 + Math.max(0, (H?.[i] || 0) - 0.35) * 7;
  }
  return { w, h, c: px, cost };
}

function road(A9, grid, a, b) {
  if (!a || !b) return null;
  const line = A9.gen.astar(grid, a.x, a.y, b.x, b.y, { wrapX: false, smooth: false })?.pts;
  if (!line || line.length < 2) return null;
  for (let i = 1; i < line.length; i++) {
    const [x, y] = line[i - 1];
    const dx = line[i][0] - x, dy = line[i][1] - y;
    const steps = Math.ceil(Math.hypot(dx, dy) * 2 / grid.c);
    for (let step = 0; step <= steps; step++) {
      const t = step / Math.max(1, steps);
      const index = Math.floor((y + dy * t) / grid.c) * grid.w + Math.floor((x + dx * t) / grid.c);
      if (!Number.isFinite(grid.cost[index])) return null;
    }
  }
  return line;
}

// A sky corridor visits local sectors of several hosts. Its stops follow
// the charted islands even when the generator shifts a group away from land.
function skyCorridor(world, stops, point) {
  const visits = [];
  for (const { host, signs: [dx, dy] } of stops) {
    const at = point(host);
    if (!at) continue;
    const members = world.islands.filter(isle => isle.group === host);
    const mean = axis => members.reduce((sum, isle) => sum + isle.home[axis], 0) / members.length;
    const centre = members.length ? { x: mean("x"), y: mean("y") } : at;
    const span = Math.max(1, at.r || 0, ...members.map(({ home }) => Math.hypot(home.x - centre.x, home.y - centre.y)));
    visits.push({ host, centre, span, at: [centre.x + dx * span * 0.4, centre.y + dy * span * 0.4] });
  }
  if (visits.length !== stops.length) return [];
  // Travel order is unspecified. Start at one extreme and use the nearest
  // remaining stop, with stable tie breaking from the accepted readings.
  visits.sort((a, b) => a.at[0] - b.at[0] || a.at[1] - b.at[1]);
  const ordered = [visits.shift()];
  while (visits.length) {
    const [x, y] = ordered.at(-1).at;
    const distance = stop => Math.hypot(stop.at[0] - x, stop.at[1] - y);
    visits.sort((a, b) => distance(a) - distance(b));
    ordered.push(visits.shift());
  }
  return ordered;
}

export function chartPassages(A9, world) {
  const passages = [];
  const name = id => A9.rules.entities[id]?.name || id;
  const point = id => world.features.settlements.find(site => site.entity === id)
    || world.placements[id] || A9.rules.entities[id]?.position;
  function record(realm, id, label, line) {
    passages.push({ realm, id, label, line: clear(world, realm, line) ? line : null });
  }
  for (const { id, realm, passage } of A9.anchors.landmasses) {
    if (passage?.length) record(realm, id, name(id), passage);
  }
  for (const { id, seaLinks, roads, corridors } of A9.realms.list()) {
    for (const corridor of corridors || []) {
      const visits = skyCorridor(world, corridor.stops, point);
      const line = visits.length >= 2 ? visits.map(stop => stop.at) : null;
      passages.push({ realm: id, air: true, id: corridor.id, visits, line });
    }
    if (roads?.length) {
      const grid = roadGrid(A9, world[id]);
      for (const { id: key, ends: [from, to] } of roads) {
        const line = road(A9, grid, point(from), point(to));
        const label = key ? name(key) : name(from) + " to " + name(to);
        passages.push({ realm: id, land: true, id: key || from + ":" + to, label, line });
      }
    }
    const cost = world.features.cost[id];
    for (const [from, to] of seaLinks || []) {
      const a = point(from), b = point(to);
      let line;
      if (a && b && cost) {
        const start = approach(cost, a, b), end = approach(cost, b, a);
        if (start && end && (start[0] !== end[0] || start[1] !== end[1])) {
          line = A9.gen.astar(cost, ...start, ...end, { wrapX: false })?.pts;
        }
      }
      record(id, from + ":" + to, name(from) + " to " + name(to), line);
    }
  }
  return passages;
}
