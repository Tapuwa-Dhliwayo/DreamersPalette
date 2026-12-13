import Bookshelf from "@/components/reader/Bookshelf";
import ReaderFeed from "@/components/reader/ReaderFeed";
import { getPublishedCollections } from "@/services/contentService";

export default function CollectionsPage() {
    return (
        <ReaderFeed load={getPublishedCollections}>
            {(collections) => <Bookshelf volumes={collections} />}
        </ReaderFeed>
    );
}
