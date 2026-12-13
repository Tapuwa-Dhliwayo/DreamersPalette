import { useEffect, useState } from "react";

export function useFocus() {
    const key = "dp-author-focus";
    const [focused, setFocused] = useState(() => {
        try {
            return localStorage.getItem(key) === "1";
        } catch {
            return false;
        }
    });

    useEffect(() => {
        function sync(event) {
            if (event.key === key) setFocused(event.newValue === "1");
        }
        window.addEventListener("storage", sync);
        return () => window.removeEventListener("storage", sync);
    }, [key]);

    function toggle() {
        setFocused(!focused);
        try {
            localStorage.setItem(key, focused ? "0" : "1");
        } catch {
            // Private browsing can restrict storage. Keep the current session usable.
        }
    }

    return [focused, toggle];
}
