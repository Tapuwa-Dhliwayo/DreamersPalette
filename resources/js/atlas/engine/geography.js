/* Regional footprints are derived from the final coastline. A front can only
 * advance across a shared edge on its own host. Ties follow stable entry order. */
(function (A9) {
  "use strict";

  function allocate(grid, masses, hyd) {
    const specs = A9.rules.geography?.territories;
    if (!specs?.length) return null;
    const { w, h, px, F, id } = grid;
    const owner = new Uint16Array(F.length);
    const net = new Uint32Array(masses.length);
    const eligible = new Uint8Array(F.length);
    for (let i = 0; i < F.length; i++) {
      if (F[i] <= 0 || A9.gen.lakeCover(hyd, (i % w + 0.5) * px, (Math.floor(i / w) + 0.5) * px) > 0.5) continue;
      net[id[i]]++;
      eligible[i] = 1;
    }
    const edgeNoise = new A9.Noise("regional-boundaries");
    const regions = specs.map((spec, index) => {
      const host = masses.findIndex(m => m.id === spec.host);
      const cells = net[host] || 0;
      const nominal = Math.PI * spec.radius ** 2 / (px * px);
      const target = spec.min != null || spec.max != null
        ? cells * ((spec.min ?? spec.max) + (spec.max ?? spec.min)) / 200
        : nominal;
      const [cx, cy] = spec.centre;
      const frontier = new A9.gen.Heap(256);
      const seen = new Set();
      const stretch = spec.elongated ? 2.5 : 1;
      const distance = i => {
        const dx = (i % w + 0.5) * px - cx;
        const dy = (Math.floor(i / w) + 0.5) * px - cy;
        const d = dx * dx * stretch + dy * dy / stretch;
        return d * (1 + 0.23 * edgeNoise.fbm(dx/32 + index, dy/32, 3));
      };
      function offer(i) {
        if (!eligible[i] || id[i] !== host || owner[i] || seen.has(i)) return;
        seen.add(i);
        frontier.push(distance(i), i);
      }
      let seed = -1, nearest = Infinity;
      for (let i = 0; i < F.length; i++) {
        if (!eligible[i] || id[i] !== host || owner[i]) continue;
        const dx = (i % w + 0.5) * px - cx;
        const dy = (Math.floor(i / w) + 0.5) * px - cy;
        const d = dx*dx + dy*dy;
        if (d < nearest) {
          nearest = d;
          seed = i;
        }
      }
      const footprint = { ...spec, cells: [], total: cells, target: Math.round(target), boundary: "" };
      function claim(i) {
        owner[i] = index + 1;
        footprint.cells.push(i);
        if (i % w) offer(i - 1);
        if (i % w < w - 1) offer(i + 1);
        if (i >= w) offer(i - w);
        if (i < w * (h - 1)) offer(i + w);
      }
      if (seed >= 0) claim(seed);
      function advance() {
        if (footprint.cells.length >= footprint.target) return false;
        while (frontier.n) {
          const next = frontier.pop();
          if (owner[next]) continue;
          claim(next);
          return true;
        }
        return false;
      }
      return { footprint, advance };
    });
    let active = regions;
    while (active.length) active = active.filter(region => region.advance());
    const footprints = regions.map(region => region.footprint);
    return boundaries(footprints, owner, grid);
  }

  function boundaries(footprints, owner, { w, px }) {
    for (const region of footprints) {
      for (const i of region.cells) {
        const x = i % w, y = Math.floor(i / w);
        if (x === 0 || owner[i - 1] !== owner[i]) region.boundary += 'M'+x+' '+y+'v1';
        if (x === w - 1 || owner[i + 1] !== owner[i]) region.boundary += 'M'+(x+1)+' '+y+'v1';
        if (owner[i - w] !== owner[i]) region.boundary += 'M'+x+' '+y+'h1';
        if (owner[i + w] !== owner[i]) region.boundary += 'M'+x+' '+(y+1)+'h1';
      }
    }
    return { owner, footprints, px, w };
  }

  function placeFeatures(world) {
    // Route endpoints follow generated settlements when terrain moves a town.
    world.routes = A9.rules.geography.networks.map(network => {
      const nodes = {};
      for (const [id, point] of Object.entries(network.nodes)) {
        const town = world.features.settlements.find(t => t.id === id);
        const at = town ? [town.x, town.y] : point;
        if (at?.length === 2 && at.every(Number.isFinite)) nodes[id] = at;
      }
      const edges = network.edges.filter(([a, b]) => nodes[a] && nodes[b] &&
        (nodes[a][0] !== nodes[b][0] || nodes[a][1] !== nodes[b][1]));
      return { ...network, nodes, edges };
    });
    world.sites = (A9.rules.geography?.features || []).map(feature => {
      const host = world.features.settlements.find(t => t.id === feature.host);
      if (feature.kind === "embedded") return {...feature, at: host ? [host.x,host.y] : feature.at};
      const {F,w,px} = world.surface.grid;
      const [dx,dy] = feature.bearing;
      const label = A9.anchors.inRealm('surface').flatMap(def => def.labels || [])
        .find(l => l.entity === feature.host && l.at.type === 'open-water');
      const water = label && A9.gen.openWaterLabel(world.surface, label.at);
      const [x,y] = water ? [water.x,water.y] : feature.at;
      let at = feature.at, best = Infinity;
      for (let i=0; i<F.length; i++) {
        if (F[i] >= -6) continue;
        const cx = (i%w+.5)*px, cy = (Math.floor(i/w)+.5)*px;
        const distance = (cx-x-28*dx)**2 + (cy-y-28*dy)**2;
        if (distance < best) {
          best = distance;
          at = [cx,cy];
        }
      }
      return {...feature,at};
    });
  }

  A9.geography = { allocate, boundaries, placeFeatures };
})((window.A9 = window.A9 || {}));
