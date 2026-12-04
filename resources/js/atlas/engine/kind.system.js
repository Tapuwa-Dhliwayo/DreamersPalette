/* kind.system — a planetary system (see generator.system.js): stars, planets on orbits,
 * moons, rings, belts and the habitable zone. Planets move while the simulation plays.
 * Rocky planets can open their own surface map, a planet world linked back to the system. */
(function (A9) {
  "use strict";

  const REALM = "orbits";
  const TAU = Math.PI * 2;
  const YEARS_PER_SECOND = 0.05;
  const system = () => A9.app.world;

  let time = 0; // standard years since the atlas opened
  // where a body on an orbit is at a time, around the system's centre
  function onOrbit(body, years) {
    const world = system();
    const angle = body.phase + (TAU * years) / body.periodYears;
    const r = body.radius,
      e = body.eccentricity;
    const ex = Math.cos(angle) * r - e * r,
      ey = Math.sin(angle) * r * Math.sqrt(1 - e * e);
    const c = Math.cos(body.tilt),
      s = Math.sin(body.tilt);
    return { x: world.centre.x + ex * c - ey * s, y: world.centre.y + ex * s + ey * c };
  }
  function starPosition(star, years) {
    const world = system();
    if (!star.separation) {
      return world.stars.length > 1
        ? {
            x: world.centre.x + Math.cos(years * 9) * 22,
            y: world.centre.y + Math.sin(years * 9) * 22,
          }
        : world.centre;
    }
    return {
      x: world.centre.x - Math.cos(years * 9) * star.separation,
      y: world.centre.y - Math.sin(years * 9) * star.separation,
    };
  }
  const moonPosition = (planetAt, moon, years) => {
    const angle = moon.phase + (TAU * years) / moon.period;
    return {
      x: planetAt.x + Math.cos(angle) * moon.distance,
      y: planetAt.y + Math.sin(angle) * moon.distance * 0.92,
    };
  };

  // ---------------- drawing ----------------
  function drawBase(ctx, view) {
    const world = system();
    const layers = A9.app.state.layers;
    const px = 1 / view.s;
    world.starfield.forEach(([x, y, r, a]) => {
      ctx.globalAlpha = a * 0.55;
      ctx.fillStyle = "#e6eeff";
      ctx.fillRect(x, y, r * px, r * px);
    });
    ctx.globalAlpha = 1;
    const c = world.centre;
    if (layers.habitable) {
      const [r0, r1] = world.habitableRadii;
      ctx.beginPath();
      ctx.arc(c.x, c.y, Math.max(r1, 1), 0, TAU);
      ctx.arc(c.x, c.y, Math.max(r0, 0.5), 0, TAU, true);
      ctx.fillStyle = "rgba(120, 220, 160, 0.07)";
      ctx.fill();
    }
    if (layers.orbits) {
      ctx.lineWidth = px;
      ctx.strokeStyle = "rgba(190, 210, 240, 0.22)";
      world.planets.forEach((p) => {
        ctx.save();
        ctx.translate(c.x, c.y);
        ctx.rotate(p.tilt);
        ctx.beginPath();
        ctx.ellipse(
          -p.eccentricity * p.radius,
          0,
          p.radius,
          p.radius * Math.sqrt(1 - p.eccentricity ** 2),
          0,
          0,
          TAU,
        );
        ctx.stroke();
        ctx.restore();
      });
    }
    world.belts.forEach((belt, i) => {
      ctx.fillStyle = "rgba(200, 185, 160, 0.55)";
      world.beltRocks[i].forEach(([angle, r, size]) => {
        ctx.fillRect(c.x + Math.cos(angle) * r, c.y + Math.sin(angle) * r, size * px, size * px);
      });
    });
  }
  function drawStar(ctx, star, at, px) {
    const glow = ctx.createRadialGradient(at.x, at.y, 0, at.x, at.y, star.radius * 3.2);
    glow.addColorStop(0, star.colour);
    glow.addColorStop(0.25, star.colour + "aa");
    glow.addColorStop(1, "rgba(0,0,0,0)");
    ctx.fillStyle = glow;
    ctx.beginPath();
    ctx.arc(at.x, at.y, star.radius * 3.2, 0, TAU);
    ctx.fill();
    ctx.fillStyle = "#fffdf4";
    ctx.beginPath();
    ctx.arc(at.x, at.y, Math.max(star.radius * 0.55, 3 * px), 0, TAU);
    ctx.fill();
  }
  // what a planet is made of for drawing and the inspector: its type, with any colour,
  // label or rockiness the definition fixed for this body
  const infoOf = (p) =>
    Object.assign({}, A9.gen.system.TYPES[p.type], {
      ...(p.colour ? { colour: p.colour } : {}),
      ...(p.label ? { label: p.label } : {}),
      rocky: p.rocky,
    });
  function drawPlanet(ctx, p, at, light, px, isSelected) {
    const info = infoOf(p);
    const r = Math.max(p.size, 2.5 * px);
    if (p.rings) {
      ctx.strokeStyle = "rgba(225, 210, 180, 0.45)";
      ctx.lineWidth = (p.rings.outer - p.rings.inner) * 0.6;
      ctx.beginPath();
      ctx.ellipse(
        at.x,
        at.y,
        (p.rings.inner + p.rings.outer) / 2,
        ((p.rings.inner + p.rings.outer) / 2) * 0.32,
        -0.35,
        0,
        TAU,
      );
      ctx.stroke();
    }
    // lit from the star
    const toStar = Math.atan2(light.y - at.y, light.x - at.x);
    const shade = ctx.createRadialGradient(
      at.x + Math.cos(toStar) * r * 0.45,
      at.y + Math.sin(toStar) * r * 0.45,
      r * 0.1,
      at.x,
      at.y,
      r * 1.05,
    );
    shade.addColorStop(0, "#ffffff");
    shade.addColorStop(0.18, info.colour);
    shade.addColorStop(1, "#0b1118");
    ctx.fillStyle = shade;
    ctx.beginPath();
    ctx.arc(at.x, at.y, r, 0, TAU);
    ctx.fill();
    if (!info.rocky) {
      // cloud bands on giants
      ctx.save();
      ctx.beginPath();
      ctx.arc(at.x, at.y, r, 0, TAU);
      ctx.clip();
      ctx.globalAlpha = 0.18;
      ctx.fillStyle = "#ffffff";
      for (let i = -2; i <= 2; i++) {
        ctx.fillRect(at.x - r, at.y + (i + p.band) * r * 0.36, r * 2, r * 0.12);
      }
      ctx.restore();
    }
    if (isSelected) {
      ctx.strokeStyle = "#fff6cf";
      ctx.lineWidth = 2 * px;
      ctx.beginPath();
      ctx.arc(at.x, at.y, r + 6 * px, 0, TAU);
      ctx.stroke();
    }
  }
  function drawDynamic(ctx, now, view) {
    const world = system();
    const px = 1 / view.s;
    const primary = starPosition(world.stars[0], time);
    world.stars.forEach((star) => drawStar(ctx, star, starPosition(star, time), px));
    const selected = A9.app.selection && A9.app.selection.key;
    world.planets.forEach((p) => {
      const at = onOrbit(p, time);
      drawPlanet(ctx, p, at, primary, px, selected === p.id);
      p.moons.forEach((moon) => {
        const m = moonPosition(at, moon, time);
        ctx.fillStyle = moon.colour || "#c9d3dc";
        ctx.beginPath();
        ctx.arc(m.x, m.y, Math.max(moon.size, 1.2 * px), 0, TAU);
        ctx.fill();
      });
    });
  }

  // ---------------- inspection ----------------
  const fixed = (n) => (n >= 10 ? n.toFixed(0) : n >= 1 ? n.toFixed(1) : n.toFixed(2));
  function describePlanet(p, world) {
    const info = infoOf(p);
    const details = [
      p.orbitIsGiven
        ? "Orbit " + fixed(p.a) + " AU · year " + fixed(p.periodYears) + " standard years (set by the definition)"
        : "Orbit " + fixed(p.a) + " AU · year " + fixed(p.periodYears) + " standard years (generated, to scale of this diagram only)",
      p.habitable
        ? "In the habitable zone"
        : p.a > world.layout.frostLine
          ? "Beyond the frost line"
          : p.a < world.layout.habitable[0]
            ? "Inside the habitable zone, too hot"
            : "Outside the habitable zone, too cold",
      p.moons.length
        ? p.moons.length +
          (p.moons.length === 1 ? " moon: " : " moons: ") +
          p.moons.map((m) => m.name).join(", ")
        : "No moons",
    ];
    if (p.rings) {
      details.push("Ringed");
    }
    const entity = A9.rules.entities[p.id];
    if (entity && entity.proposedNote) {
      details.unshift(entity.proposedNote);
    }
    return {
      type: info.label.charAt(0).toUpperCase() + info.label.slice(1),
      details,
      region: p.id,
      tunable: { sliders: false, coast: false, terrainLabel: "New details" },
      surface: info.rocky && p.hasSurface ? { planetId: p.id, name: p.name, settings: info.surface } : null,
    };
  }

  A9.kinds.system = {
    reset: () => {
      time = 0;
    },
    simulates: false,
    tick(dt) {
      if (A9.sim.playing) {
        time += dt * A9.sim.speed * YEARS_PER_SECOND;
      }
    },
    regions: () => A9.gen.system.layout(A9.app.state).orbits.map((o) => o.id),
    realmOfRegion: () => "all",
    regenerateLabels: { terrain: "New planets" },
    settingsSpec: [
      ["planets", "Planets", 1, 10, 1],
      ["moons", "Moons", 0, 2, 0.1],
      ["belts", "Belts", 0, 2, 1],
      ["stars", "Stars", 1, 2, 1],
    ],
    settings: (state) => A9.gen.system.settings(state),
    buildWorld: async (state) => A9.gen.system.buildWorld(state),
    rebuildRealm: async (state) => A9.gen.system.buildWorld(state),
    rasterize: async () => ({}),
    drawBase,
    drawDynamic,

    labels(world, api) {
      world.stars.forEach((star) =>
        api.add({
          id: "l-" + star.id,
          text: star.name,
          key: star.id,
          cls: "lbl-gold",
          size: 14,
          pri: 99,
          realm: REALM,
          dyn: () => {
            const at = starPosition(star, time);
            return { x: at.x, y: at.y + star.radius + 16 };
          },
        }),
      );
      world.planets.forEach((p) =>
        api.add({
          id: "l-" + p.id,
          text: p.name,
          key: p.id,
          cls: "lbl-island",
          size: 12.5,
          pri: 90 - p.a,
          realm: REALM,
          dyn: () => {
            const at = onOrbit(p, time);
            return { x: at.x, y: at.y + p.size + 13 };
          },
        }),
      );
      world.belts.forEach((belt) =>
        api.add({
          id: "l-" + belt.id,
          text: belt.name,
          key: belt.id,
          cls: "lbl-sea",
          size: 12,
          pri: 50,
          realm: REALM,
          x: world.centre.x,
          y: world.centre.y - belt.radius - 10,
        }),
      );
    },

    pick(w) {
      const world = system();
      const view = A9.render.view;
      let best = null;
      world.planets.forEach((p) => {
        const at = onOrbit(p, time);
        const d = Math.hypot(at.x - w[0], at.y - w[1]);
        if (d < p.size + 10 / view.s && (!best || d < best.d)) {
          best = { d, p };
        }
      });
      if (best) {
        return {
          key: best.p.id,
          realm: REALM,
          title: best.p.name,
          sub: infoOf(best.p).label,
        };
      }
      for (const star of world.stars) {
        const at = starPosition(star, time);
        if (Math.hypot(at.x - w[0], at.y - w[1]) < star.radius * 1.2 + 6 / view.s) {
          return { key: star.id, realm: REALM, title: star.name, sub: star.label };
        }
      }
      const r = Math.hypot(w[0] - world.centre.x, w[1] - world.centre.y);
      const belt = world.belts.find((b) => Math.abs(r - b.radius) < b.radius * b.width * 0.35);
      if (belt) {
        return { key: belt.id, realm: REALM, title: belt.name, sub: "asteroid belt" };
      }
      return null;
    },

    searchIndex(world) {
      return world.stars
        .map((star) => ({
          key: star.id,
          name: star.name,
          realm: REALM,
          x: world.centre.x,
          y: world.centre.y,
        }))
        .concat(
          world.planets.map((p) => ({
            key: p.id,
            name: p.name,
            realm: REALM,
            x: 0,
            y: 0,
            dyn: () => onOrbit(p, time),
          })),
        )
        .concat(
          world.planets.flatMap((p) =>
            p.moons.map((m) => ({
              key: p.id,
              name: m.name + " (moon of " + p.name + ")",
              realm: REALM,
              x: 0,
              y: 0,
              dyn: () => onOrbit(p, time),
            })),
          ),
        )
        .concat(
          world.belts.map((b) => ({
            key: b.id,
            name: b.name,
            realm: REALM,
            x: world.centre.x,
            y: world.centre.y - b.radius,
          })),
        );
    },

    inspect(hit, world) {
      const planet = world.planets.find((p) => p.id === hit.key);
      if (planet) {
        return describePlanet(planet, world);
      }
      const star = world.stars.find((s) => s.id === hit.key);
      if (star) {
        const note = (A9.rules.entities[star.id] || {}).proposedNote;
        return {
          type: star.label.charAt(0).toUpperCase() + star.label.slice(1),
          details: (note ? [note] : []).concat([
            star.cls
              ? "Class " + star.cls + " · " + fixed(star.luminosity) + "× a yellow dwarf’s light"
              : "Class, mass and temperature are not fixed; the diagram assumes a yellow dwarf’s light",
            "Habitable zone " +
              fixed(world.layout.habitable[0]) +
              "–" +
              fixed(world.layout.habitable[1]) +
              " AU",
          ]),
          region: null,
        };
      }
      const belt = world.belts.find((b) => b.id === hit.key);
      return belt
        ? { type: "Asteroid belt", details: ["Around " + fixed(belt.a) + " AU"], region: null }
        : { type: "", details: [], region: null };
    },

    legend() {
      const types = A9.gen.system.TYPES;
      return Object.keys(types).map((key) => ({
        label: types[key].label,
        colour: types[key].colour,
        round: true,
      }));
    },
  };
})((window.A9 = window.A9 || {}));
