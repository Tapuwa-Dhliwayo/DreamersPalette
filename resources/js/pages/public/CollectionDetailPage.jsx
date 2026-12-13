import { useLocation } from "react-router-dom";
import VolumeGallery from "@/components/reader/VolumeGallery";
import {
    getCollectionBySlug, getCollectionBySlugPreview,
    getPreviewPoemsByCollection, getPublishedPoemsByCollectionPaginated,
} from "@/services/contentService";

export default function CollectionDetailPage() {
    const preview = useLocation().pathname.startsWith("/preview/");
    return (
        <VolumeGallery
            preview={preview}
            getVolume={preview ? getCollectionBySlugPreview : getCollectionBySlug}
            getItems={preview ? getPreviewPoemsByCollection : getPublishedPoemsByCollectionPaginated}
        />
    );
}
