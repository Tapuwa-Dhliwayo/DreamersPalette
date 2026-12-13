import { useFocus } from "@/hooks/useFocus";

export default function FocusButton() {
    const [focused, toggle] = useFocus();
    return (
        <button type="button" aria-pressed={focused} onClick={toggle}
            title={focused ? "Leave Focus" : "Reduce motion and distractions"}
            className="dp-focus inline-flex min-h-10 shrink-0 cursor-pointer items-center justify-center gap-1.5 px-2 text-sm">
            <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round">
                <path d="M3 9V4h5m8 0h5v5m0 6v5h-5m-8 0H3v-5"/>
                <circle cx="12" cy="12" r="3" fill={focused ? "currentColor" : "none"}/>
            </svg>
            <span>{focused ? "Exit focus" : "Focus"}</span>
        </button>
    );
}
