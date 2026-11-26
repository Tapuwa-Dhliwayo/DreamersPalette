import { useEffect, useRef, useState } from "react"

export default function RowMenu({ label, children }) {
    const [open, setOpen] = useState(false)
    const rootRef = useRef(null)

    useEffect(() => {
        if (!open) return undefined
        function handlePointer(event) {
            if (!rootRef.current?.contains(event.target)) setOpen(false)
        }
        function handleKey(event) {
            if (event.key === "Escape") setOpen(false)
        }
        document.addEventListener("pointerdown", handlePointer)
        document.addEventListener("keydown", handleKey)
        return () => {
            document.removeEventListener("pointerdown", handlePointer)
            document.removeEventListener("keydown", handleKey)
        }
    }, [open])

    return (
        <div ref={rootRef} className="relative z-10">
            <button
                type="button"
                className="row-menu-trigger"
                aria-label={label}
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((current) => !current)}
            >
                <span aria-hidden="true">⋯</span>
            </button>
            {open && (
                <div role="menu" className="row-menu" onClick={() => setOpen(false)}>
                    {children}
                </div>
            )}
        </div>
    )
}

export function RowMenuItem({ danger = false, ...props }) {
    return <button type="button" role="menuitem" className={danger ? "row-menu-item row-menu-item-danger" : "row-menu-item"} {...props} />
}
