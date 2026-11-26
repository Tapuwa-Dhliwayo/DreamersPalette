import { NavLink } from "react-router-dom"
import { useAuth } from "@/hooks/useAuth"
import { can } from "@/services/authService"
import { DASHBOARD_ROUTES } from "@/app/routes"

const tabs = [
    { label: "Poems", to: DASHBOARD_ROUTES.POEMS, permission: "poems.view" },
    { label: "Collections", to: DASHBOARD_ROUTES.COLLECTIONS, permission: "collections.view" },
]

// Page actions (New poem, Trash) sit on the tab row, right-aligned, so the list title is not repeated under the tabs.
export default function PoetryTabs({ children }) {
    const { user } = useAuth()
    const visible = tabs.filter((tab) => can(user, tab.permission))
    if (visible.length < 2 && !children) return null

    return (
        <div className="flex items-end justify-between gap-4 border-b border-neutral-200">
        <nav aria-label="Poems and collections" className="flex gap-6">
            {visible.map((tab) => (
                <NavLink
                    key={tab.to}
                    to={tab.to}
                    end
                    className={({ isActive }) => `-mb-px border-b-2 py-2 text-sm ${isActive ? "border-neutral-900 font-semibold text-neutral-950" : "border-transparent text-neutral-600 hover:text-neutral-900"}`}
                >
                    {tab.label}
                </NavLink>
            ))}
        </nav>
        {children && <div className="flex items-center gap-2 pb-2">{children}</div>}
        </div>
    )
}
