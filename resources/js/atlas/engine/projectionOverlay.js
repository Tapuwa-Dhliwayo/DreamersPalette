// These annotations share the chart transform. The sky is projected only
// within the current space and can never affect hit testing or land masks.
export function drawProjectionOverlay(ctx, A9, world, view, layers) {
  const current = A9.realms.get(view.realm);
  if (!current?.space) return;
  const zoom = A9.render.zoomRel();
  const unit = 1 / view.s;
  const y = value => A9.render.mapY(view.realm, value);
  const sky = layers.projection && current.layer === "Surface"
    && A9.realms.list().find(other => other.space === current.space && other.layer === "Sky");
  ctx.save();
  ctx.lineWidth = 1.3 * unit;
  function ring(x, cy, radius, colour) {
    ctx.strokeStyle = colour;
    ctx.beginPath();
    ctx.arc(x, y(cy), radius, 0, 2 * Math.PI);
    ctx.stroke();
  }
  if (layers.passages) {
    ctx.setLineDash([5 * unit, 4 * unit]);
    for (const route of world.passages || []) {
      if (route.realm !== view.realm || !route.line) continue;
      ctx.strokeStyle = "#fae1a7d0";
      ctx.beginPath();
      let last;
      for (const [x, cy] of route.line) {
        const row = y(cy);
        if (last == null || (current.wrap === "y" && Math.abs(last - row) > A9.H / 2)) ctx.moveTo(x, row);
        else ctx.lineTo(x, row);
        last = row;
      }
      ctx.stroke();
      ctx.setLineDash([]);
      for (const [x, cy] of route.air ? route.line : [route.line[0], route.line.at(-1)]) ring(x, cy, 3 * unit, "#ffe4ac");
      ctx.setLineDash([5 * unit, 4 * unit]);
    }
  }
  if (sky && current.landings) {
    ctx.setLineDash([3 * unit, 3 * unit]);
    for (const { key, at } of current.landings) {
      const site = world.placements?.[key] || at;
      ring(site.x, site.y, 13 * unit, "#fae1a7");
      ring(site.x, site.y, 7 * unit, "#fae1a7");
    }
  }
  if (layers.positions) {
    const orbits = new Set();
    ctx.setLineDash([4 * unit, 5 * unit]);
    for (const island of world.islands) {
      if (island.realm !== view.realm && island.realm !== sky?.id) continue;
      const orbit = island.orbit;
      if (orbit) {
        const { cx, cy, rx, ry } = orbit;
        const key = [cx, cy, rx, ry].join("/");
        if (orbits.has(key)) continue;
        orbits.add(key);
        ctx.strokeStyle = "#e4eaff88";
        ctx.beginPath();
        ctx.ellipse(cx, y(cy), rx, ry, 0, 0, Math.PI * 2);
        ctx.stroke();
        ctx.save();
        ctx.strokeStyle = "#e4eaff";
        ctx.setLineDash([]);
        const reversed = orbit.reverses && (A9.sim.time * A9.sim.PACE.floatPerTick) % 2 >= 1;
        for (let i = 0; i < 6; i++) {
          const theta = (i + 0.5) * Math.PI / 3;
          ctx.save();
          ctx.translate(cx + rx * Math.cos(theta), y(cy + ry * Math.sin(theta)));
          ctx.rotate(Math.atan2(ry * Math.cos(theta), -rx * Math.sin(theta)) + (reversed ? Math.PI : 0));
          ctx.beginPath();
          ctx.moveTo(-5 * unit, -3 * unit);
          ctx.lineTo(0, 0);
          ctx.lineTo(-5 * unit, 3 * unit);
          ctx.stroke();
          ctx.restore();
        }
        ctx.restore();
      }
      if (island.behaviour === "alternate") {
        for (const pos of island.positions || []) ring(pos.x, pos.y, island.L.size * 1.28, "#ffc7a1");
      }
      if (zoom > 1.8 && island.behaviour === "drift" && island.drift.A > 0) {
        ring(island.home.x, island.home.y, island.L.size + island.drift.A, "#b7ecf091");
      }
    }
  }
  if (layers.evidence) {
    ctx.setLineDash([]);
    const settlements = new Map(world.features.settlements.map(s => [s.entity, s]));
    for (const [id, entity] of Object.entries(A9.rules.entities)) {
      if (entity.realm !== view.realm || !entity.position) continue;
      const manual = world.placements?.[id];
      const point = settlements.get(id) || manual || entity.position;
      ring(point.x, point.y, 8 * unit, manual ? "#ffcc76" : entity.position.stated ? "#85f4dc" : "#d5bfef");
    }
  }
  ctx.restore();
}
