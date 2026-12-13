import Bookshelf from "@/components/reader/Bookshelf";
import ReaderFeed from "@/components/reader/ReaderFeed";
import { getPublishedBooks } from "@/services/bookService";

export default function BooksPage() {
    return (
        <ReaderFeed load={getPublishedBooks}>
            {(books) => <Bookshelf volumes={books} novels />}
        </ReaderFeed>
    );
}
