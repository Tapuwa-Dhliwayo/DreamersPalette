import { Link, NavLink } from "react-router-dom";
import { useAuth } from "@/hooks/useAuth";
import { can } from "@/services/authService";
import { DASHBOARD_ROUTES, PUBLIC_ROUTES } from "@/app/routes";
import { SITES } from "@/app/sites";

export default function ReaderNavigation() {
    const { user } = useAuth();
    const dashboard = user && can(user, "dashboard.access");
    return (
        <header>
            <Link to={PUBLIC_ROUTES.HOME}>Dreamer’s Palette</Link>
            <nav aria-label="Primary">
                <NavLink to={PUBLIC_ROUTES.HOME}>Home</NavLink>
                <NavLink to={PUBLIC_ROUTES.COLLECTIONS}>Collections</NavLink>
                <NavLink to={PUBLIC_ROUTES.BOOKS}>Novels</NavLink>
                <details onKeyDown={event => {
                    if (event.key === "Escape") event.currentTarget.open = false;
                }}>
                    <summary aria-label="More links">•••</summary>
                    <div onClick={event => { event.currentTarget.parentElement.open = false; }}>
                        <a href={SITES.blog}>Journal</a>
                        <a href={SITES.concepts}>Concepts</a>
                        {user ? (
                            <Link to={dashboard ? DASHBOARD_ROUTES.ROOT : DASHBOARD_ROUTES.SECURITY}>
                                {dashboard ? "Dashboard" : "Account"}
                            </Link>
                        ) : <Link to={PUBLIC_ROUTES.LOGIN}>Author login</Link>}
                    </div>
                </details>
            </nav>
        </header>
    );
}
