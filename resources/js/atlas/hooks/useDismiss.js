import { useEffect } from "react";

// Calls onDismiss on Escape or a pointer press outside the element, while active.
export function useDismiss(ref, isActive, onDismiss) {
  useEffect(() => {
    if (!isActive) {
      return;
    }
    const onPointerDown = (event) => {
      if (ref.current && !ref.current.contains(event.target)) {
        onDismiss();
      }
    };
    const onKeyDown = (event) => {
      if (event.key === "Escape") {
        onDismiss();
      }
    };
    document.addEventListener("pointerdown", onPointerDown);
    document.addEventListener("keydown", onKeyDown);
    return () => {
      document.removeEventListener("pointerdown", onPointerDown);
      document.removeEventListener("keydown", onKeyDown);
    };
  }, [ref, isActive, onDismiss]);
}
