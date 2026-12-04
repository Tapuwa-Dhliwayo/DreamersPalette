/* canonicalAnchors — the stable scaffold every regeneration must respect, installed from
 * the open world's definition (anchors.json). It lists the world's landmasses with their
 * realm, role, placement and generation rules, plus its gates, Nexus zones, routes and
 * default sky.
 *
 * LOCKED (canon): which landmasses exist, their realm and role, the checks the world
 * makes about them. PROPOSED (editable defaults): the coordinates. Regeneration never
 * moves them; only an explicit edit (state.anchorsOverride) does. */
(function (A9) {
  "use strict";

  const W = A9.W,
    H = A9.H;
  const C = {};
  // Replaces the scaffold with a world's anchors, as a private copy.
  C.install = function (anchors) {
    Object.keys(C).forEach((key) => {
      if (typeof C[key] !== "function") {
        delete C[key];
      }
    });
    Object.assign(C, JSON.parse(JSON.stringify(anchors || {})));
    C.W = W;
    C.H = H;
    C.landmasses = C.landmasses || [];
  };
  C.landmass = (id) => C.landmasses.find((landmass) => landmass.id === id) || null;
  C.inRealm = (realm) => C.landmasses.filter((landmass) => landmass.realm === realm);
  // a landmass's anchor with the author's overrides applied
  C.get = function (state, id) {
    const base = C.landmass(id).anchor;
    const override = state && state.anchorsOverride && state.anchorsOverride[id];
    return override ? Object.assign({}, base, override) : base;
  };
  // circles [x, y, r] of a realm that scattered islands must stay out of
  C.reserved = function (realm) {
    const circles = [];
    C.inRealm(realm).forEach((group) => {
      (group.reserve || []).forEach((circle) => circles.push(circle));
      (group.members || []).forEach((member) =>
        (member.reserve || []).forEach((circle) => circles.push(circle)),
      );
    });
    return circles;
  };
  C.nexusZones = (realm) => (C.nexus || []).filter((zone) => zone.realm === realm);
  C.install({});
  A9.anchors = C;
})((window.A9 = window.A9 || {}));
