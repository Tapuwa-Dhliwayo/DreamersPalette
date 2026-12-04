/* worldRules — what the atlas treats as canon for the open world, installed from its
 * definition (its rules.json). Every entity carries:
 *   status: 'canon'        — stated by the world's rules (identity/behaviour)
 *           'proposed'     — generated or placed by the atlas, editable
 *           'illustrative' — a symbolic stand-in for something canon leaves unfixed
 *   rules:  section references into the world's rules document
 * Nothing should be added to a rules file without a citation or a proposed/illustrative flag. */
(function (A9) {
  "use strict";

  const R = {};
  // Replaces the canon with a world's rules (SOURCE, CANONICAL_SEED, aliases, realms,
  // entities, celestial), as a private copy so the definition itself is never changed.
  R.install = function (rules) {
    Object.keys(R).forEach((key) => {
      if (typeof R[key] !== "function") {
        delete R[key];
      }
    });
    Object.assign(R, JSON.parse(JSON.stringify(rules || {})));
    R.aliases = R.aliases || {};
    R.realms = R.realms || {};
    R.entities = R.entities || {};
  };
  // Part B naming: show the newer name, accept the old spelling on import.
  R.resolveId = (id) => R.aliases[id] || id;

  // Everyday language for how many moons are in a realm: the world's rules give the phrases
  // ({words} stands for the count in words) and the count from which the sky reads as crowded.
  const WORDS = ["", "one", "two", "three", "four", "five", "six", "seven", "eight", "nine", "ten", "eleven", "twelve"];
  R.skyPhrase = function (n) {
    const phrases = (R.celestial && R.celestial.phrases) || {};
    const total = A9.world.calendar.moons;
    if (n === 0) {
      return phrases.none || "no moons in";
    }
    if (n === total && phrases.all) {
      return phrases.all;
    }
    if (n === 1 && phrases.one) {
      return phrases.one;
    }
    const words = WORDS[n] || String(n);
    const crowded = phrases.crowdedFrom && n >= phrases.crowdedFrom;
    return (crowded ? phrases.crowded : phrases.some || "{words} moons in").replace("{words}", words);
  };
  R.install({});
  A9.rules = R;
})((window.A9 = window.A9 || {}));
