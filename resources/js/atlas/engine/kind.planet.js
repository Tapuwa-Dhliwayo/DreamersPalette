/* kind.planet — a single generated planet surface (see generator.planet.js).
 * Regions are its continents and island groups; nothing in it is canon, so every
 * landmass is a generated proposal the author can lock, tune and regenerate. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const REALM = "surface";
  const continents = (world) =>
    world.surface.landmasses.filter((L) => L.id.indexOf("continent") === 0);

  A9.kinds.planet = {
    simulates: false,
    settingsSpec: [
      ["continents", "Continents", 1, 7, 1],
      ["islands", "Islands", 0, 80, 2],
      ["warmth", "Warmth", -1, 1, 0.05],
      ["rainfall", "Rainfall", -1, 1, 0.05],
    ],
    settings: (state) => A9.gen.planet.settings(state),
    regions: () => {
      const layout = A9.gen.planet.layout(A9.app.state);
      return layout.continents.map((c) => c.id).concat(layout.groups.map((g) => g.id));
    },
    realmOfRegion: () => "all",
    buildWorld: (state, onProgress, cancelled) =>
      A9.gen.planet.buildWorld(state, onProgress, cancelled),
    rebuildRealm: (state, world, realm, onProgress, cancelled) =>
      A9.gen.planet.buildWorld(state, onProgress, cancelled),
    async rasterize(world, previousRasters, scope, isStale) {
      const surface = await A9.raster.renderRealm(world, REALM);
      return isStale() ? null : { surface };
    },

    labels(world, api) {
      const S = world.surface.stats.byId;
      const largest = Math.max(...continents(world).map((L) => (S[L.id] ? S[L.id].area : 0)), 1);
      continents(world).forEach((L) => {
        const s = S[L.id];
        if (!s) {
          return;
        }
        const scale = Math.sqrt(s.area / largest);
        api.add({
          id: "l-" + L.id,
          text: L.name.toUpperCase(),
          key: L.id,
          x: s.cx,
          y: s.cy,
          cls: "lbl-continent",
          size: Math.round(14 + 14 * scale),
          pri: 90 + Math.round(9 * scale),
          angle: A9.clamp(s.angle || 0, -0.25, 0.25),
          spacing: 0.4,
          realm: REALM,
        });
      });
      world.planet.groups.forEach((group) => {
        api.add({
          id: "l-" + group.id,
          text: "the " + group.name + " Isles",
          key: group.id,
          x: group.x,
          y: group.y - group.spread * 0.6,
          cls: "lbl-island",
          size: 12,
          pri: 70,
          realm: REALM,
        });
      });
      world.planet.seas.forEach((sea, i) => {
        api.add({
          id: "l-" + sea.id,
          text: sea.name.toUpperCase(),
          key: sea.id,
          x: sea.x,
          y: sea.y,
          cls: "lbl-sea",
          size: i === 0 ? 16 : 13,
          pri: 60 - i,
          spacing: 0.25,
          realm: REALM,
        });
      });
    },

    pick(w) {
      const world = A9.app.world;
      const sample = A9.gen.sampleGrid(world.surface.grid, w[0], w[1]);
      if (sample && sample.F > 0) {
        const L = world.surface.landmasses[sample.id];
        if (L) {
          const group = L.group && world.planet.groups.find((g) => g.id === L.group);
          const key = group ? group.id : L.id;
          return {
            key,
            realm: REALM,
            landmass: !group,
            title: group ? "the " + group.name + " Isles" : L.name,
            sub:
              A9.gen.BIOMES[sample.bio][0] +
              (A9.gen.lakeAt(world.surface.hyd, w[0], w[1]) ? " · lake" : ""),
          };
        }
      }
      if (w[0] >= 0 && w[1] >= 0 && w[0] <= W && w[1] <= H) {
        const sea = world.planet.seas
          .slice()
          .sort(
            (a, b) => Math.hypot(a.x - w[0], a.y - w[1]) - Math.hypot(b.x - w[0], b.y - w[1]),
          )[0];
        return sea
          ? { key: sea.id, title: sea.name, sub: "open water" }
          : { key: "sea", title: "Open sea" };
      }
      return null;
    },

    searchIndex(world) {
      const S = world.surface.stats.byId;
      const items = [];
      continents(world).forEach((L) => {
        if (S[L.id]) {
          items.push({ key: L.id, name: L.name, realm: REALM, x: S[L.id].cx, y: S[L.id].cy });
        }
      });
      world.planet.groups.forEach((g) =>
        items.push({ key: g.id, name: "the " + g.name + " Isles", realm: REALM, x: g.x, y: g.y }),
      );
      world.planet.seas.forEach((sea) =>
        items.push({ key: sea.id, name: sea.name, realm: REALM, x: sea.x, y: sea.y }),
      );
      return items;
    },

    // What the inspector shows for a selection: generated facts and the region it edits.
    inspect(hit, world) {
      const S = world.surface.stats.byId;
      const group = world.planet.groups.find((g) => g.id === hit.key);
      const landmasses = group
        ? world.surface.landmasses.filter((L) => L.group === group.id)
        : world.surface.landmasses.filter((L) => L.id === hit.key);
      if (!landmasses.length) {
        return { type: "Open water", details: [], region: null };
      }
      const cells = {};
      let total = 0,
        area = 0;
      landmasses.forEach((L) => {
        const s = S[L.id];
        if (!s) {
          return;
        }
        area += s.area;
        Object.entries(s.bio || {}).forEach(([b, n]) => {
          cells[b] = (cells[b] || 0) + n;
          total += n;
        });
      });
      const landArea = Object.values(S).reduce((sum, s) => sum + (s.area || 0), 0);
      const mix = Object.entries(cells)
        .sort((a, b) => b[1] - a[1])
        .slice(0, 5)
        .map(([b, n]) => A9.gen.BIOMES[b][0] + " " + Math.round((n / total) * 100) + "%");
      const details = [
        Math.round((area / landArea) * 100) + "% of the land",
        "Biome mix: " + mix.join(" · "),
      ];
      if (group) {
        details.unshift(landmasses.length + " islands");
      } else {
        const L = landmasses[0];
        const rivers = world.surface.hyd.rivers.filter((river) => {
          const s = A9.gen.sampleGrid(world.surface.grid, river.pts[0][0], river.pts[0][1]);
          return s && world.surface.landmasses[s.id] === L;
        }).length;
        details.push(L.ranges.length + " mountain ranges · " + rivers + " river systems");
      }
      return {
        type: group ? "Island group" : "Continent",
        details,
        region: hit.key,
        tunable: { promontories: !group },
      };
    },

    // Key entries: the biomes this planet actually has, most common first.
    legend(world) {
      const g = world.surface.grid;
      const counts = {};
      for (let k = 0; k < g.bio.length; k += 3) {
        if (g.F[k] > 0) {
          counts[g.bio[k]] = (counts[g.bio[k]] || 0) + 1;
        }
      }
      return Object.entries(counts)
        .sort((a, b) => b[1] - a[1])
        .filter(([, n]) => n > 30)
        .map(([b]) => ({ label: A9.gen.BIOMES[b][0], colour: A9.gen.BIOMES[b][1] }));
    },
  };
})((window.A9 = window.A9 || {}));
