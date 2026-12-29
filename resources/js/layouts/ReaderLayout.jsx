import { useLayoutEffect } from "react";
import { Outlet, useLocation } from "react-router-dom";
import ReaderNavigation from "@/components/reader/ReaderNavigation";
import { PUBLIC_ROUTES } from "@/app/routes";
import "@/lighthouse.css";

export default function ReaderLayout() {
    const { pathname } = useLocation();
    useLayoutEffect(() => {
        window.scrollTo({ top: 0, behavior: "instant" });
    }, [pathname]);

    if ([PUBLIC_ROUTES.LOGIN, "/verify-email"].includes(pathname)) {
        return <main className="reader-access px-4"><Outlet /></main>;
    }

    return (
        <div className="lighthouse">
            <a href="#reading" className="gallery-skip-link">Skip to content</a>
            <ReaderNavigation />
            <main id="reading" tabIndex={-1}>
                <Outlet key={pathname} />
                <footer>Powered by <a href="https://alatedigital.com/">Alate Digital Systems</a></footer>
            </main>
        </div>
    );
}
