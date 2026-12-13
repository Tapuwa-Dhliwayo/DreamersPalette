import VolumeGallery from "@/components/reader/VolumeGallery";
import { getBookBySlug, getPublishedChaptersByBookPaginated } from "@/services/bookService";

export default function BookDetailPage() {
    return <VolumeGallery novel getVolume={getBookBySlug} getItems={getPublishedChaptersByBookPaginated} />;
}
