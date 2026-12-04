const LIT_PATHS = {
  full: "M0 -9 A9 9 0 1 1 0 9 A9 9 0 1 1 0 -9",
  half: "M0 -9 A9 9 0 0 1 0 9 Z",
  crescent: "M0 -9 A9 9 0 0 1 0 9 A5 9 0 0 0 0 -9",
  dark: "",
};

export default function MoonDisc({ illumination }) {
  const lit = LIT_PATHS[illumination];

  return (
    <svg viewBox="-11 -11 22 22" width="22" height="22" aria-hidden="true">
      <circle r="9" className="md-dark" />
      {lit && <path d={lit} className="md-lit" />}
    </svg>
  );
}
