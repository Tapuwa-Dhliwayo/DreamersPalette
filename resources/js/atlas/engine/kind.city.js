/* kind.city — a walled city (see generator.city.js). Everything is drawn once into the
 * renderer's cached base; only the selected district's highlight is drawn per frame.
 * Districts are the regions: each can be locked or given new streets. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const REALM = "streets";
  const FIELD_SHADES = ["#3a4232", "#404733", "#363d2f", "#434a35", "#3d4530"];
  const BUILDING = {
    citadel: "#b8a07a",
    temple: "#e2d6b9",
    docks: "#a9b1ab",
    patrician: "#d6c7a4",
    suburb: "#b5a585",
  };
  const city = () => A9.app.world;

  function path(ctx, poly) {
    ctx.beginPath();
    poly.forEach((p, i) => (i ? ctx.lineTo(p[0], p[1]) : ctx.moveTo(p[0], p[1])));
    ctx.closePath();
  }
  function line(ctx, pts) {
    ctx.beginPath();
    pts.forEach((p, i) => (i ? ctx.lineTo(p[0], p[1]) : ctx.moveTo(p[0], p[1])));
  }
  function segments(ctx, list, width, colour) {
    ctx.strokeStyle = colour;
    ctx.lineWidth = width;
    ctx.beginPath();
    list.forEach(([a, b]) => {
      ctx.moveTo(a[0], a[1]);
      ctx.lineTo(b[0], b[1]);
    });
    ctx.stroke();
  }

  function drawBase(ctx, view) {
    const world = city();
    const px = 1 / view.s;
    ctx.lineJoin = "round";
    ctx.lineCap = "round";
    ctx.fillStyle = "#2c332b";
    ctx.fillRect(0, 0, W, H);
    // fields, with furrows
    world.fields.forEach((field) => {
      ctx.fillStyle = FIELD_SHADES[field.shade];
      path(ctx, field.poly);
      ctx.fill();
      ctx.save();
      path(ctx, field.poly);
      ctx.clip();
      ctx.strokeStyle = "rgba(0, 0, 0, 0.14)";
      ctx.lineWidth = 1.2;
      const c = Math.cos(field.angle),
        s = Math.sin(field.angle);
      const [cx, cy] = A9.gen.city.geometry.centroid(field.poly);
      ctx.beginPath();
      for (let k = -24; k <= 24; k++) {
        ctx.moveTo(cx + c * -260 - s * k * 8, cy + s * -260 + c * k * 8);
        ctx.lineTo(cx + c * 260 - s * k * 8, cy + s * 260 + c * k * 8);
      }
      ctx.stroke();
      ctx.restore();
    });
    // the city's ground, the market, gardens
    world.patches.forEach((patch) => {
      if (!patch.inCity || patch.poly.length < 3) {
        return;
      }
      const district = world.districts.find((d) => d.id === patch.district);
      const type = district ? district.type : "residential";
      ctx.fillStyle = type === "market" ? "#6d6551" : type === "gardens" ? "#3e5236" : "#4a4639";
      path(ctx, patch.poly);
      ctx.fill();
      if (type === "gardens") {
        ctx.fillStyle = "#58744c";
        const [cx, cy] = A9.gen.city.geometry.centroid(patch.poly);
        for (let k = 0; k < 18; k++) {
          const a = k * 2.39996,
            r = 3.2 * Math.sqrt(k + 1);
          ctx.beginPath();
          ctx.arc(cx + Math.cos(a) * r, cy + Math.sin(a) * r, 2.4, 0, Math.PI * 2);
          ctx.fill();
        }
      }
    });
    // water: the river first, so the sea covers its mouth
    const water = world.water;
    if (water.river) {
      ctx.strokeStyle = "#3a6d80";
      ctx.lineWidth = water.river.width + 3;
      line(ctx, water.river.pts);
      ctx.stroke();
      ctx.strokeStyle = "#1d4256";
      ctx.lineWidth = water.river.width;
      line(ctx, water.river.pts);
      ctx.stroke();
    }
    if (water.coast) {
      ctx.fillStyle = "#1d4256";
      ctx.beginPath();
      water.sea.forEach((p, i) => (i ? ctx.lineTo(p[0], p[1]) : ctx.moveTo(p[0], p[1])));
      ctx.closePath();
      ctx.fill();
      ctx.strokeStyle = "#3a6d80";
      ctx.lineWidth = 2;
      line(ctx, water.coast);
      ctx.stroke();
    }
    // streets, then the main roads over them, then bridges
    segments(ctx, world.streets, 2.4, "#5d5747");
    ctx.strokeStyle = "#7b7159";
    ctx.lineWidth = 5;
    world.roads.forEach((road) => {
      ctx.beginPath();
      road.forEach(([a, b]) => {
        ctx.moveTo(a[0], a[1]);
        ctx.lineTo(b[0], b[1]);
      });
      ctx.stroke();
    });
    segments(ctx, world.bridges, 9, "#3d372c");
    segments(ctx, world.bridges, 6.5, "#9d9175");
    // buildings
    ctx.lineWidth = Math.max(0.5, 0.7 * px);
    ctx.strokeStyle = "#4f4636";
    world.buildings.forEach((b) => {
      ctx.fillStyle = BUILDING[b.type] || "#cdbd9b";
      path(ctx, b.poly);
      ctx.fill();
      ctx.stroke();
    });
    // the wall, its towers and gates
    if (world.wall.lines.length) {
      world.wall.lines.forEach((pts) => {
        ctx.strokeStyle = "#3d372c";
        ctx.lineWidth = 8.5;
        line(ctx, pts);
        ctx.stroke();
        ctx.strokeStyle = "#91866e";
        ctx.lineWidth = 5.5;
        line(ctx, pts);
        ctx.stroke();
      });
      world.wall.towers.forEach((t) => {
        ctx.fillStyle = "#9b9078";
        ctx.strokeStyle = "#3d372c";
        ctx.lineWidth = 1.6;
        ctx.beginPath();
        ctx.arc(t[0], t[1], 6, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
      });
      world.gates.forEach((g) => {
        ctx.fillStyle = "#d8c9a2";
        ctx.strokeStyle = "#3d372c";
        ctx.lineWidth = 1.6;
        ctx.fillRect(g.x - 7, g.y - 7, 14, 14);
        ctx.strokeRect(g.x - 7, g.y - 7, 14, 14);
      });
    }
  }
  function drawDynamic(ctx, now, view) {
    const world = city();
    const selected = A9.app.selection && world.districts.find((d) => d.id === A9.app.selection.key);
    if (!selected) {
      return;
    }
    ctx.fillStyle = "rgba(255, 246, 207, 0.12)";
    ctx.strokeStyle = "rgba(255, 246, 207, 0.85)";
    ctx.lineWidth = 1.6 / view.s;
    selected.patches.forEach((i) => {
      path(ctx, world.patches[i].poly);
      ctx.fill();
      ctx.stroke();
    });
  }

  const districtAt = (world, x, y) =>
    world.districts.find((d) => d.patches.some((i) => A9.pointInPoly(x, y, world.patches[i].poly)));
  const typeLabel = (type) => A9.gen.city.DISTRICTS[type].label;
  const capitalised = (text) => text.charAt(0).toUpperCase() + text.slice(1);

  A9.kinds.city = {
    simulates: false,
    regions: () => city().districts.map((d) => d.id),
    realmOfRegion: () => "all",
    regenerateLabels: { terrain: "New streets" },
    settingsSpec: [
      [
        "size",
        "Size",
        [
          [1, "Town"],
          [2, "City"],
          [3, "Capital"],
        ],
      ],
      [
        "water",
        "Water",
        [
          [0, "None"],
          [1, "River"],
          [2, "Coast"],
          [3, "Both"],
        ],
      ],
      [
        "walls",
        "Walls",
        [
          [0, "None"],
          [1, "Walled"],
        ],
      ],
      ["districts", "Districts", 3, 12, 1],
    ],
    settings: (state) => A9.gen.city.settings(state),

    // What the city is made of, in map units, for an app that draws it on its own terms, such as
    // a battle board. Saved with the map's picture, so the two always show the same city.
    layout() {
      const world = city();
      const r = (n) => Math.round(n * 10) / 10;
      const points = (list) => list.map(([x, y]) => [r(x), r(y)]);
      const names = new Map(world.landmarks.map((l) => [l.id, l.name]));
      return {
        format: 1,
        width: W,
        height: H,
        centre: { x: r(world.centre.x), y: r(world.centre.y) },
        radius: world.radius,
        sea: world.water.sea && points(world.water.sea),
        river: world.water.river && { width: r(world.water.river.width), points: points(world.water.river.pts) },
        wall: world.wall.lines.map(points),
        towers: points(world.wall.towers),
        gates: world.gates.map((g) => ({ id: g.id, name: names.get(g.id), x: r(g.x), y: r(g.y), open: g.open })),
        roads: world.roads.flat().map(points),
        bridges: world.bridges.map(points),
        streets: world.streets.map(points),
        districts: world.districts.map((d) => ({ id: d.id, name: d.name, type: d.type, entry: d.entry ?? null, x: r(d.centre.x), y: r(d.centre.y) })),
        buildings: world.buildings.map((b) => ({ district: b.district, type: b.type, poly: points(b.poly) })),
        places: world.landmarks
          .filter((l) => l.type !== "gate")
          .map((l) => ({ id: l.id, name: l.name, type: l.type, entry: l.entry ?? null, x: r(l.x), y: r(l.y) })),
      };
    },
    buildWorld: async (state) => A9.gen.city.buildWorld(state),
    rebuildRealm: async (state) => A9.gen.city.buildWorld(state),
    rasterize: async () => ({}),
    drawBase,
    drawDynamic,

    labels(world, api) {
      world.districts.forEach((d) => {
        // the market square is labelled as a landmark; a city from records leaves wards unnamed
        if (d.type === "market" || d.name === null) {
          return;
        }
        api.add({
          id: "l-" + d.id,
          text: d.name,
          key: d.id,
          cls: "lbl-region",
          size: d.patches.length > 12 ? 14 : 12,
          pri: 60 + Math.min(30, d.patches.length),
          x: d.centre.x,
          y: d.centre.y,
          realm: REALM,
        });
      });
      world.landmarks.forEach((l) => {
        api.add({
          id: "l-" + l.id,
          text: l.name,
          key: l.type === "gate" ? l.id : l.id,
          cls: "lbl-feature lbl-strong",
          size: l.type === "gate" ? 10 : 11,
          pri: l.type === "market" ? 95 : l.type === "gate" ? 55 : 85,
          x: l.x,
          y: l.y + (l.type === "gate" ? 16 : 0),
          realm: REALM,
        });
      });
    },

    pick(w) {
      const world = city();
      const district = districtAt(world, w[0], w[1]);
      if (district) {
        return {
          key: district.id,
          realm: REALM,
          title: district.name ?? capitalised(typeLabel(district.type)),
          sub: typeLabel(district.type),
        };
      }
      const gate = world.landmarks.find(
        (l) => l.type === "gate" && Math.hypot(l.x - w[0], l.y - w[1]) < 14,
      );
      if (gate) {
        return { key: gate.id, realm: REALM, title: gate.name, sub: "gate" };
      }
      const wet = world.patches.find((p) => p.water && A9.pointInPoly(w[0], w[1], p.poly));
      if (wet) {
        return {
          key: "water",
          title: world.water.coast ? "The harbour" : "The river",
          sub: "water",
        };
      }
      return w[0] >= 0 && w[1] >= 0 && w[0] <= W && w[1] <= H
        ? { key: "fields", title: "Fields and farmland", sub: "outside the city" }
        : null;
    },

    searchIndex(world) {
      return world.districts
        .filter((d) => d.name !== null)
        .map((d) => ({ key: d.id, name: d.name, realm: REALM, x: d.centre.x, y: d.centre.y }))
        .concat(
          world.landmarks
            .filter((l) => l.type === "gate" || l.type === "place")
            .map((l) => ({ key: l.id, name: l.name, realm: REALM, x: l.x, y: l.y })),
        );
    },

    inspect(hit, world) {
      const district = world.districts.find((d) => d.id === hit.key);
      if (!district) {
        return {
          type: hit.sub ? hit.sub.charAt(0).toUpperCase() + hit.sub.slice(1) : "",
          details: [],
          region: null,
        };
      }
      const label = typeLabel(district.type);
      const details = [
        district.patches.length +
          (district.patches.length === 1 ? " ward" : " wards") +
          (district.buildingCount ? " · " + district.buildingCount + " buildings" : ""),
      ];
      if (district.type === "market") {
        details.push("The square at the heart of the city, where the main roads meet");
      }
      return {
        type: label.charAt(0).toUpperCase() + label.slice(1),
        details,
        region: district.id,
        tunable: { sliders: false, coast: false, terrainLabel: "New streets" },
      };
    },

    legend() {
      const D = A9.gen.city.DISTRICTS;
      return [
        "market",
        "citadel",
        "temple",
        "docks",
        "merchants",
        "patrician",
        "craftsmen",
        "residential",
        "gardens",
      ].map((type) => ({
        label: D[type].label,
        colour:
          type === "market"
            ? "#6d6551"
            : type === "gardens"
              ? "#58744c"
              : BUILDING[type] || "#cdbd9b",
      }));
    },
  };
})((window.A9 = window.A9 || {}));
