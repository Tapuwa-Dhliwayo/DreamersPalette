/* generator.islands — islands that live in their own frame, and the groups that place them.
 *
 * An island archetype (high, cone, ria, atoll, spire, shoal, chalk, obsidian, tower) is a
 * small landmass drawn around its own origin, so it can drift or jump without being
 * redrawn. A landmass definition with an island role lists `members`; each member picks an
 * archetype, a size and a layout (point, scatter, arc, chain, open-water) and says how its
 * islands behave: drift (bounded, inside a zone), phase (jumps far), alternate (between
 * fixed positions), frozen, fixed. Aerial isles are the same archetypes riding a route.
 *
 * Each island record: {id, group, kind, family, tag, behaviour, realm, home, L, zone, area}. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const { smooth } = A9;
  const generator = A9.gen;
  const { Landmass, SegList, computeBBox, seeds } = generator.parts;

  const span = (R, value) => (Array.isArray(value) ? R.range(value[0], value[1]) : value);

  // ---------------- archetypes ----------------
  function islandLM(id, kind, nseed, o) {
    const L = new Landmass(
      Object.assign(
        {
          id: id,
          kind: kind,
          local: true,
          nseedKey: nseed + "|" + kind,
          nW: new A9.Noise(A9.hashStr(nseed + "w")),
          nC: new A9.Noise(A9.hashStr(nseed + "c")),
          nT: new A9.Noise(A9.hashStr(nseed + "t")),
          ruggedFreq: 1 / 120,
        },
        o,
      ),
    );
    // a tight frame: the reach of warp and coast noise plus a shelf margin
    L.bbox = computeBBox(L, 4 + Math.max(4, (o.coastAmp || 4) * 0.3));
    L.ranges = [];
    return L;
  }

  // Default biome rules of each archetype (the vocabulary of generator.climate.js).
  const archetypeClimate = {
    high: (size) => [
      { biome: "pale stone", when: { elev: { gt: 0.5 } } },
      { biome: "coral sand", when: { shore: { lt: size * 0.06 + 1.2 } } },
      { biome: "forest", when: { elev: { gt: 0.32 } } },
      { biome: "jungle" },
    ],
    cone: (size, L) => [
      ...(L.breach ? [{ biome: "caldera lake", when: { centre: { lt: 0.36 } } }] : []),
      { biome: "volcanic slopes", when: { elev: { gt: 0.45 } } },
      { biome: "volcanic slopes", when: { shore: { lt: 1.5 } } },
      { biome: "jungle", when: { noise: { scale: 8, oct: 2, gt: 0 } } },
      { biome: "volcanic slopes" },
    ],
    ria: () => [
      { biome: "beach", when: { shore: { lt: 1.4 } } },
      { biome: "rose limestone", when: { elev: { gt: 0.3 } } },
      { biome: "rose limestone", when: { noise: { scale: 10, oct: 2, gt: 0.1 } } },
      { biome: "sage downs" },
    ],
    atoll: () => [
      { biome: "jungle", when: { shore: { gt: 1.2 }, noise: { kind: "n2", scale: 3, gt: -0.2 } } },
      { biome: "coral sand" },
    ],
    spire: () => [{ biome: "pale stone", when: { elev: { gt: 0.5 } } }, { biome: "fracture cliffs" }],
    shoal: () => [{ biome: "sage downs", when: { shore: { gt: 2.2 } } }, { biome: "coral sand" }],
    chalk: () => [
      { biome: "chalk", when: { elev: { gt: 0.38 } } },
      { biome: "fracture cliffs", when: { shore: { lt: 2 } } },
      { biome: "sage downs" },
    ],
    obsidian: () => [
      { biome: "active lava", when: { noise: { kind: "ridged", scale: 6, oct: 3, gt: 0.9 } } },
      { biome: "obsidian" },
    ],
    tower: () => [
      { biome: "tower stone", when: { centre: { lt: 0.35 } } },
      { biome: "beach", when: { shore: { lt: 1.5 } } },
      { biome: "sage downs" },
    ],
  };
  // an archetype's volcano, as the relief reads it
  const volcano = (spec) =>
    Object.assign({ x: 0, y: 0, cr: 0, cd: 0 }, spec);

  generator.ARCHETYPES = [
    "high",
    "high-main",
    "cone",
    "ria",
    "atoll",
    "sky-lagoon",
    "spire",
    "shoal",
    "chalk",
    "obsidian",
    "tower",
    "barrier",
    "rock",
    "lagoon",
    "reef-ring",
    "terrace",
    "hook",
  ];

  // kind: an archetype; R: the island's random stream; climate: optional rules replacing
  // the archetype's own
  function makeIsland(kind, id, R, nseed, size, climate, heading = 0) {
    const segs = new SegList();
    let L;
    switch (kind) {
      case "high":
      case "high-main": {
        const strokes = kind === "high-main" ? 4 : R.int(2, 3);
        for (let s = 0; s < strokes; s++) {
          const heading = R.range(0, Math.PI * 2);
          const length = size * R.range(0.8, 1.5);
          const points = [[0, 0, size * R.range(0.45, 0.6)]];
          let x = 0,
            y = 0,
            a = heading;
          for (let i = 0; i < 4; i++) {
            a += R.range(-0.6, 0.6);
            x += (Math.cos(a) * length) / 4;
            y += (Math.sin(a) * length) / 4;
            points.push([x, y, size * R.range(0.18, 0.4) * (1 - i / 5)]);
          }
          segs.chain(points);
        }
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(),
          coastAmp: size * 0.3,
          warpAmp: size * 0.35,
          coastFreq: 1 / (size * 0.7),
          warpFreq: 1 / (size * 1.6),
          baseElev: 0.2,
          hillAmp: 0.16,
          inland: size * 0.6,
          cliffBias: 0.35,
        });
        L.volcanoes = [
          volcano({
            x: R.range(-size * 0.2, size * 0.2),
            y: R.range(-size * 0.2, size * 0.2),
            r: size * 0.7,
            h: R.range(0.35, 0.55),
            gullies: R.int(7, 12),
          }),
        ];
        break;
      }
      case "cone": {
        const heading = R.range(0, Math.PI);
        const elongation = size * R.range(0, 0.5);
        segs.cap(
          -Math.cos(heading) * elongation,
          -Math.sin(heading) * elongation,
          size * 0.8,
          Math.cos(heading) * elongation,
          Math.sin(heading) * elongation,
          size * 0.65,
        );
        const breach = R.next() < 0.3;
        const cuts = breach
          ? [
              Math.cos(heading + 1.6) * size * 0.9,
              Math.sin(heading + 1.6) * size * 0.9,
              size * 0.4,
              1,
            ]
          : [];
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(),
          cuts: new Float32Array(cuts),
          coastAmp: size * 0.2,
          warpAmp: size * 0.25,
          coastFreq: 1 / (size * 0.5),
          warpFreq: 1 / (size * 1.4),
          baseElev: 0.08,
          hillAmp: 0.05,
          inland: size * 0.5,
          cliffBias: 0.5,
        });
        L.volcanoes = [
          volcano({
            r: size * 0.95,
            h: R.range(0.6, 0.9),
            cr: size * (breach ? 0.42 : 0.16),
            cd: breach ? 0.9 : 0.4,
            gullies: R.int(10, 16),
            caldera: breach,
          }),
        ];
        L.breach = breach;
        break;
      }
      case "ria": {
        const strokes = R.int(3, 4);
        for (let s = 0; s < strokes; s++) {
          const heading = (s / strokes) * Math.PI * 2 + R.range(-0.6, 0.6);
          segs.cap(
            0,
            0,
            size * 0.55,
            Math.cos(heading) * size * R.range(0.85, 1.3),
            Math.sin(heading) * size * R.range(0.85, 1.3),
            size * R.range(0.2, 0.32),
          );
        }
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(),
          coastAmp: size * 0.42,
          warpAmp: size * 0.5,
          coastFreq: 1 / (size * 0.45),
          warpFreq: 1 / (size * 1.1),
          baseElev: 0.14,
          hillAmp: 0.22,
          inland: size * 0.5,
          cliffBias: 0.3,
        });
        break;
      }
      case "atoll":
      case "sky-lagoon": {
        const skyLagoon = kind === "sky-lagoon";
        const nC = new A9.Noise(A9.hashStr(nseed + "c"));
        const ring = size,
          width = Math.max(2.4, size * R.range(0.12, 0.2));
        L = islandLM(id, kind, nseed, {
          segs: new Float32Array([0, 0, 0, 0, size, size]),
          coastAmp: 2,
          warpAmp: 2,
        });
        const squash = skyLagoon ? R.range(1.18, 1.45) : R.range(0.75, 1.2);
        const heading = skyLagoon ? R.range(0, Math.PI) : 0;
        const cos = Math.cos(heading), sin = Math.sin(heading);
        const radiusAt = (x, y) => {
          if (!skyLagoon) return Math.hypot(x, y * squash);
          const u = x * cos - y * sin;
          const v = x * sin + y * cos;
          const bend = size * 0.23 * Math.cos(u / size * 2);
          return Math.hypot(u, (v + bend) * squash) + size * 0.26 * nC.n2(u / size * 1.8, v / size * 1.8);
        };
        L.fieldFn = function (x, y, oct) {
          const d = radiusAt(x, y);
          const wobble = size * 0.12 * nC.fbm(x / (size * 0.5), y / (size * 0.5), 3);
          const v = width - Math.abs(d + wobble - ring);
          return (
            v +
            1.6 * nC.fbm(x / 4, y / 4, Math.min(oct, 6) - 1) -
            1.4 * Math.max(0, nC.n2(x / 5, y / 5))
          );
        };
        L.elevFn = (x, y, F) => 0.04 * smooth(0, 1.5, F);
        L.lagoonFn = (x, y) => radiusAt(x, y) < ring - width * 0.6;
        L.reefFn = (x, y) => Math.abs(radiusAt(x, y) - ring) < width * 2.2;
        L.bbox = [-size * 1.6 - 14, -size * 1.6 - 14, size * 1.6 + 14, size * 1.6 + 14];
        break;
      }
      case "spire": {
        segs.disk(0, 0, size);
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(),
          coastAmp: size * 0.35,
          warpAmp: size * 0.4,
          coastFreq: 1 / (size * 0.6),
          warpFreq: 1 / (size * 2),
          baseElev: 0.6,
          hillAmp: 0.2,
          inland: size * 0.25,
          cliffBias: 1,
        });
        break;
      }
      case "shoal": {
        const heading = R.range(0, Math.PI);
        segs.cap(
          -Math.cos(heading) * size,
          -Math.sin(heading) * size,
          size * 0.14,
          Math.cos(heading) * size,
          Math.sin(heading) * size,
          size * 0.09,
        );
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(),
          coastAmp: size * 0.07,
          warpAmp: size * 0.2,
          coastFreq: 1 / (size * 0.25),
          warpFreq: 1 / (size * 0.8),
          baseElev: 0.03,
          hillAmp: 0.02,
          inland: 10,
          cliffBias: 0,
        });
        break;
      }
      case "chalk": {
        for (let s = 0; s < 3; s++) {
          const heading = R.range(0, Math.PI * 2);
          segs.cap(
            0,
            0,
            size * 0.7,
            Math.cos(heading) * size * 0.7,
            Math.sin(heading) * size * 0.7,
            size * 0.38,
          );
        }
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(),
          coastAmp: size * 0.22,
          warpAmp: size * 0.3,
          coastFreq: 1 / (size * 0.5),
          warpFreq: 1 / (size * 1.5),
          baseElev: 0.32,
          hillAmp: 0.12,
          inland: size * 0.15,
          cliffBias: 0.95,
        });
        break;
      }
      case "obsidian": {
        for (let s = 0; s < 5; s++) {
          const heading = (s / 5) * Math.PI * 2 + R.range(-0.3, 0.3);
          segs.cap(
            0,
            0,
            size * 0.55,
            Math.cos(heading) * size * 1.1,
            Math.sin(heading) * size * 1.1,
            size * 0.12,
          );
        }
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(),
          coastAmp: size * 0.16,
          warpAmp: size * 0.15,
          coastFreq: 1 / (size * 0.3),
          warpFreq: 1 / size,
          baseElev: 0.3,
          hillAmp: 0.25,
          inland: size * 0.3,
          cliffBias: 0.8,
        });
        break;
      }
      case "hook": {
        // One horseshoe-shaped ridge, open toward the recorded inlet.
        const angle = heading + Math.PI;
        for (let i = 0; i < 12; i++) {
          const theta = angle + (i - 6) * Math.PI / 9;
          const next = theta + Math.PI / 9;
          segs.cap(size * 0.66 * Math.cos(theta), size * 0.57 * Math.sin(theta), size * 0.31,
            size * 0.66 * Math.cos(next), size * 0.57 * Math.sin(next), size * 0.29);
        }
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(), coastAmp: size * 0.1, warpAmp: size * 0.17,
          coastFreq: 2.7 / size, warpFreq: 1.8 / size, baseElev: 0.35,
          hillAmp: 0.26, inland: size * 0.36, cliffBias: 0.9,
        });
        break;
      }
      case "barrier":
      case "rock":
      case "lagoon":
      case "reef-ring":
      case "terrace": {
        // Local coordinates follow the channel or the tangent to a rim.
        const point = (u, v, w) => [
          size * (u * Math.cos(heading) - v * Math.sin(heading)),
          size * (u * Math.sin(heading) + v * Math.cos(heading)),
          size * w,
        ];
        const rocky = kind === "rock";
        const lagoon = kind === "lagoon";
        const ring = kind === "reef-ring";
        const broad = kind === "terrace";
        const steps = broad ? 12 : 8;
        const spine = [];
        for (let i = 0; i <= steps; i++) {
          const t = i / steps;
          const u = (2 * t - 1) * (broad ? 0.42 : 0.83);
          const bend = ring ? 0.36 * u * u : 0.1 * Math.sin(t * 6.28);
          const width = broad ? 0.52 : lagoon ? 0.28 : 0.19;
          const reach = width * (0.54 + 0.52 * Math.sin(Math.PI * t));
          spine.push(point(u, bend + R.range(-0.045, 0.045), reach * R.range(0.8, 1.16)));
        }
        segs.chain(spine);
        if (rocky || broad || ring) {
          for (let i = 1; i < steps; i += 2) {
            const [x, y, radius] = spine[i];
            const angle = heading + (i % 4 === 1 ? -1 : 1) * R.range(0.7, 1.7);
            const arm = radius * R.range(0.85, 1.42);
            segs.cap(x, y, radius * 0.63, x + arm * Math.cos(angle), y + arm * Math.sin(angle), radius * 0.24);
          }
        }
        const cuts = lagoon ? [...point(0.08, 0.02, 0.115), 1] : [];
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(), cuts: new Float32Array(cuts),
          coastAmp: size * (rocky ? 0.12 : 0.07),
          warpAmp: size * 0.13, coastFreq: 3 / size, warpFreq: 1.6 / size,
          baseElev: rocky ? 0.48 : broad ? 0.3 : 0.045,
          hillAmp: rocky ? 0.26 : 0.08, inland: size * 0.32,
          cliffBias: rocky ? 0.96 : broad ? 0.65 : 0.08,
        });
        // The continental skeleton uses a fixed 26-unit smooth union, too
        // wide for an island only a few units across. Blend at local scale.
        const segments = L.segs;
        L.fieldFn = (x, y, oct) => {
          const wx = x + size * 0.09 * L.nW.fbm(x * 2 / size, y * 2 / size, 3);
          const wy = y + size * 0.12 * L.nW.fbm(x * 2 / size + 9, y * 2 / size, 3);
          let field = -Infinity;
          for (let k = 0; k < segments.length; k += 6) {
            const ax = segments[k], ay = segments[k + 1];
            const vx = segments[k + 2] - ax, vy = segments[k + 3] - ay;
            const t = A9.clamp(((wx - ax) * vx + (wy - ay) * vy) / (vx * vx + vy * vy || 1), 0, 1);
            const width = segments[k + 4] * (1 - t) + segments[k + 5] * t;
            field = Math.max(field, width - Math.hypot(wx - ax - t * vx, wy - ay - t * vy));
          }
          const edge = size * (rocky ? 0.16 : 0.09) * L.nC.fbm(x * 4 / size, y * 4 / size, Math.min(oct, 5));
          return lagoon ? Math.min(field + edge, Math.hypot(x - cuts[0], y - cuts[1]) - cuts[2]) : field + edge;
        };
        if (lagoon) {
          const [cx, cy, r] = cuts;
          L.lagoonFn = (x, y) => Math.hypot(x - cx, y - cy) < r;
        }
        if (ring) {
          // The outside of the reef is steeper. The open face slopes into sand.
          L.elevFn = (x, y, F) => 0.06 + 0.55 * smooth(-size * 0.04, size * 0.1,
            x * Math.sin(heading) - y * Math.cos(heading)) * smooth(0, 1.5, F);
        }
        break;
      }
      case "tower": {
        segs.disk(0, 0, size);
        segs.cap(0, 0, size * 0.6, size * 1.1, size * 0.5, size * 0.25);
        L = islandLM(id, kind, nseed, {
          segs: segs.f32(),
          coastAmp: size * 0.18,
          warpAmp: size * 0.25,
          coastFreq: 1 / (size * 0.5),
          warpFreq: 1 / (size * 1.5),
          baseElev: 0.18,
          hillAmp: 0.1,
          inland: size * 0.4,
          cliffBias: 0.6,
        });
        break;
      }
      default:
        throw new Error("Unknown island archetype: " + kind);
    }
    L.size = size;
    const archetype = { "high-main": "high", "sky-lagoon": "atoll", rock: "spire", hook: "chalk", barrier: "shoal",
      lagoon: "atoll", terrace: "chalk", "reef-ring": "shoal" }[kind] || kind;
    generator.climate.compile(L, climate || archetypeClimate[archetype](size, L));
    return L;
  }
  generator.parts.makeIsland = makeIsland;

  // ---------------- layouts ----------------
  // The positions of a member's islands, as [x, y] pairs.
  function layoutPoints(state, def, member, count, R, taken) {
    const layout = member.layout;
    switch (layout.type) {
      case "point":
        return [layout.at];
      case "scatter": {
        const points = [];
        for (let t = 0; t < 600 && points.length < count; t++) {
          const heading = R.range(0, Math.PI * 2),
            reach = layout.spread * Math.sqrt(R.next());
          const p = [
            layout.at[0] + Math.cos(heading) * reach,
            layout.at[1] + Math.sin(heading) * reach * 0.75,
          ];
          if (points.every((q) => Math.hypot(q[0] - p[0], q[1] - p[1]) > layout.minGap)) {
            points.push(p);
          }
        }
        return points;
      }
      case "arc": {
        const points = [];
        for (let i = 0; i < count; i++) {
          const t =
            ((layout.from + (layout.to - layout.from) * (i / Math.max(1, count - 1))) * Math.PI) /
            180;
          points.push([
            layout.at[0] + Math.cos(t) * layout.radius + R.range(-layout.jitter, layout.jitter),
            layout.at[1] + Math.sin(t) * layout.radius + R.range(-layout.jitter, layout.jitter),
          ]);
        }
        return points;
      }
      case "chain": {
        const route = A9.catmull(layout.points, false, 10);
        const points = [];
        for (let i = 0; i < count; i++) {
          const p = A9.pointAlong(route, (i + 0.5) / count, false);
          points.push([p.x, p.y]);
        }
        return points;
      }
      case "open-water": {
        const points = [];
        for (let t = 0; t < 2000 && points.length < count; t++) {
          const p = [
            R.range(layout.area.x[0], layout.area.x[1]),
            R.range(layout.area.y[0], layout.area.y[1]),
          ];
          if (generator.openWater(def.realm, p[0], p[1], taken.concat(pointsAsIslands(points)), layout.clearance)) {
            points.push(p);
          }
        }
        return points;
      }
      default:
        throw new Error("Unknown layout: " + layout.type);
    }
  }
  const pointsAsIslands = (points) =>
    points.map((p) => ({ home: { x: p[0], y: p[1] }, L: { size: 20 } }));

  // An island's size from a member's `size`: a number, a [min, max] range, or for an arc
  // {base, bulge} (bigger toward the middle) and for a chain {base, swing}.
  function islandSize(member, i, count, R) {
    const size = member.size;
    if (Array.isArray(size) || typeof size === "number") {
      return span(R, size);
    }
    switch (member.layout.type) {
      case "arc": {
        const mid = 1 - Math.abs(i / Math.max(1, count - 1) - 0.5) * 1.6;
        return size.base + size.bulge * mid * R.range(0.7, 1.2);
      }
      case "chain":
        return size.base + size.swing * Math.sin(i * 1.7);
      default:
        throw new Error("A {base, ...} size needs an arc or chain layout.");
    }
  }

  // ---------------- groups ----------------
  const ISLAND_ROLES = [
    "archipelago-nation",
    "phase-isles",
    "alternating-island",
    "frontier-family",
    "landmark",
  ];
  generator.ISLAND_ROLES = ISLAND_ROLES;
  function defaultBehaviour(role) {
    switch (role) {
      case "archipelago-nation":
      case "frontier-family":
        return "drift";
      case "phase-isles":
        return "phase";
      case "alternating-island":
        return "alternate";
      case "landmark":
        return "fixed";
      default:
        throw new Error("Role " + role + " does not place islands.");
    }
  }
  // landmarks and alternating islands are one island: their definition is the member
  function membersOf(def) {
    if (def.members) {
      return def.members;
    }
    const home = def.positions ? def.positions[0] : def.at;
    return [
      {
        archetype: def.archetype,
        heading: def.heading,
        count: 1,
        size: def.size,
        layout: { type: "point", at: [home.x === undefined ? home[0] : home.x, home.y === undefined ? home[1] : home.y] },
      },
    ];
  }

  function buildGroupIslands(state, def, out) {
    const sd = seeds(state, def.id);
    const groupBehaviour = def.behaviour || defaultBehaviour(def.role);
    let sharedStream = null;
    membersOf(def).forEach((member, memberIndex) => {
      const R = A9.Rand([state.seed, def.id, "place", sd.terrain, memberIndex]);
      const sharedR = () => {
        sharedStream = sharedStream || A9.Rand([state.seed, def.id, "unstable", sd.terrain]);
        return sharedStream;
      };
      const count = member.count || 1;
      const stream = member.layout.type === "open-water" ? sharedR() : R;
      const points = layoutPoints(state, def, member, count, stream, out.filter((o) => o.realm === def.realm));
      points.forEach((p, i) => {
        const archetype = Array.isArray(member.archetype)
          ? member.archetype[stream.next() < 0.5 ? 0 : 1]
          : member.archetype;
        const size = islandSize(member, i, points.length, stream);
        const index = out.filter((o) => o.group === def.id).length;
        const nseed = [state.seed, def.id, index, sd.coast].join("|");
        const shape = A9.Rand([nseed, "shape"]);
        const L = makeIsland(
          archetype,
          def.id + "-" + index,
          shape,
          nseed,
          member.fitted ? size : size * (0.85 + 0.3 * A9.rng(nseed, "sz")()),
          member.climate,
          member.heading,
        );
        L.realm = def.realm;
        const behaviour = member.behaviour || groupBehaviour;
        const zone = member.zone || (def.zone && !member.family ? def.zone : null);
        const record = {
          id: def.id + "-" + index,
          group: def.id,
          kind: archetype,
          family: member.family || null,
          tag: member.tag || null,
          harbour: member.harbour || null,
          behaviour: behaviour,
          realm: def.realm,
          home: { x: p[0], y: p[1] },
          L: L,
          glyph: member.glyph || null,
          zone: zone ? { key: member.family || def.id, pad: zone.pad, colour: zone.colour, style: zone.style } : null,
          driftAmp: member.drift || def.drift || [10, 20],
          area: member.layout.type === "open-water" ? member.layout.area : null,
        };
        if (def.positions) {
          record.positions = def.positions;
        }
        if (member.orbit) {
          record.orbit = member.orbit;
        }
        out.push(record);
      });
    });
  }

  // Island records of every island group in the world, in the definition's order.
  generator.buildIslands = function (state) {
    const out = [];
    A9.anchors.landmasses
      .filter((def) => ISLAND_ROLES.includes(def.role))
      .forEach((def) => buildGroupIslands(state, def, out));
    // drift amplitudes: illustrative pacing; what is canon is only bounded versus unbounded
    out.forEach((o) => {
      const r = A9.rng(state.seed, o.id, "drift");
      o.drift = {
        A: o.behaviour === "drift" ? o.driftAmp[0] + (o.driftAmp[1] - o.driftAmp[0]) * r() : 0,
        w1: 0.18 + 0.2 * r(),
        w2: 0.31 + 0.3 * r(),
        p1: r() * 6.28,
        p2: r() * 6.28,
        p3: r() * 6.28,
      };
    });
    return out;
  };

  // Is a point of a realm's open water clear of every reserved circle and every island?
  generator.openWater = function (realm, x, y, islands, margin) {
    for (const [cx, cy, r] of A9.anchors.reserved(realm)) {
      if (Math.hypot(x - cx, y - cy) < r) {
        return false;
      }
    }
    for (const o of islands || []) {
      if (Math.hypot(x - o.home.x, y - o.home.y) < margin + (o.L ? o.L.size : 20)) {
        return false;
      }
    }
    return true;
  };

  // ---------------- aerial isles ----------------
  // Isles riding a closed route high above the surface. Every aerial definition gives one entry.
  generator.buildAerials = function (state) {
    return A9.anchors.landmasses
      .filter((def) => def.role === "aerial")
      .map((def) => {
        const sd = seeds(state, def.id);
        const R = A9.Rand([state.seed, def.id, "terrain", sd.terrain]);
        const Rc = A9.Rand([state.seed, def.id, "coast", sd.coast]);
        const ctrl = def.route.map((p) => [
          p[0] + Rc.range(-def.jitter[0], def.jitter[0]),
          p[1] + Rc.range(-def.jitter[1], def.jitter[1]),
        ]);
        const route = A9.catmull(ctrl, true, 16);
        const isles = [];
        for (let i = 0; i < def.count; i++) {
          const nseed = [state.seed, def.id, i, sd.coast].join("|");
          const size = span(R, def.size);
          const L = makeIsland(
            def.archetype,
            def.id + "-" + i,
            A9.Rand([nseed, "shape"]),
            nseed,
            size,
            def.climate,
          );
          L.realm = def.realm;
          isles.push({
            id: def.id + "-" + i,
            L: L,
            u0: i / def.count + R.range(-0.03, 0.03),
            alt: R.range(0.85, 1.15),
          });
        }
        return { id: def.id, realm: def.realm, route: route, ctrl: ctrl, isles: isles };
      });
  };
})((window.A9 = window.A9 || {}));
