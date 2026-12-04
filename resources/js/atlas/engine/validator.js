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
      const stat = statsOf(world, check.landmass);
      const fractions = check.groups.map((group) => countOf(stat.bio, group.biomes) / stat.cells);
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
    return (A9.rules.canonChecks || []).map((check) => {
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
  };
  A9.validator = validator;
})((window.A9 = window.A9 || {}));
