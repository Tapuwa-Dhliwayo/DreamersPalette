import { NavLink, useLocation, useNavigate } from "react-router-dom"
import { useAuth } from "@/hooks/useAuth"
import { can } from "@/services/authService"
import Button from "@/components/ui/Button"
import { DASHBOARD_ROUTES } from "@/app/routes"

const tabs = [
    { label: "Poems", to: DASHBOARD_ROUTES.POEMS, permission: "poems.view" },
    { label: "Collections", to: DASHBOARD_ROUTES.COLLECTIONS, permission: "collections.view" },
]

// Page actions (Archived, New poem) sit on the tab row, right-aligned, so the list title is not repeated under the tabs.
export default function PoetryTabs({ children }) {
    const { user } = useAuth()
    const navigate = useNavigate()
    const { pathname } = useLocation()
    const visible = tabs.filter((tab) => can(user, tab.permission))

    const activeTab = visible.find((tab) => pathname.startsWith(tab.to))

    return (
        <>
        <h1 className="sr-only">{activeTab?.label ?? "Poems"}</h1>
        <div className="flex flex-wrap items-end justify-between gap-x-4 border-b border-neutral-200">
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
        <div className="ml-auto flex shrink-0 items-center gap-2 pb-2">
            <Button size="sm" variant="ghost" onClick={() => navigate(DASHBOARD_ROUTES.TRASH)}>Archived</Button>
            {children}
        </div>
        </div>
        </>
    )
}
