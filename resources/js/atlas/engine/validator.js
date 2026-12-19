/* validator — live canon checks against the generated draft.
 * The checks are the world's own: rules.json lists them as `canonChecks`, each of one of a
 * closed set of types, and this file interprets them. Each check cites the rule it
 * enforces. A failing check never "fixes" the world silently: it is shown to the author,
 * who decides. */
(function (A9) {
  "use strict";

  const validator = {};
  function components(grid, wrapY) {
    const w = grid.w,
      h = grid.h,
      F = grid.F;
    const lab = new Int32Array(w * h).fill(-1);
    const comps = [];
    const stack = new Int32Array(w * h);
    for (let k = 0; k < w * h; k++) {
      if (F[k] <= 0 || lab[k] >= 0) {
        continue;
      }
      const id = comps.length;
      let sp = 0;
      stack[sp++] = k;
      lab[k] = id;
      let n = 0,
        top = false,
        bottom = false;
      while (sp) {
        const c = stack[--sp];
        n++;
        const i = c % w,
          j = (c / w) | 0;
        if (j === 0) {
          top = true;
        }
        if (j === h - 1) {
          bottom = true;
        }
        const nb = [
          [i + 1, j],
          [i - 1, j],
          [i, j + 1],
          [i, j - 1],
        ];
        for (const q of nb) {
          let ii = q[0],
            jj = q[1];
          if (wrapY) {
            jj = (jj + h) % h;
          }
          if (ii < 0 || jj < 0 || ii >= w || jj >= h) {
            continue;
          }
          const kk = jj * w + ii;
          if (F[kk] > 0 && lab[kk] < 0) {
            lab[kk] = id;
            stack[sp++] = kk;
          }
        }
      }
      comps.push({ id: id, cells: n, area: n * grid.px * grid.px, top: top, bottom: bottom });
    }
    return comps;
  }
  const percent = (share) => Math.round(share * 100) + "%";
  const countOf = (bio, names) =>
    names.reduce((total, name) => total + (bio[A9.gen.biomeId(name)] || 0), 0);
  const statsOf = (world, id) => {
    const def = A9.anchors.landmass(id);
    return world[def.realm].stats.byId[id];
  };

  // Where a settlement stands, or a labelled place is named, on the map: its resolved position, else its label point.
  const placePoint = (world, id) => {
    const feature = world.sites?.find(f => f.id === id);
    if (feature) {
      const host = world.features.settlements.find(s => s.id === feature.host);
      return host || { x: feature.at[0], y: feature.at[1] };
    }
    const settlement = world.features.settlements.find((entry) => entry.id === id);
    if (settlement) {
      return { x: settlement.x, y: settlement.y };
    }
    for (const def of A9.anchors.landmasses) {
      const label = (def.labels || []).find((entry) => entry.entity === id && entry.at && typeof entry.at.x === "number");
      if (label) {
        return { x: label.at.x, y: label.at.y };
      }
    }
    return null;
  };

  // The grid index of a landmass and the grid of its realm.
  const gridOf = (world, id) => {
    const def = A9.anchors.landmass(id);
    const R = world[def.realm];
    return { grid: R.grid, index: R.landmasses.findIndex((L) => L.id === id), landmasses: R.landmasses };
  };
  function biomeArea(world, landmass, area) {
    const { grid, index } = gridOf(world, landmass);
    const { px, w, h, x0, y0 } = grid;
    const [x, y] = area.at;
    const bio = [];
    let cells = 0;
    const left = Math.max(0, Math.floor((x - area.rx - x0) / px));
    const right = Math.min(w - 1, Math.floor((x + area.rx - x0) / px));
    const top = Math.max(0, Math.floor((y - area.ry - y0) / px));
    const bottom = Math.min(h - 1, Math.floor((y + area.ry - y0) / px));
    for (let j = top; j <= bottom; j++) {
      const dy = ((j + 0.5) * px + y0 - y) / area.ry;
      for (let i = left; i <= right; i++) {
        const dx = ((i + 0.5) * px + x0 - x) / area.rx;
        const cell = j * w + i;
        if (dx * dx + dy * dy > 1 || grid.F[cell] <= 0 || grid.id[cell] !== index) continue;
        const biome = grid.bio[cell];
        bio[biome] = (bio[biome] || 0) + 1;
        cells++;
      }
    }
    return { bio, cells };
  }

  function islandClearance() {
    const samples = new Map();
    const coast = (island) => {
      if (samples.has(island)) return samples.get(island);
      const [left, top, right, bottom] = island.L.bbox;
      const points = [];
      for (let y = top; y <= bottom; y += 2) {
        for (let x = left; x <= right; x += 2) {
          if (island.L.F(x, y, 5) > 0) points.push([x, y]);
        }
      }
      samples.set(island, points);
      return points;
    };
    // Project the sampled land onto the line between island centres to measure a clear channel.
    return (a, b) => {
      const dx = b.home.x - a.home.x;
      const dy = b.home.y - a.home.y;
      const distance = Math.hypot(dx, dy);
      const first = coast(a), second = coast(b);
      if (!distance || !first.length || !second.length) return 0;
      const reach = (points, sign) => points.reduce((max, [x, y]) => Math.max(max, sign * (x * dx + y * dy) / distance), 0);
      return distance - reach(first, 1) - reach(second, -1);
    };
  }
  // Where land of landmass `index` touches land of landmass `other`: clusters of touching
  // cells (8-connected), each with its longest extent in map units. A narrow bridge between
  // two regions is one short line of contact; a broad join is a long one.
  function landContacts(grid, index, other) {
    const w = grid.w,
      h = grid.h,
      cells = w * h,
      owner = grid.id;
    const touching = new Uint8Array(cells);
    for (let k = 0; k < cells; k++) {
      if (grid.F[k] <= 0 || owner[k] !== index) {
        continue;
      }
      const i = k % w;
      for (const q of [i < w - 1 ? k + 1 : -1, i > 0 ? k - 1 : -1, k + w < cells ? k + w : -1, k - w >= 0 ? k - w : -1]) {
        if (q >= 0 && grid.F[q] > 0 && owner[q] === other) {
          touching[k] = 1;
          touching[q] = 1;
        }
      }
    }
    const extents = [];
    const stack = [];
    for (let k = 0; k < cells; k++) {
      if (touching[k] !== 1) {
        continue;
      }
      let x0 = w,
        x1 = 0,
        y0 = h,
        y1 = 0;
      touching[k] = 2;
      stack.push(k);
      while (stack.length) {
        const c = stack.pop();
        const ci = c % w,
          cj = (c / w) | 0;
        x0 = Math.min(x0, ci);
        x1 = Math.max(x1, ci);
        y0 = Math.min(y0, cj);
        y1 = Math.max(y1, cj);
        for (let dj = -1; dj <= 1; dj++) {
          for (let di = -1; di <= 1; di++) {
            const ni = ci + di,
              nj = cj + dj;
            if (ni < 0 || nj < 0 || ni >= w || nj >= h) {
              continue;
            }
            if (touching[nj * w + ni] === 1) {
              touching[nj * w + ni] = 2;
              stack.push(nj * w + ni);
            }
          }
        }
      }
      extents.push({
        extent: Math.hypot(x1 - x0 + 1, y1 - y0 + 1) * grid.px,
        x: ((x0 + x1 + 1) / 2) * grid.px,
        y: ((y0 + y1 + 1) / 2) * grid.px,
      });
    }
    return extents;
  }
  // Does land of landmass `index` reach land of any of the `targets` over land alone?
  function landReaches(grid, index, targets) {
    const w = grid.w,
      h = grid.h,
      F = grid.F,
      owner = grid.id;
    const reached = new Set();
    const seen = new Uint8Array(w * h);
    const stack = [];
    for (let k = 0; k < w * h; k++) {
      if (F[k] > 0 && owner[k] === index) {
        seen[k] = 1;
        stack.push(k);
      }
    }
    while (stack.length) {
      const c = stack.pop();
      if (owner[c] !== index && targets.includes(owner[c])) {
        reached.add(owner[c]);
      }
      const i = c % w;
      const neighbours = [i < w - 1 ? c + 1 : -1, i > 0 ? c - 1 : -1, c + w < w * h ? c + w : -1, c - w >= 0 ? c - w : -1];
      for (const q of neighbours) {
        if (q >= 0 && !seen[q] && F[q] > 0) {
          seen[q] = 1;
          stack.push(q);
        }
      }
    }
    return reached;
  }

  function waterReachesEdge(grid, x, y, wrapY) {
    const { w, h, F, px, x0, y0 } = grid;
    const col = Math.floor((x - x0) / px);
    const row = Math.floor((y - y0) / px);
    const start = row * w + col;
    const seen = new Uint8Array(F.length);
    const stack = [start];
    seen[start] = 1;
    while (stack.length) {
      const cell = stack.pop();
      const i = cell % w;
      const j = Math.floor(cell / w);
      if (i === 0 || i === w - 1 || (!wrapY && (j === 0 || j === h - 1))) {
        return true;
      }
      const above = ((j + h - 1) % h) * w + i;
      const below = ((j + 1) % h) * w + i;
      for (const next of [cell - 1, cell + 1, above, below]) {
        if (!seen[next] && F[next] <= 0) {
          seen[next] = 1;
          stack.push(next);
        }
      }
    }
    return false;
  }

  // Each check type reads the world and returns {ok, detail}.
  const CHECKS = {
    oceanDominates(check, world) {
      const water = {};
      A9.realms.ids().forEach((realm) => {
        let islandArea = 0;
        world.islands
          .filter((o) => o.realm === realm)
          .forEach((o) => {
            islandArea += Math.PI * Math.pow(o.L.size || 8, 2) * 0.6;
          });
        water[realm] = 1 - world[realm].stats.landFraction - islandArea / (A9.W * A9.H);
      });
      return {
        ok: A9.realms.ids().every((realm) => water[realm] > check.min[realm]),
        detail: A9.realms
          .list()
          .map((realm) => realm.label + " " + percent(water[realm.id]) + " water")
          .join(" · "),
      };
    },
    present(check, world) {
      const missing = A9.anchors.landmasses
        .filter((def) => def.required)
        .filter((def) => {
          const stat = world[def.realm].stats.byId[def.id];
          return !(stat && stat.area > 0);
        })
        .map((def) => def.id);
      return {
        ok: missing.length === 0,
        detail: missing.length ? "Missing: " + missing.join(", ") : check.summary,
      };
    },
    larger(check) {
      const world = A9.app.world;
      const subject = statsOf(world, check.subject).area;
      const ratios = check.than.map((id) => subject / Math.max(1, statsOf(world, id).area));
      return {
        ok: ratios.every((ratio) => ratio >= check.factor),
        detail:
          check.subject +
          " is " +
          check.than.map((id, i) => ratios[i].toFixed(1) + "x " + id).join(", ") +
          " (draft ratio, not a measurement)",
      };
    },
    zoneBiomes(check, world) {
      const def = A9.anchors.landmass(check.landmass);
      const R = world[def.realm];
      const stat = R.stats.byId[check.landmass];
      const L = R.landmasses.find((landmass) => landmass.id === check.landmass);
      const fractions = check.expect.map((rule) => {
        const here = countOf(rule.side === "north" ? stat.bioN : stat.bioS, rule.biomes);
        const there = countOf(rule.side === "north" ? stat.bioS : stat.bioN, rule.biomes);
        return here / Math.max(1, here + there);
      });
      const span = stat.maxY - stat.minY;
      const divide = (L.divideY - stat.minY) / Math.max(1, span);
      const present = countOf(stat.bio, check.present || []);
      const holds =
        (!check.present || present > 0) &&
        check.expect.every((rule, i) => fractions[i] > rule.minShare) &&
        divide > check.divide[0] &&
        divide < check.divide[1];
      return {
        ok: holds,
        detail:
          check.expect.map((rule, i) => percent(fractions[i]) + " " + rule.label).join(" · ") +
          " · divide at " +
          percent(divide) +
          " of the continent's height",
      };
    },
    hasBiomes(check, world) {
      const def = A9.anchors.landmass(check.landmass);
      const stat = check.area ? biomeArea(world, check.landmass, check.area) : statsOf(world, check.landmass);
      const fractions = check.groups.map((group) => countOf(stat.bio, group.biomes) / Math.max(1, stat.cells));
      const port = !check.needsPort || world.features.ports.some((p) => p.state === check.landmass);
      return {
        ok: port && check.groups.every((group, i) => fractions[i] > group.minShare),
        detail: check.groups.map((group, i) => percent(fractions[i]) + " " + group.label).join(" · "),
        realm: def.realm,
      };
    },
    polar(check, world) {
      const fractions = check.bands.map((band) => {
        const stat = statsOf(world, band.landmass);
        return countOf(stat.bio, band.biomes) / Math.max(1, stat.cells);
      });
      return {
        ok: check.bands.every((band, i) => fractions[i] > band.minShare),
        detail:
          check.bands.map((band, i) => percent(fractions[i]) + " " + band.label).join(" · ") +
          (check.note ? " · " + check.note : ""),
      };
    },
    between(check, world, state) {
      const site = A9.anchors.get(state, check.subject);
      const a = statsOf(world, check.a),
        b = statsOf(world, check.b);
      const dx = b.cx - a.cx,
        dy = b.cy - a.cy,
        length2 = dx * dx + dy * dy;
      const along = ((site.x - a.cx) * dx + (site.y - a.cy) * dy) / length2;
      const across = Math.abs((site.x - a.cx) * dy - (site.y - a.cy) * dx) / Math.sqrt(length2);
      return {
        ok:
          along > check.along[0] &&
          along < check.along[1] &&
          across < Math.sqrt(length2) * check.perp,
        detail: "fraction along the " + check.a + " to " + check.b + " line: " + along.toFixed(2),
      };
    },
    routeCrosses(check, world) {
      const aerial = world.aerials.find((entry) => entry.id === check.aerial);
      const def = A9.anchors.landmass(check.landmass);
      const R = world[def.realm];
      const index = R.landmasses.findIndex((L) => L.id === check.landmass);
      let over = 0;
      aerial.route.forEach((p) => {
        const sample = A9.gen.sampleGrid(R.grid, p[0], p[1]);
        if (sample && sample.F > check.interior && sample.id === index) {
          over++;
        }
      });
      return {
        ok: over > check.min - 1 && aerial.isles.length > 0,
        detail:
          over +
          " route samples over the interior of " +
          check.landmass +
          " · " +
          aerial.isles.length +
          " isles aloft",
      };
    },
    onlyContinent(check, world) {
      const grid = world[check.realm].grid;
      const big = components(grid, A9.realms.isWrapped(check.realm)).filter(
        (c) => c.area > check.minArea,
      );
      const continent = big[0];
      let inter = 0,
        union = 0;
      for (let i = 0; i < grid.w; i++) {
        const top = grid.F[i] > 0,
          bottom = grid.F[(grid.h - 1) * grid.w + i] > 0;
        if (top && bottom) {
          inter++;
        }
        if (top || bottom) {
          union++;
        }
      }
      const continuity = union ? inter / union : 0;
      const mark = (yes) => (yes ? "yes" : "no");
      return {
        ok:
          big.length === 1 && continent && continent.top && continent.bottom && continuity > check.seam,
        detail:
          big.length +
          " continent-sized landmass(es) · touches top " +
          mark(continent && continent.top) +
          " bottom " +
          mark(continent && continent.bottom) +
          " · seam continuity " +
          percent(continuity),
      };
    },
    centredOn(check, world) {
      const def = A9.anchors.landmass(check.landmass);
      const sample = A9.gen.sampleGrid(world[def.realm].grid, def.anchor.x, 1);
      return {
        ok: !!sample && sample.F > 0,
        detail: "centre on the seam at the map's top/bottom edge",
      };
    },
    positions(check, world) {
      const found = world.islands.filter((o) => o.group === check.island);
      return {
        ok: found.length === 1 && found[0].positions && found[0].positions.length === check.count,
        detail: found.length ? "A and B tracked" : "missing",
      };
    },
    separate(check, world) {
      const zones = world.zones || {};
      const overlapping = [];
      for (let a = 0; a < check.ids.length; a++) {
        for (let b = a + 1; b < check.ids.length; b++) {
          const first = zones[check.ids[a]],
            second = zones[check.ids[b]];
          if (!first || !second) {
            continue;
          }
          if (
            first.some((p) => A9.pointInPoly(p[0], p[1], second)) ||
            second.some((p) => A9.pointInPoly(p[0], p[1], first))
          ) {
            overlapping.push(check.ids[a] + "/" + check.ids[b]);
          }
        }
      }
      return {
        ok: overlapping.length === 0 && check.ids.every((id) => zones[id]),
        detail: overlapping.length
          ? "overlap: " + overlapping.join(", ")
          : check.ids.length + " distinct territories",
      };
    },
    movement(check, world) {
      const frozen = world.islands.filter((o) => o.group === check.frozen);
      const drifting = world.islands.filter((o) => o.behaviour === "drift").length;
      const phasing = world.islands.filter((o) => o.behaviour === "phase").length;
      return {
        ok: frozen.length > 0 && frozen.every((o) => o.behaviour === "frozen") && drifting > 0 && phasing > 0,
        detail: drifting + " drifting · " + phasing + " phase-jumping · " + check.frozen + " frozen",
      };
    },
    sunLonger(check) {
      const result = A9.sim.scheduleCheck(check.sun);
      const detail = A9.realms
        .list()
        .map(
          (realm) =>
            realm.label +
            ": " +
            A9.world.calendar.suns
              .map((sun) => sun.label + " " + result.months[sun.id][realm.id])
              .join(" / "),
        )
        .join(" · ");
      return { ok: result.ok, detail: detail + " months (illustrative schedule)" };
    },
    calendar(check, world, state) {
      const first = A9.world.calendar.suns[0];
      return {
        ok:
          state.celestial.moons.length === check.moons &&
          state.celestial.suns[first.id].length === check.months,
        detail: "presence and illumination tracked separately",
      };
    },
    located(check, world) {
      const stat = statsOf(world, check.subject);
      const across = stat.cx / A9.W,
        down = stat.cy / A9.H;
      const holds = (value, bounds) => !bounds || (value > bounds[0] && value < bounds[1]);
      const where = [
        check.x ? "across " + percent(across) : "",
        check.y ? "down " + percent(down) : "",
      ].filter(Boolean);
      return {
        ok: holds(across, check.x) && holds(down, check.y),
        detail: check.subject + " sits " + where.join(" and ") + " of the map (draft centre of mass)",
      };
    },
    relative(check, world) {
      const subject = statsOf(world, check.subject),
        other = statsOf(world, check.of);
      const margin = (check.margin === undefined ? 0.06 : check.margin) * A9.W;
      let offset;
      switch (check.direction) {
        case "west":
          offset = other.cx - subject.cx;
          break;
        case "east":
          offset = subject.cx - other.cx;
          break;
        case "north":
          offset = other.cy - subject.cy;
          break;
        case "south":
          offset = subject.cy - other.cy;
          break;
        default:
          throw new Error("Unknown direction in a relative check: " + check.direction);
      }
      return {
        ok: offset > margin,
        detail:
          check.subject + " lies " + check.direction + " of " + check.of + " by " + Math.round(offset) + " map units",
      };
    },
    above(check, world) {
      const aerial = world.aerials.find((entry) => entry.id === check.subject);
      const group = world.islands.filter((o) => o.group === check.subject);
      const own = A9.anchors.landmass(check.subject);
      const surface = own && A9.gen.SURFACE_ROLES.includes(own.role) ? statsOf(world, check.subject) : null;
      const placed = aerial || surface || group.length ? null : placePoint(world, check.subject);
      const points = aerial
        ? aerial.route.map((p) => ({ x: p[0], y: p[1] }))
        : surface
          ? [{ x: surface.cx, y: surface.cy }]
          : placed
            ? [placed]
            : group.map((o) => o.home);
      const centre = points.reduce((sum, p) => ({ x: sum.x + p.x / points.length, y: sum.y + p.y / points.length }), { x: 0, y: 0 });
      if (check.within !== undefined) {
        // the target is a settlement or a labelled place: within reach of its point, not within a footprint
        const submerged = world.sites?.find(f => f.kind === 'submerged' && f.id === check.subject && f.host === check.landmass);
        const label = submerged && A9.anchors.inRealm('surface').flatMap(def => def.labels || [])
          .find(l => l.entity === check.landmass && l.at.type === 'open-water');
        const target = label ? A9.gen.openWaterLabel(world.surface, label.at) : placePoint(world, check.landmass);
        const matching = own?.footprints?.filter(f => f.host === check.landmass);
        let distance = target && points.length ? Math.hypot(centre.x - target.x, centre.y - target.y) : Infinity;
        if (target && matching?.length) {
          const {grid, landmasses, index} = gridOf(world, own.id);
          distance = Infinity;
          for (const f of matching) {
            const [x,y] = f.at;
            for (let py = y-f.r; py <= y+f.r; py+=grid.px) {
              for (let px = x-f.r; px <= x+f.r; px+=grid.px) {
                const cell = A9.gen.sampleGrid(grid, px, py);
                if (cell?.F > 0 && landmasses[index].F(px, py, 7) > 0)
                  distance = Math.min(distance, Math.hypot(px-target.x, py-target.y));
              }
            }
          }
        }
        return {
          ok: distance <= check.within,
          detail: distance === Infinity
            ? check.subject + " or " + check.landmass + " has no position on the map"
            : check.subject + " is " + Math.round(distance) + " map units from " + check.landmass + " (within " + check.within + " is required; a position on the map, not a height or depth)",
        };
      }
      const stat = statsOf(world, check.landmass);
      const projected = own?.footprints?.filter(f => f.host === check.landmass);
      if (projected?.length) {
        const host = gridOf(world, check.landmass);
        const cavern = gridOf(world, check.subject);
        let overlap = 0;
        for (let i = 0; i < host.grid.F.length; i++) {
          if (host.grid.id[i] !== host.index || host.grid.F[i] <= 0 || cavern.grid.F[i] <= 0) continue;
          const x = (i % host.grid.w + 0.5) * host.grid.px;
          const y = (Math.floor(i / host.grid.w) + 0.5) * host.grid.px;
          if (projected.some(p => Math.hypot(p.at[0]-x,p.at[1]-y) < p.r) &&
              cavern.landmasses[cavern.index].F(x,y,7) > 0) overlap++;
        }
        return { ok: overlap > 0, detail: overlap + " generated cavern cells beneath this host" };
      }
      return {
        ok:
          points.length > 0 &&
          centre.x > stat.minX &&
          centre.x < stat.maxX &&
          centre.y > stat.minY &&
          centre.y < stat.maxY,
        detail: check.subject + " is centred within the map footprint of " + check.landmass + " (a position on the map, not a height or depth)",
      };
    },
    continentalRegion(check, world) {
      const point = placePoint(world, check.subject);
      const { grid, index, landmasses } = gridOf(world, check.landmass);
      const anchor = landmasses[index]?.anchor;
      if (!point || !anchor) {
        return { ok: false, detail: "The region or its host continent is missing." };
      }
      const [rx, ry] = check.radius || [12, 12];
      const onHost = [[0, 0], [rx, 0], [-rx, 0], [0, ry], [0, -ry]].filter(([dx, dy]) => {
        const sample = A9.gen.sampleGrid(grid, point.x + dx, point.y + dy);
        return sample?.F > 0 && sample.id === index;
      }).length;
      const signedDistance = {
        north: anchor.y - point.y,
        south: point.y - anchor.y,
        east: point.x - anchor.x,
        west: anchor.x - point.x,
      }[check.side];
      return { ok: onHost >= 3 && signedDistance > 0, detail: onHost + " of 5 points on the host's land, " + check.side + " of its anchor." };
    },
    skySpacing(check, world) {
      const groups = check.formations.map((id) => [id, world.islands.filter((island) => island.group === id)]);
      const name = (id) => A9.rules.entities[id]?.name || id;
      const clearance = islandClearance();
      const crowded = groups.filter(([, islands]) => !islands.length).map(([id]) => name(id) + " is missing");
      for (let a = 0; a < groups.length; a++) {
        const [formation, islands] = groups[a];
        if (islands.some((first, index) => islands.slice(index + 1).some((second) => clearance(first, second) < 3))) {
          crowded.push(name(formation) + " has crowded islands");
        }
        for (let b = a + 1; b < groups.length; b++) {
          const [first, firstIslands] = groups[a];
          const [second, secondIslands] = groups[b];
          const touches = firstIslands.some((i) => secondIslands.some((j) => clearance(i, j) < 5));
          if (touches) crowded.push(name(first) + " / " + name(second));
        }
      }
      return { ok: crowded.length === 0, detail: crowded.length ? crowded.join(" · ") : "Generated islands have space between formations." };
    },
    harbourChannel(check, world) {
      const islands = world.islands.filter((island) => island.group === check.group);
      const harbours = islands.filter((island) => island.harbour);
      if (harbours.length !== 2) return { ok: false, detail: "Both harbour islands are required." };
      const clearance = islandClearance();
      const gap = clearance(...harbours);
      const crowded = islands.some((first, index) => islands.slice(index + 1).some((second) => clearance(first, second) < 5));
      return { ok: gap >= 12 && !crowded, detail: Math.max(0, Math.round(gap)) + " map units between harbour shores." };
    },
    apart(check, world) {
      // the open water between two landmasses, measured between their bounding boxes
      const first = statsOf(world, check.subject),
        second = statsOf(world, check.of);
      const gapX = Math.max(0, first.minX - second.maxX, second.minX - first.maxX);
      const gapY = Math.max(0, first.minY - second.maxY, second.minY - first.maxY);
      const gap = Math.hypot(gapX, gapY);
      return {
        ok: gap > check.min * A9.W,
        detail: check.subject + " and " + check.of + " are " + Math.round(gap) + " map units of open water apart",
      };
    },
    joined(check, world) {
      // The two landmasses meet by land, and only where a bridge of theirs runs. Along a narrow
      // neck the cells can change owner more than once, so several contacts on one bridge are one
      // connection. Without a bridge, exactly one narrow meeting place is required.
      const first = gridOf(world, check.a),
        second = gridOf(world, check.b);
      const contacts = landContacts(first.grid, first.index, second.index);
      const bridges = [check.a, check.b].flatMap((id) => (A9.anchors.landmass(id) || {}).bridges || []);
      if (!contacts.length) {
        return { ok: false, detail: check.a + " and " + check.b + " do not meet by land" };
      }
      if (bridges.length) {
        const off = contacts.filter(
          (c) => !bridges.some((b) => A9.gen.polyDist(c.x, c.y, [b.from[0], b.from[1], b.to[0], b.to[1]]) <= check.maxWidth),
        );
        return {
          ok: off.length === 0,
          detail: off.length
            ? check.a + " and " + check.b + " also meet away from their land bridge, at " + off.map((c) => Math.round(c.x) + "," + Math.round(c.y)).join("; ")
            : check.a + " and " + check.b + " meet by land only along their land bridge",
        };
      }
      const widest = Math.round(Math.max(...contacts.map((c) => c.extent)));
      return {
        ok: contacts.length === 1 && widest <= check.maxWidth,
        detail: contacts.length + " land connection" + (contacts.length === 1 ? "" : "s") + ", the widest " + widest + " map units across (the limit is " + check.maxWidth + ")",
      };
    },
    detached(check, world) {
      // no path over land from the subject to any of the landmasses it must stand apart from
      const subject = gridOf(world, check.subject);
      const targets = check.from.map((id) => gridOf(world, id).index);
      const reached = landReaches(subject.grid, subject.index, targets);
      return {
        ok: reached.size === 0,
        detail: check.subject + (reached.size
          ? " is joined to " + check.from.filter((_, i) => reached.has(targets[i])).join(" and ")
          : " has open water all round from " + check.from.join(" and ")),
      };
    },
    inlandSea(check, world) {
      const def = A9.anchors.landmass(check.landmass);
      const L = world[def.realm].landmasses.find((landmass) => landmass.id === check.landmass);
      const sea = ((L && L.inlandSeas) || [])[check.index || 0];
      if (!sea) {
        return { ok: false, detail: check.landmass + " has no inland sea" };
      }
      const grid = world[def.realm].grid;
      const centre = A9.gen.sampleGrid(grid, sea.at[0], sea.at[1]);
      if (!centre || centre.F >= 0) {
        return { ok: false, detail: "There is no water at the inland sea’s centre." };
      }
      const open = waterReachesEdge(grid, sea.at[0], sea.at[1], A9.realms.isWrapped(def.realm));
      return {
        ok: !open,
        detail: open ? "The sea reaches open ocean." : "The sea is enclosed by land.",
      };
    },
    waterLabel(check, world) {
      const host = A9.anchors.landmass(check.landmass);
      const label = host?.labels?.find((candidate) => candidate.id === check.labelId);
      const point = label?.at?.type === "open-water" && A9.gen.openWaterLabel(world[host.realm], label.at);
      return {
        ok: !!point,
        detail: point ? "The label is over water in the stated region." : "No open water was found in the stated region for this label.",
      };
    },
    settlementOn(check, world) {
      const def = A9.anchors.landmass(check.landmass);
      const R = world[def.realm];
      const index = R.landmasses.findIndex((L) => L.id === check.landmass);
      const L = R.landmasses[index];
      const sea = check.shore && L && (L.inlandSeas || [])[check.shore.sea || 0];
      const misplaced = check.settlements.filter((id) => {
        const place = world.features.settlements.find((entry) => entry.id === id);
        if (!place) {
          return true;
        }
        const sample = A9.gen.sampleGrid(R.grid, place.x, place.y);
        const away = sea ? Math.hypot((place.x - sea.at[0]) / sea.rx, (place.y - sea.at[1]) / sea.ry) : 0;
        return !(
          place.realm === def.realm &&
          sample &&
          sample.F > 0 &&
          sample.id === index &&
          (!check.shore || (sea && away < check.shore.within))
        );
      });
      return {
        ok: misplaced.length === 0,
        detail: misplaced.length
          ? "Not on " + check.landmass + (check.shore ? " by the inland sea" : "") + ": " + misplaced.join(", ")
          : check.settlements.length + " on " + check.landmass + " land" + (check.shore ? ", by the inland sea" : "") + " (map positions)",
      };
    },
    settlementRelative(check, world) {
      const find = (id) => world.features.settlements.find((entry) => entry.id === id);
      const subject = find(check.subject),
        other = find(check.of);
      if (!subject || !other) {
        return { ok: false, detail: "a settlement of this check is not placed" };
      }
      const margin = (check.margin === undefined ? 0.01 : check.margin) * A9.W;
      let offset;
      switch (check.direction) {
        case "west":
          offset = other.x - subject.x;
          break;
        case "east":
          offset = subject.x - other.x;
          break;
        case "north":
          offset = other.y - subject.y;
          break;
        case "south":
          offset = subject.y - other.y;
          break;
        default:
          throw new Error("Unknown direction in a settlementRelative check: " + check.direction);
      }
      return {
        ok: offset > margin,
        detail: check.subject + " lies " + check.direction + " of " + check.of + " by " + Math.round(offset) + " map units",
      };
    },
    undrawn(check) {
      // A relation the records state that the compiler could not draw: always a failure, with the reason.
      return { ok: false, detail: check.detail };
    },
    orbitalSky(check) {
      const sky = A9.world.sky;
      const monthDays = sky.months.map((month) => month.days);
      const yearDays = monthDays.reduce((sum, days) => sum + days, 0);
      const cycles = sky.moons.map((moon) => yearDays / moon.periodDays);
      const month = sky.moons.find((moon) => moon.id === check.monthMoon);
      const holds =
        yearDays === sky.yearDays &&
        sky.months.length === check.months &&
        monthDays.every((days) => month && days === month.periodDays) &&
        cycles.every(Number.isInteger);
      return {
        ok: holds,
        detail:
          sky.months.length + " months of " + (monthDays[0] || 0) + " days = " + yearDays + " days · " +
          sky.moons.map((moon, i) => moon.label + " " + cycles[i] + " cycles").join(" · "),
      };
    },
    bridgeInEveryRealm(check, world) {
      const bridge = A9.sim.bridge();
      const open =
        bridge &&
        A9.realms.ids().every((realm) => {
          const sample = A9.gen.sampleGrid(world[realm].grid, bridge.x, bridge.y);
          return sample && sample.F < 0;
        });
      return {
        ok: !!open,
        detail: bridge
          ? "current manifestation follows the sky state (not fixed)"
          : "no shared basin found",
      };
    },
  };

  validator.run = function (world, state) {
    const checks = (A9.rules.canonChecks || []).map((check) => {
      const handler = CHECKS[check.type];
      if (!handler) {
        throw new Error("Unknown canon check type: " + check.type);
      }
      const outcome = handler(check, world, state);
      return {
        id: check.id,
        label: check.label,
        ok: !!outcome.ok,
        detail: outcome.detail,
        rule: check.rule,
      };
    });
    if (A9.rules.geography) checks.push(...geometryChecks(world));
    return checks;
  };

  function geometryChecks(world) {
    const checks = [];
    const add = (id, label, ok, detail) => checks.push({ id, label, ok, detail, rule: "Generated geography" });
    const name = id => A9.rules.entities[id]?.name || id;
    const { baseline, geography } = A9.rules;
    const surface = world.surface;
    if (baseline && !baseline.mask) {
      const matches = !!world.savedSurfaceHash && world.savedSurfaceHash === baseline.hash;
      add("baseline", "Approved land and water", matches,
        (matches ? "Matches the saved surface for revision " : "Cannot verify the saved surface for revision ") + baseline.revision);
    }
    if (baseline?.mask && surface) {
      const packed = atob(baseline.mask);
      let changed = 0;
      for (let i = 0; i < surface.grid.F.length; i++) {
        const expected = (packed.charCodeAt(i >> 3) >> (i & 7)) & 1;
        if (expected !== +(surface.grid.F[i] > 0)) changed++;
      }
      add("baseline", "Approved land and water", changed === 0 && packed.length * 8 === surface.grid.F.length,
        changed + " cells differ from revision " + baseline.revision);
    }
    if (surface && !A9.realms.isWrapped("surface")) {
      const { w, h, F } = surface.grid;
      let contacts = 0;
      for (let x = 0; x < w; x++) contacts += +(F[x] > 0) + +(F[(h - 1) * w + x] > 0);
      for (let y = 1; y < h - 1; y++) contacts += +(F[y * w] > 0) + +(F[(y + 1) * w - 1] > 0);
      add("frame-surface", "Surface land fits inside the map", contacts === 0,
        contacts + " land cells touch the edge of the map");
    }
    const regions = surface?.territory?.footprints || [];
    const claimed = new Map();
    for (const region of regions) {
      for (const cell of region.cells) claimed.set(cell, (claimed.get(cell) || 0) + 1);
    }
    for (const region of regions) {
      const share = 100 * region.cells.length / Math.max(1, region.total);
      const fits = share >= (region.min ?? 0) && share <= (region.max ?? 100);
      const exclusive = region.cells.every(i => claimed.get(i) === 1 && surface.grid.F[i] > 0 && surface.landmasses[surface.grid.id[i]]?.id === region.host);
      const target = region.min != null || region.max != null
        ? " · preferred " + (region.min ?? 0) + "–" + (region.max ?? 100) + "%" : " · proposed extent";
      add("extent-" + region.id, name(region.id) + " territory", exclusive && fits && region.cells.length > 0,
        share.toFixed(2) + "% of " + name(region.host) + " net land" + target + (exclusive ? "" : " · overlapping claims"));
    }
    for (const network of geography.networks) {
      const { realm, id } = network;
      const route = world.routes.find(r => r.id === id && r.realm === realm);
      const { nodes, edges } = route || { nodes: {}, edges: [] };
      const ids = new Set([...(network.members || []), ...Object.keys(network.nodes), ...network.edges.flat()]);
      const branches = new Map([...ids].map(key => [key, []]));
      for (const [a, b] of edges) {
        if (!nodes[a] || !nodes[b]) continue;
        branches.get(a)?.push(b);
        branches.get(b)?.push(a);
      }
      const seen = new Set();
      const groups = [];
      for (const start of ids) {
        if (seen.has(start) || !nodes[start]) continue;
        const queue = [start];
        const connected = [];
        while (queue.length) {
          const key = queue.pop();
          if (seen.has(key)) continue;
          seen.add(key);
          connected.push(name(key));
          queue.push(...(branches.get(key) || []));
        }
        groups.push(connected.join(", "));
      }
      const missing = [...ids].filter(key => !nodes[key]).map(name);
      const details = [groups.length + " connected components", ...groups];
      if (missing.length) details.push("Unplaced endpoints: " + missing.join(", "));
      add("route-" + realm + id, name(id) + " · " + realm + " connections",
        !!world[realm] && ids.size > 1 && edges.length === network.edges.length &&
        groups.length === 1 && !missing.length && seen.size === ids.size,
        details.join(" · ") + " · schematic alignment");
    }
    for (const feature of world.sites) {
      const realm = feature.kind === "embedded" ? "sky" : "surface";
      add("environment-" + feature.id + "-" + feature.host, name(feature.id) + " · " + feature.kind,
        feature.realm === realm && A9.rules.entities[feature.host]?.realm === realm && (realm !== "surface" || A9.gen.sampleGrid(surface.grid,...feature.at)?.F < 0),
        "Hosted by " + name(feature.host));
    }
    return checks;
  }
  A9.validator = validator;
})((window.A9 = window.A9 || {}));
