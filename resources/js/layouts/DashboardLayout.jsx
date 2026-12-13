import { Suspense } from "react"
import { Outlet } from "react-router-dom"
import TopBar from "@/components/dashboard/TopBar"
import DashboardSkeleton from "@/components/dashboard/DashboardSkeleton"
import ProtectedRoute from "@/app/ProtectedRoute"

import "../../css/dashboard-motion.css"

export default function DashboardLayout() {

    return (
        <div className="publishing-app app-frame" style={{ "--app-atmosphere": "url('/assets/global_atmosphere.webp')" }}>
            <a href="#publishing-content" className="publishing-skip">Skip to content</a>
            <div className="app-shell">
                <TopBar />
                <main id="publishing-content" tabIndex={-1} className="publishing-main flex min-h-0 flex-1 flex-col overflow-hidden">
                    <ProtectedRoute>
                        <Suspense fallback={<div className="publishing-card publishing-card-wide"><DashboardSkeleton /></div>}>
                            <Outlet />
                        </Suspense>
                    </ProtectedRoute>
                </main>
            </div>
        </div>
    )
}
