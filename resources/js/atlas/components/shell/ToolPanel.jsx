import { useEffect } from "react";
import { X } from "lucide-react";

// The panel a rail button opens beside the rail (a bottom sheet on small screens).
export default function ToolPanel({ id, title, onClose, children }) {
  useEffect(() => {
    const onKeyDown = (event) => {
      if (event.key === "Escape" && !event.target.matches("input, select, textarea")) {
        onClose();
      }
    };
    document.addEventListener("keydown", onKeyDown);
    return () => document.removeEventListener("keydown", onKeyDown);
  }, [onClose]);

  return (
    <section className="tool-panel map-ui" id={id + "Panel"} aria-label={title}>
      <header className="tool-panel-head">
        <h2>{title}</h2>
        <button className="icon-btn" aria-label={"Close " + title} onClick={onClose}>
          <X size={16} />
        </button>
      </header>
      <div className="tool-panel-body">{children}</div>
    </section>
  );
}
