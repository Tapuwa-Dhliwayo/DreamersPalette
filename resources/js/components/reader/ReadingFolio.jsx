import { Link } from "react-router-dom";
import ReactMarkdown from "react-markdown";

export default function ReadingFolio({
    heading,
    position,
    content,
    isPoem,
    parent,
    previous,
    next,
    shelf,
    tools,
    scenery,
    night = false,
    style,
    ...interaction
}) {
    return (
        <section className={isPoem ? "reading" : `reading room${night ? " night" : ""}`} style={style} {...interaction}>
            {scenery && <div className="scenery" aria-hidden="true">{scenery}</div>}
            <div className="crumb">
                <Link to={parent.to}>← {parent.title}</Link>
                <div className="tools">{tools}</div>
            </div>
            <article className="folio">
                {position && <small>{position}</small>}
                <h1 aria-live="polite" tabIndex={-1}>{heading}</h1>
                <div className="line" aria-hidden="true" />
                <div className={isPoem ? "prose verse" : "prose"}>
                    <ReactMarkdown
                        skipHtml
                        components={{
                            blockquote: ({ children }) => (
                                <blockquote className="my-6 border-l-2 border-current/30 pl-4 italic whitespace-pre-wrap">
                                    {children}
                                </blockquote>
                            ),
                            h2: ({ children }) => <h2 className="mt-8 mb-4">{children}</h2>,
                            h3: ({ children }) => <h3 className="mt-6 mb-3">{children}</h3>,
                            ul: ({ children }) => <ul className="my-6 list-disc ps-6">{children}</ul>,
                            ol: ({ children, start }) => <ol className="my-6 list-decimal ps-6" start={start}>{children}</ol>,
                        }}
                    >
                        {content}
                    </ReactMarkdown>
                </div>
            </article>
            <div className="turns" role="navigation" aria-label={isPoem ? "Poem navigation" : "Chapter navigation"}>
                <Link to={previous?.to ?? parent.to}>← {previous?.title ?? (isPoem ? "All poems" : "Chapters")}</Link>
                <Link to={next?.to ?? shelf}>{next?.title ?? "Back to shelf"} →</Link>
            </div>
            {isPoem && previous && <Link className="side left" to={previous.to} aria-label={`Previous poem: ${previous.title}`}>←</Link>}
            {isPoem && next && <Link className="side right" to={next.to} aria-label={`Next poem: ${next.title}`}>→</Link>}
        </section>
    );
}
