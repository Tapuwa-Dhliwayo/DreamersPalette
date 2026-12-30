/* simulation — time, movement and the sky.
 * Behaviours come from the world's rules (bounded drift vs. far phase-jumps, islands that
 * alternate between fixed positions, a predictable aerial migration, violent tears vs.
 * seamless aurora); every *rate* here is an illustrative pacing constant in
 * abstract ticks — never a canonical duration, probability or travel time. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const simulation = {};
  simulation.time = 0; // abstract ticks
  simulation.playing = false;
  simulation.speed = 1;
  simulation.PACE = {
    // illustrative only
    floatPerTick: 0.0016,
    unstablePeriod: [38, 70],
    alternatePeriod: 46,
    phaseWindow: 3.2,
    // ticks of aurora cross-fade around a jump
    tearSlot: 7,
    monthTicks: 30,
  };
  const currentState = () => A9.app.state;
  simulation.tick = function (dt) {
    if (!simulation.playing) {
      return;
    }
    const before = simulation.time;
    simulation.time += dt * simulation.speed;
    const s = currentState();
    // phase jumps and alternating shifts announce themselves with local aurora
    const world = A9.app.world;
    if (world) {
      world.islands.forEach((o) => {
        if (!simulation.jumps(o)) {
          return;
        }
        const P = simulation.period(o);
        const off = simulation.offset(o);
        if (Math.floor((before + off) / P) !== Math.floor((simulation.time + off) / P)) {
          const a = simulation.islandTarget(o, Math.floor((before + off) / P)),
            b = simulation.islandTarget(o, Math.floor((simulation.time + off) / P));
          const colour = o.behaviour === "alternate" ? "#ff8fb0" : "#7dffe6";
          [a, b].forEach((site) =>
            A9.render.addFx({
              type: "local",
              x: site.x,
              y: site.y,
              r: (o.L.size || 10) * 2.4,
              dur: 2600,
              realm: o.realm,
              colour: colour,
            }),
          );
          if (o.behaviour === "alternate") {
            A9.emit("alternate", simulation.alternateIndex(o));
          }
          A9.render.markDirty();
        }
      });
    }
    if (
      s.sim.advanceMonths &&
      Math.floor(before / simulation.PACE.monthTicks) !==
        Math.floor(simulation.time / simulation.PACE.monthTicks)
    ) {
      simulation.setMonth((s.celestial.month % A9.world.calendar.months) + 1);
    }
    if (s.sim.autoMoons && Math.floor(before / 9) !== Math.floor(simulation.time / 9)) {
      const r = A9.rng(s.seed, "automoon", Math.floor(simulation.time / 9));
      if (r() < 0.55) {
        simulation.phaseMoon(Math.floor(r() * A9.world.calendar.moons), true);
      }
    }
  };

  // ---------------- islands ----------------
  // Islands that move between sites on a schedule: phase-jumpers and alternating islands.
  simulation.jumps = (o) => o.behaviour === "phase" || o.behaviour === "alternate";
  simulation.period = function (o) {
    if (o.behaviour === "alternate") {
      return simulation.PACE.alternatePeriod;
    }
    const r = A9.rng(currentState().seed, o.id, "period")();
    return (
      simulation.PACE.unstablePeriod[0] +
      (simulation.PACE.unstablePeriod[1] - simulation.PACE.unstablePeriod[0]) * r
    );
  };
  simulation.offset = function (o) {
    if (o.behaviour === "alternate") {
      return ((currentState().sim.alternation || 0) + 0.3) * simulation.PACE.alternatePeriod;
    }
    return A9.rng(currentState().seed, o.id, "offset")() * 30;
  };
  simulation.alternateIndex = function (o) {
    const k = Math.floor((simulation.time + simulation.offset(o)) / simulation.period(o));
    return ((k % o.positions.length) + o.positions.length) % o.positions.length;
  };

  // Reserve a small set of disjoint destinations per island. Phasing at
  // different times must not stack two islands on the same open water.
  const phaseCharts = new WeakMap();
  function phaseSites(world, realm) {
    let charts = phaseCharts.get(world);
    if (!charts) phaseCharts.set(world, charts = new Map());
    if (charts.has(realm)) return charts.get(realm);
    const sites = new Map();
    const grid = world[realm].grid;
    const depth = world.depth[realm];
    const moving = world.islands.filter(o => o.realm === realm && o.behaviour === "phase" && o.area)
      .sort((a,b) => b.L.size - a.L.size);
    const circles = A9.anchors.reserved(realm);
    for (const o of moving) sites.set(o, [o.home]);
    // Largest first, one destination each before offering additional sites.
    for (let pass = 0; pass < 3; pass++) {
      for (const o of moving) {
        const r = A9.rng(world.seed, o.id, "water", pass);
        const radius = o.L.size * 1.35;
        for (let t = 0; t < 80; t++) {
          const x = o.area.x[0] + r() * (o.area.x[1] - o.area.x[0]);
          const y = o.area.y[0] + r() * (o.area.y[1] - o.area.y[0]);
          const cell = Math.floor(y / grid.px) * grid.w + Math.floor(x / grid.px);
          if (!(depth[cell] * grid.px > radius)) continue;
          if (circles.some(([u, v, size]) => (u-x)**2 + (v-y)**2 < (size + radius)**2)) continue;
          sites.get(o).push({ x, y });
          circles.push([x, y, radius]);
          break;
        }
      }
    }
    charts.set(realm, sites);
    return sites;
  }

  // destination k for a jumping island: k = 0 is its charted home
  simulation.islandTarget = function (o, k) {
    if (o.behaviour === "alternate") {
      return o.positions[((k % o.positions.length) + o.positions.length) % o.positions.length];
    }
    if (k <= 0) {
      return o.home;
    }
    const world = A9.app.world;
    if (world && A9.rules.topology && o.area) {
      const sites = phaseSites(world, o.realm).get(o);
      if (!sites?.length) return o.home;
      const offset = currentState().sim.shuffle || 0;
      const cycle = Math.floor(k / sites.length);
      const shift = cycle ? Math.floor(A9.rng(world.seed, o.id, "phase", cycle)() * sites.length) : 0;
      return sites[(k + shift + offset) % sites.length];
    }
    const r = A9.rng(currentState().seed, o.id, "jump", k, currentState().sim.shuffle || 0);
    const grid = world && world[o.realm].grid;
    for (let t = 0; t < 40; t++) {
      const x = o.area.x[0] + r() * (o.area.x[1] - o.area.x[0]),
        y = o.area.y[0] - 10 + r() * (o.area.y[1] - o.area.y[0] + 20);
      if (
        A9.gen.openWater(o.realm, x, y, null, 0) &&
        (!world ||
          world.depth[o.realm][Math.floor(y * A9.gen.RES) * grid.w + Math.floor(x * A9.gen.RES)] *
            grid.px >
            30)
      ) {
        return { x: x, y: y };
      }
    }
    return o.home;
  };
  simulation.islandPos = function (o, t) {
    if (o.behaviour === "orbit") {
      // One common phase advance preserves the fleet's clearances. Snapshots
      // retain the orbital elements alongside each immutable local sprite.
      const { cx, cy, rx, ry, angle, reverses } = o.orbit;
      const phase = t * simulation.PACE.floatPerTick;
      const travel = reverses ? 1 - Math.abs((phase % 2) - 1) : phase;
      const bearing = angle + travel * 2 * Math.PI;
      return { x: cx + rx * Math.cos(bearing), y: cy + ry * Math.sin(bearing), alpha: 1 };
    }
    if (o.behaviour === "drift") {
      const d = o.drift;
      const dx =
        d.A * (Math.sin(d.w1 * t * 0.08 + d.p1) * 0.7 + Math.sin(d.w2 * t * 0.08 + d.p2) * 0.3);
      const dy =
        d.A * (Math.cos(d.w2 * t * 0.07 + d.p3) * 0.7 + Math.sin(d.w1 * t * 0.05 + d.p1) * 0.3);
      return { x: o.home.x + dx, y: o.home.y + dy, alpha: 1 };
    }
    if (simulation.jumps(o)) {
      const P = simulation.period(o),
        off = simulation.offset(o);
      const u = (t + off) / P;
      const k = Math.floor(u);
      const local = (u - k) * P; // ticks since the last jump
      const cur = simulation.islandTarget(o, k);
      const win = simulation.PACE.phaseWindow;
      let alpha = 1;
      if (local < win) {
        alpha = local / win; // fading in at the new site
      } else if (local > P - win) {
        alpha = (P - local) / win;
      } // fading out before the next
      return { x: cur.x, y: cur.y, alpha: A9.clamp(alpha, 0.04, 1), k: k };
    }
    return { x: o.home.x, y: o.home.y, alpha: 1 }; // frozen and fixed islands stay home
  };
  // Alternating islands swap to their other position.
  simulation.shiftAlternating = function () {
    const s = currentState();
    const world = A9.app.world;
    const o = world && world.islands.find((q) => q.behaviour === "alternate");
    s.sim.alternation = ((s.sim.alternation || 0) + 1) % (o?.positions.length || 2);
    if (o) {
      o.positions.forEach((p) =>
        A9.render.addFx({
          type: "local",
          x: p.x,
          y: p.y,
          r: o.L.size * 2.6,
          dur: 2400,
          realm: o.realm,
          colour: "#ff8fb0",
        }),
      );
    }
    A9.render.markDirty();
    A9.emit("alternate", o ? simulation.alternateIndex(o) : 0);
  };
  simulation.shuffleUnstable = function () {
    const s = currentState();
    s.sim.shuffle = (s.sim.shuffle || 0) + 1;
    const world = A9.app.world;
    if (world) {
      world.islands
        .filter((o) => o.behaviour === "phase")
        .forEach((o) => {
          const p = simulation.islandPos(o, simulation.time);
          A9.render.addFx({
            type: "local",
            x: p.x,
            y: p.y,
            r: (o.L.size || 10) * 2.4,
            dur: 2200,
            realm: o.realm,
          });
        });
    }
    A9.render.markDirty();
  };
  simulation.lastCharted = function (o) {
    // the previous site: charts of phasing islands go stale
    if (o.behaviour !== "phase") {
      return null;
    }
    const k = Math.floor((simulation.time + simulation.offset(o)) / simulation.period(o));
    return simulation.islandTarget(o, k - 1);
  };

  // ---------------- aerial isles ----------------
  simulation.aerialPos = function (aerial, isle) {
    return A9.pointAlong(
      aerial.route,
      isle.u0 + simulation.time * simulation.PACE.floatPerTick,
      true,
    );
  };

  // ---------------- Nexus tears ----------------
  // deterministic per time-slot, seeded — illustrative, not a canonical frequency
  simulation.activeTears = function (view) {
    const s = currentState();
    const out = [];
    const slot = Math.floor(simulation.time / simulation.PACE.tearSlot);
    const realms = A9.realms.has(view) ? [view] : A9.realms.ids();
    for (let k = slot - 1; k <= slot; k++) {
      realms.forEach((realm) => {
        const zones = A9.anchors.nexusZones(realm);
        if (!zones.length) {
          return;
        }
        const r = A9.rng(s.seed, "tear", realm, k);
        if (r() > 0.6) {
          return;
        }
        const z = zones[Math.floor(r() * zones.length)];
        const a = r() * Math.PI * 2,
          d = z.r * 0.7 * Math.sqrt(r());
        const start = k * simulation.PACE.tearSlot + r() * 3;
        const life = 10 + r() * 8;
        const age = (simulation.time - start) / life;
        if (age < 0 || age > 1) {
          return;
        }
        const len = 26 + r() * 30,
          ang = r() * Math.PI;
        const path = [];
        const n = 9;
        for (let i = 0; i <= n; i++) {
          const t = i / n - 0.5;
          path.push([
            Math.cos(ang) * len * t + (i % 2 ? 1 : -1) * (3 + r() * 6) * Math.sin(ang),
            Math.sin(ang) * len * t - (i % 2 ? 1 : -1) * (3 + r() * 6) * Math.cos(ang),
          ]);
        }
        out.push({
          realm: realm,
          x: z.x + Math.cos(a) * d,
          y: z.y + Math.sin(a) * d,
          r: len * 0.9,
          age: age,
          path: path,
        });
      });
    }
    (s.sim.manualTears || []).forEach((m) => {
      const age = (simulation.time - m.t) / 16;
      if (age >= 0 && age <= 1 && realms.indexOf(m.realm) >= 0) {
        out.push(Object.assign({}, m, { age: age }));
      }
    });
    return out;
  };
  simulation.spawnTear = function (realm) {
    const s = currentState();
    const zones = A9.anchors.nexusZones(realm);
    if (!zones.length) {
      return;
    }
    const r = A9.rng(s.seed, "manual-tear", (s.sim.manualTears || []).length, simulation.time);
    const z = zones[Math.floor(r() * zones.length)];
    const len = 40;
    const path = [];
    for (let i = 0; i <= 10; i++) {
      const t = i / 10 - 0.5;
      path.push([len * t, (i % 2 ? 1 : -1) * (4 + r() * 6)]);
    }
    s.sim.manualTears = (s.sim.manualTears || [])
      .filter((m) => simulation.time - m.t < 16)
      .concat([
        {
          realm: realm,
          x: z.x + (r() - 0.5) * z.r,
          y: z.y + (r() - 0.5) * z.r,
          r: 40,
          t: simulation.time,
          path: path,
        },
      ]);
    if (!simulation.playing) {
      simulation.forceAnimate = performance.now() + 3500;
    }
  };

  // ---------------- celestial ----------------
  const calendar = () => A9.world.calendar;
  // each sun's state in a month: the realm it shines on, or dormant
  simulation.sunState = function (month) {
    const c = currentState().celestial;
    const i = (month - 1) % calendar().months;
    return Object.fromEntries(calendar().suns.map((sun) => [sun.id, c.suns[sun.id][i]]));
  };
  // the suns as seen from a realm this month: {id, label, character, present, dormant}
  simulation.sunsIn = function (realm) {
    const state = simulation.sunState(currentState().celestial.month);
    return calendar().suns.map((sun) => ({
      id: sun.id,
      label: sun.label,
      character: sun.character,
      present: state[sun.id] === realm,
      dormant: state[sun.id] === A9.format.DORMANT,
    }));
  };
  // Is a sun of this character shining on the realm?
  simulation.hasSun = (realm, character) =>
    simulation.sunsIn(realm).some((sun) => sun.present && sun.character === character);
  // How far the cold season holds a realm's seasonal land: none under a summer sun, most
  // under a winter sun alone, and a middling grip when every sun is away.
  simulation.winterAmount = function (realm) {
    if (simulation.hasSun(realm, "summer")) {
      return 0;
    }
    return simulation.hasSun(realm, "winter") ? 0.85 : 0.6;
  };
  // months each sun shines on each realm, and whether `sun` outlasts every other sun everywhere
  simulation.scheduleCheck = function (sunId) {
    const c = currentState().celestial;
    const count = (id, realm) => c.suns[id].filter((code) => code === realm).length;
    const realms = A9.realms.ids();
    const months = Object.fromEntries(
      calendar().suns.map((sun) => [sun.id, Object.fromEntries(realms.map((r) => [r, count(sun.id, r)]))]),
    );
    const others = calendar().suns.filter((sun) => sun.id !== sunId);
    const ok = realms.every((realm) => others.every((sun) => months[sunId][realm] > months[sun.id][realm]));
    return { ok: ok, months: months };
  };
  simulation.moonsIn = function (realm) {
    return currentState().celestial.moons.filter((m) => m.presence === realm).length;
  };
  // Sky events that hold now, from the conditions the world's rules give them.
  simulation.events = function () {
    const ev = [];
    const moons = calendar().moons;
    const celestial = currentState().celestial;
    Object.entries(A9.rules.celestial.events || {}).forEach(([id, event]) => {
      switch (event.when.type) {
        case "allMoonsIn":
          A9.realms.ids().forEach((realm) => {
            if (simulation.moonsIn(realm) === moons) {
              ev.push({ id: id, realm: realm });
            }
          });
          break;
        case "noMoonsIn":
          A9.realms.ids().forEach((realm) => {
            if (simulation.moonsIn(realm) === 0) {
              ev.push({ id: id, realm: realm });
            }
          });
          break;
        case "pairTogether":
          if (celestial.twin && celestial.twin.length === 2) {
            ev.push({ id: id, moons: celestial.twin });
          }
          break;
        case "phasing":
        case "manual":
          // started by the author, not read from the sky
          break;
        default:
          throw new Error("Unknown sky event condition: " + event.when.type);
      }
    });
    return ev;
  };
  // Does an event that holds now carry this effect on the realm (or on the medium)?
  simulation.effectActive = function (effect, realm) {
    return simulation
      .events()
      .some(
        (e) =>
          A9.rules.celestial.events[e.id].effect === effect && (!realm || !e.realm || e.realm === realm),
      );
  };
  // how stirred the shared medium is: events that agitate it, and a crossing in progress
  simulation.mediumAgitation = function () {
    const stirred = simulation.events().some((e) => A9.rules.celestial.events[e.id].agitates);
    const crossing = performance.now() < (simulation.crossingUntil || 0);
    return (stirred ? 0.7 : 0) + (crossing ? 0.6 : 0);
  };
  // a moon moves to the next realm; a twin pair moves together
  const stepMoon = (moon) => {
    moon.presence = A9.realms.next(moon.presence);
  };
  simulation.phaseMoon = function (i, quiet) {
    const c = currentState().celestial;
    stepMoon(c.moons[i]);
    if (c.twin && c.twin.indexOf(i) >= 0) {
      stepMoon(c.moons[c.twin[0] === i ? c.twin[1] : c.twin[0]]);
    }
    A9.render.addFx({ type: "aurora", dur: quiet ? 1800 : 2600, intensity: 0.7 });
    A9.emit("sky");
  };
  simulation.crossing = function () {
    const c = currentState().celestial;
    c.crossings = (c.crossings || 0) + 1;
    const r = A9.Rand([currentState().seed, "crossing", c.crossings]);
    const minimum = A9.rules.celestial.events.crossing.when.min;
    const idx = c.moons
      .map((moon, i) => i)
      .sort(() => r.next() - 0.5)
      .slice(0, r.int(minimum, minimum + 2));
    idx.forEach((k) => stepMoon(c.moons[k]));
    simulation.crossingUntil = performance.now() + 6000;
    A9.render.addFx({ type: "aurora", dur: 6000, intensity: 1.6 });
    A9.emit("sky", { crossing: idx });
    return idx;
  };
  simulation.moonfall = function () {
    A9.render.addFx({ type: "moonfall", dur: 5200 });
    A9.render.addFx({ type: "aurora", dur: 5200, intensity: 0.9, palette: ["#8affea", "#fff1c4"] });
  };
  simulation.setMonth = function (m) {
    const c = currentState().celestial;
    const prev = simulation.sunState(c.month);
    c.month = A9.clamp(m | 0, 1, calendar().months);
    const next = simulation.sunState(c.month);
    if (calendar().suns.some((sun) => prev[sun.id] !== next[sun.id])) {
      A9.render.addFx({
        type: "aurora",
        dur: 3200,
        intensity: 0.8,
        palette: ["#ffd27a", "#ff8a6a", "#7dffe6"],
      });
    }
    A9.emit("sky");
  };

  // ---------------- the bridge ----------------
  // A bridge is the same stretch of the shared medium in every realm. Its manifestation is a
  // function of the sky (which moons are where, which suns are dormant), never a fixed place.
  // The basin list comes from water that is open in EVERY realm. Illustrative.
  let bridgeCache = { key: null };
  simulation.reset = function () {
    Object.assign(simulation, {
      time: 0,
      playing: false,
      speed: 1,
      forceAnimate: 0,
      crossingUntil: 0,
    });
    simulation.resetBridge();
  };
  simulation.bridgeKey = function () {
    const c = currentState().celestial;
    const ids = A9.realms.ids();
    const mask = c.moons.map((m) => ids.indexOf(m.presence)).join("");
    const dormant = calendar()
      .suns.filter((sun) => simulation.sunState(c.month)[sun.id] === A9.format.DORMANT)
      .map((sun) => sun.id)
      .join("+");
    return mask + "|" + dormant + "|" + currentState().seed;
  };
  simulation.bridge = function () {
    const world = A9.app.world;
    if (!world || !world.medium.basins.length) {
      return null;
    }
    const key = simulation.bridgeKey();
    if (bridgeCache.key === key && bridgeCache.medium === world.medium) {
      return bridgeCache.val;
    }
    const r = A9.Rand([key, "bridge"]);
    const b = world.medium.basins[Math.floor(r.next() * world.medium.basins.length)];
    const rad = A9.clamp(b.room * 0.85, 60, 150);
    const n = new A9.Noise(A9.hashStr(key));
    const pts = [];
    for (let i = 0; i < 40; i++) {
      const a = (i / 40) * Math.PI * 2;
      const rr =
        rad *
        (0.75 + 0.35 * n.fbm(Math.cos(a) * 1.3, Math.sin(a) * 1.3, 3)) *
        (1 + 0.25 * Math.cos(2 * a + r.next() * 0.2));
      pts.push([b.x + Math.cos(a) * rr * 1.3, b.y + Math.sin(a) * rr * 0.85]);
    }
    const manifestations = A9.anchors.bridge.manifestations;
    const val = {
      x: b.x,
      y: b.y,
      r: rad,
      pts: A9.chaikin(pts, 1, true),
      topo: manifestations[Math.floor(r.next() * manifestations.length)],
      key: key,
      prev: bridgeCache.val ? bridgeCache.val.pts : null,
    };
    bridgeCache = { key: key, val: val, medium: world.medium };
    return val;
  };
  simulation.resetBridge = function () {
    bridgeCache = { key: null };
  };
  A9.sim = simulation;
})((window.A9 = window.A9 || {}));
