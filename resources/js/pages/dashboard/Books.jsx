import { useAuth } from "@/hooks/useAuth"
import { can } from "@/services/authService"
import { formatDate } from "@/utils/formatDate"
import { sendToStudioWhenAllManaged } from "@/utils/studioManaged"
import { useEffect, useState } from "react"
import { useNavigate } from "react-router-dom"
import PublishingEmptyState from "@/components/dashboard/PublishingEmptyState"
import Button from "@/components/ui/Button"
import Pagination from "@/components/ui/Pagination"
import ConfirmDialog from "@/components/ui/ConfirmDialog"
import StatusMessage from "@/components/ui/StatusMessage"
import DashboardSkeleton from "@/components/dashboard/DashboardSkeleton"
import { ContentList, ContentListRow, ContentListToolbar } from "@/components/dashboard/ContentList"
import { ListPanel, ListPanelBody, ListPanelFooter, ListPanelHeader } from "@/components/dashboard/ListPanel"
import { useContentListControls } from "@/hooks/useContentListControls"
import { getMyBooks, archiveBook, toggleBookPublish } from "@/services/bookService"
import { DASHBOARD_ROUTES } from "@/app/routes"

const PAGE_SIZE = 10

export default function Books() {
    const navigate = useNavigate()
    const { user } = useAuth()
    const canCreate = can(user, "books.create")
    const canPublish = can(user, "books.publish")
    const canArchive = can(user, "books.archive")
    const [books, setBooks] = useState([])
    const [loading, setLoading] = useState(true)
    const [pending, setPending] = useState(false)
    const [error, setError] = useState("")
    const [status, setStatus] = useState("")
    const [archiveTargets, setArchiveTargets] = useState([])
    const [publishTargets, setPublishTargets] = useState([])
    const list = useContentListControls(books, PAGE_SIZE)

    useEffect(() => {
        loadBooks()
    }, [])

    async function loadBooks() {
        try {
            setLoading(true)
            setError("")
            const bookData = await getMyBooks()
            if (sendToStudioWhenAllManaged(bookData)) return
            setBooks(bookData)
        } catch (err) {
            setError(err.message || "Books could not be loaded.")
        } finally {
            setLoading(false)
        }
    }

    async function handleArchive() {
        try {
            setPending(true)
            await Promise.all(archiveTargets.map((item) => archiveBook(item.id)))
            setStatus(`${archiveTargets.length} ${archiveTargets.length === 1 ? "book was" : "books were"} moved to Trash.`)
            setArchiveTargets([])
            list.setSelectedIds([])
            await loadBooks()
        } catch (err) {
            setError(err.message || "The selected books could not be archived.")
        } finally {
            setPending(false)
        }
    }

    async function handlePublish() {
        try {
            setPending(true)
            await Promise.all(publishTargets.map((item) => toggleBookPublish(item.id, !item.is_published)))
            setStatus(`${publishTargets.length} ${publishTargets.length === 1 ? "book was" : "books were"} updated.`)
            setPublishTargets([])
            list.setSelectedIds([])
            await loadBooks()
        } catch (err) {
            setError(err.message || "Publication state could not be changed.")
        } finally {
            setPending(false)
        }
    }

    const selectedItems = books.filter((item) => list.selectedIds.includes(item.id))

    return (
        <ListPanel>
            <ListPanelHeader>
                <header className="flex items-center justify-between gap-4">
                    <div>
                        <h2 className="text-2xl font-semibold tracking-tight">Books</h2>
                        <p className="mt-1 text-sm text-neutral-600">Manage long-form work and cover imagery.</p>
                    </div>
                    {canCreate && <Button onClick={() => navigate(DASHBOARD_ROUTES.BOOK_NEW)}>New book</Button>}
                </header>

                <ContentListToolbar
                    search={list.search}
                    onSearchChange={list.setSearch}
                    sort={list.sort}
                    onSortChange={list.setSort}
                    selectedCount={list.selectedIds.length}
                    pending={pending}
                    onBulkPublish={canPublish ? () => setPublishTargets(selectedItems.filter((item) => item.capabilities?.publish && !item.is_published)) : undefined}
                    onBulkUnpublish={canPublish ? () => setPublishTargets(selectedItems.filter((item) => item.capabilities?.publish && item.is_published)) : undefined}
                    onBulkArchive={canArchive ? () => setArchiveTargets(selectedItems.filter((item) => item.capabilities?.archive)) : undefined}
                />

                <StatusMessage tone="error" action={error ? <Button size="sm" variant="ghost" onClick={loadBooks}>Try again</Button> : null}>{error}</StatusMessage>
                <StatusMessage tone="success">{status}</StatusMessage>
            </ListPanelHeader>

            <ListPanelBody scrollKey={`${list.page}|${list.search}|${list.sort}`}>
                {loading && <DashboardSkeleton />}

                {!loading && list.filteredItems.length === 0 && (
                    <PublishingEmptyState>
                        <h3 className="text-lg font-medium">No books found</h3>
                        <p className="mt-2 text-sm text-neutral-600">Adjust the search or begin a new book.</p>
                        {canCreate && <Button className="mt-5" onClick={() => navigate(DASHBOARD_ROUTES.BOOK_NEW)}>Create book</Button>}
                    </PublishingEmptyState>
                )}

                {!loading && list.filteredItems.length > 0 && (
                    <ContentList selectable={canPublish || canArchive} noun="book" total={list.filteredItems.length} items={list.visibleItems} selectedIds={list.selectedIds} onToggleAll={list.toggleAll}>
                        {list.visibleItems.map((book) => (
                            <ContentListRow
                                key={book.id}
                                item={book}
                                selected={list.selectedIds.includes(book.id)}
                                onToggle={list.toggleItem}
                                title={book.title}
                                description={book.synopsis}
                                metadata={`Updated ${formatDate(book.updated_at || book.created_at)}`}
                                onEdit={() => navigate(DASHBOARD_ROUTES.BOOK_EDIT(book.id))}
                                onArchive={() => setArchiveTargets([book])}
                                onPublish={() => setPublishTargets([book])}
                                pending={pending}
                            >
                                {book.is_studio_managed && <a className="publishing-managed-link" href={book.studio_manuscript_id && !book.studio_manuscript_archived ? `/studio/manuscripts/${book.studio_manuscript_id}` : "/studio"}>{book.studio_manuscript_archived ? "Restore book" : "Open book"} <span aria-hidden="true">↗</span></a>}
                            </ContentListRow>
                        ))}
                    </ContentList>
                )}
            </ListPanelBody>

            <ListPanelFooter>
                <Pagination page={list.page} pageSize={PAGE_SIZE} totalCount={list.filteredItems.length} onPageChange={list.setPage} alwaysShow showRange />
            </ListPanelFooter>

            <ConfirmDialog
                open={archiveTargets.length > 0}
                title={`Move ${archiveTargets.length === 1 ? "book" : `${archiveTargets.length} books`} to Trash?`}
                description="Selected books will be unpublished and can be restored from Trash."
                confirmLabel="Move to Trash"
                busy={pending}
                onClose={() => setArchiveTargets([])}
                onConfirm={handleArchive}
            />
            <ConfirmDialog
                open={publishTargets.length > 0}
                title={publishTargets[0]?.is_published ? "Unpublish book?" : `Publish ${publishTargets.length === 1 ? "book" : `${publishTargets.length} books`}?`}
                description="This changes what readers can see immediately."
                confirmLabel={publishTargets[0]?.is_published ? "Unpublish" : "Publish"}
                variant="primary"
                busy={pending}
                onClose={() => setPublishTargets([])}
                onConfirm={handlePublish}
            />
        </ListPanel>
    )
}
