import VolumeDescription from "./VolumeDescription";
import { useCallback, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { PUBLIC_ROUTES } from "@/app/routes";
import Pagination from "@/components/ui/Pagination";
import OptimizedCollectionImage from "@/components/ui/OptimizedCollectionImage";
import ReaderFeed from "./ReaderFeed";

const pageSize = 100;

export default function VolumeGallery({ getVolume, getItems, novel = false, preview = false }) {
    const { slug } = useParams();
    const [page, setPage] = useState(1);
    const load = useCallback(() => Promise.all([
        getVolume(slug), getItems(slug, page, pageSize),
    ]).then(([volume, items]) => volume && { volume, ...items }), [getVolume, getItems, slug, page]);
    const route = item => novel ? PUBLIC_ROUTES.CHAPTER(slug, item.chapter_number) : PUBLIC_ROUTES.POEM(item.slug);
    const unit = novel ? "chapter" : "poem";

    return (
        <ReaderFeed key={page} load={load}>
            {({ volume, data, count }) => (
                <section className="living">
                    <OptimizedCollectionImage src={volume.theme_background_url || volume.cover_image_url || "/assets/global_atmosphere.webp"} className="vista" alt="" priority />
                    <div className="controls">
                        <Link className="enter" to={novel ? PUBLIC_ROUTES.BOOKS : PUBLIC_ROUTES.COLLECTIONS}>← Back to shelf</Link>
                        <small>{preview ? "Collection preview" : novel ? "Novel" : "Poetry collection"}</small>
                    </div>
                    <div className="spread">
                        <article>
                            <h1>{volume.title}</h1>
                            <p><VolumeDescription>{novel ? volume.synopsis : volume.description}</VolumeDescription></p>
                            {page === 1 && data.length > 0 && (
                                <Link className="enter" to={route(data[0])}>{novel ? "Start reading" : "Read first poem"} →</Link>
                            )}
                        </article>
                        <div className="poems">
                            <small>{count} {unit}{count === 1 ? "" : "s"}</small>
                            {data.map(item => (
                                <Link key={route(item)} to={route(item)}>
                                    {item.title}{item.is_preview && <small>Preview</small>}
                                </Link>
                            ))}
                            <Pagination page={page} pageSize={pageSize} totalCount={count} onPageChange={setPage} />
                        </div>
                    </div>
                </section>
            )}
        </ReaderFeed>
    );
}
