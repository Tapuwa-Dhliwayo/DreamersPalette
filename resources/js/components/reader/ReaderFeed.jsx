import { useReaderFeed } from "@/hooks/useReaderFeed";

export default function ReaderFeed({ load, children }) {
    const { entries, loading, error, reload } = useReaderFeed(load);
    if (loading) return <p role="status">Loading…</p>;
    if (error?.status === 404 || (!error && !entries)) {
        return <p role="status">This work is unavailable or has not been published.</p>;
    }
    if (error) {
        return <div role="alert">This page couldn’t load. <button className="underline" onClick={reload}>Try again</button></div>;
    }
    return children(entries);
}
