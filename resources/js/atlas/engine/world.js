/* world — the open world. A definition (see src/worlds/) says what kind of world it is,
 * which views, features, calendar, events and layers it has, and carries its rules and
 * anchors. Opening one installs its canon for every other engine module. */
(function (A9) {
  "use strict";

  A9.world = null;
  // world kinds register themselves here (kind.multiRealm.js, kind.planet.js, …)
  A9.kinds = {};
  A9.kind = () => A9.kinds[A9.world.kind];
  A9.openWorld = function (definition) {
    A9.world = A9.format.expand(definition);
    A9.rules.install(definition?.rules);
    A9.anchors.install(definition?.anchors);
  };
  A9.worldHas = function (feature, view) {
    const config = A9.world && A9.world.features && A9.world.features[feature];
    if (!config) {
      return false;
    }
    return config === true || !view || !config.views || config.views.includes(view);
  };
})((window.A9 = window.A9 || {}));
