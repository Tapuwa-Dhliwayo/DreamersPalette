import { Navigate } from "react-router-dom";
import { useAuth } from "@/hooks/useAuth";
import DashboardSkeleton from "@/components/dashboard/DashboardSkeleton";
import { can } from "@/services/authService";

export default function ProtectedRoute({
    children,
    permission = "dashboard.access",
}) {
    const { user, loading, error } = useAuth();

    if (loading)
        return (
            <div role="status" aria-busy="true">
                <DashboardSkeleton />
            </div>
        );
    if (error)
        return (
            <p role="alert" className="p-6 text-sm">
                {error}
            </p>
        );
    if (!user) return <Navigate to="/login" replace />;
    if (!user.email_verified) return <Navigate to="/verify-email" replace />;
    if (!can(user, permission))
        return (
            <p role="alert" className="p-6 text-sm">
                You do not have permission to open this page.
            </p>
        );

    return children;
}
