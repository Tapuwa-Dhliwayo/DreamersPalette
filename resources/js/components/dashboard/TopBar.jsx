import { useEffect, useRef, useState } from "react"
import { Link, useLocation, useNavigate } from "react-router-dom"
import AssistantActivity from "@/components/dashboard/AssistantActivity"
import { signOut } from "@/services/authService"
import { useAuth } from "@/hooks/useAuth"
import { PUBLIC_ROUTES } from "@/app/routes"

// Archived work is reached from the Poems tabs, so it keeps Poems highlighted.
const POETRY_PREFIXES = ["/dashboard/poems", "/dashboard/collections", "/dashboard/trash"]
const BOOK_PREFIXES = ["/dashboard/books", "/dashboard/chapters"]

function isActive(item, pathname) {
    switch (item.key) {
        case "home": return pathname === "/dashboard"
        case "poems": return POETRY_PREFIXES.some((prefix) => pathname.startsWith(prefix))
        case "books": return BOOK_PREFIXES.some((prefix) => pathname.startsWith(prefix))
        default: return false
    }
}

function Popover({ label, buttonClassName, buttonContent, children }) {
    const [open, setOpen] = useState(false)
    const container = useRef(null)

    useEffect(() => {
        if (!open) return
        const close = (event) => { if (!container.current?.contains(event.target)) setOpen(false) }
        document.addEventListener("pointerdown", close)
        return () => document.removeEventListener("pointerdown", close)
    }, [open])

    return (
        <div ref={container} className="relative" onKeyDown={(event) => { if (event.key === "Escape") setOpen(false) }}>
            <button type="button" className={buttonClassName} aria-label={label} aria-expanded={open} aria-haspopup="menu" onClick={() => setOpen(!open)}>{buttonContent}</button>
            {open && <div className="app-popover" role="menu">{children(() => setOpen(false))}</div>}
        </div>
    )
}

function MenuLink({ item, onNavigate, current }) {
    const internal = item.href.startsWith("/dashboard")
    return internal
        ? <Link role="menuitem" to={item.href} onClick={onNavigate} aria-current={current ? "page" : undefined}>{item.label}</Link>
        : <a role="menuitem" href={item.href} onClick={onNavigate}>{item.label}</a>
}

function AccountItems({ items, onNavigate, onSignOut }) {
    return items.map((item) => (
        <div key={item.key}>
            {item.divider && <hr />}
            {item.action === "sign-out"
                ? <button type="button" role="menuitem" onClick={onSignOut}>{item.label}</button>
                : <MenuLink item={item} onNavigate={onNavigate} />}
        </div>
    ))
}

export default function TopBar() {
    const { user } = useAuth()
    const { pathname } = useLocation()
    const navigate = useNavigate()
    const [error, setError] = useState("")
    const items = user?.navigation?.items ?? []
    const account = user?.navigation?.account ?? []
    const displayName = user?.profile?.display_name || user?.email || "Account"

    async function handleSignOut() {
        try {
            await signOut()
            navigate(PUBLIC_ROUTES.LOGIN, { replace: true })
        } catch (failure) {
            setError(failure.message || "Sign out failed. Try again.")
        }
    }

    return (
        <header className="app-header">
            <Link to="/dashboard" className="app-brand">Dreamer’s Palette</Link>
            <nav className="app-nav" aria-label="Application">
                {items.map((item) => item.href.startsWith("/dashboard")
                    ? <Link key={item.key} to={item.href} aria-current={isActive(item, pathname) ? "page" : undefined}>{item.label}</Link>
                    : <a key={item.key} href={item.href}>{item.label}</a>)}
            </nav>
            <div className="app-menu">
                <Popover label="Menu" buttonClassName="app-menu-button" buttonContent={<svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round"><path d="M4 7h16M4 12h16M4 17h16" /></svg>}>
                    {(close) => (
                        <>
                            {items.map((item) => <MenuLink key={item.key} item={item} onNavigate={close} current={isActive(item, pathname)} />)}
                            <hr />
                            <AccountItems items={account} onNavigate={close} onSignOut={handleSignOut} />
                        </>
                    )}
                </Popover>
            </div>
            <div className="app-header-tools">
                {user?.navigation?.search_world_url && (
                    <a href={user.navigation.search_world_url} className="app-icon-link" aria-label="Search your world" title="Search your world">
                        <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round"><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
                    </a>
                )}
                <AssistantActivity />
            </div>
            <div className="app-user-menu">
                <Popover label="Account menu" buttonClassName="app-user" buttonContent={<>{displayName}<svg aria-hidden="true" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="m6 9 6 6 6-6" /></svg></>}>
                    {(close) => <AccountItems items={account} onNavigate={close} onSignOut={handleSignOut} />}
                </Popover>
            </div>
            {error && <p role="alert" className="sr-only">{error}</p>}
        </header>
    )
}
