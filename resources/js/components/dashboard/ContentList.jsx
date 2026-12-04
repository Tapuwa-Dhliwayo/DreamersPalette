import { useState } from "react"
import Input from "@/components/ui/Input"
import Select from "@/components/ui/Select"
import Button from "@/components/ui/Button"
import Badge from "@/components/ui/Badge"
import RowMenu, { RowMenuItem } from "@/components/dashboard/RowMenu"

export function ContentListToolbar({
    search,
    onSearchChange,
    sort,
    onSortChange,
    selectedCount,
    onBulkPublish,
    onBulkUnpublish,
    onBulkArchive,
    pending = false,
    children
}) {
    // On phones the filters stay folded away so the search and the list come first.
    const [filtersOpen, setFiltersOpen] = useState(false)

    return (
        <div className="space-y-3 border-y border-neutral-200 py-4">
            <div className="flex flex-col gap-3 md:flex-row md:items-end">
                <label className="min-w-0 flex-1 text-sm font-medium text-neutral-700">
                    Search
                    <Input
                        className="mt-2"
                        type="search"
                        value={search}
                        placeholder="Search by title"
                        onChange={(event) => onSearchChange(event.target.value)}
                    />
                </label>
                <button type="button" className="self-start text-sm font-medium text-neutral-700 underline md:hidden" aria-expanded={filtersOpen} onClick={() => setFiltersOpen(!filtersOpen)}>
                    {filtersOpen ? "Hide filters" : "Filters"}
                </button>
                <div className={`${filtersOpen ? "flex" : "hidden"} flex-col gap-3 md:contents`}>
                <label className="w-full text-sm font-medium text-neutral-700 md:w-52">
                    Sort
                    <Select className="mt-2" value={sort} onChange={(event) => onSortChange(event.target.value)}>
                        <option value="updated-desc">Recently updated</option>
                        <option value="title-asc">Title A–Z</option>
                        <option value="status">Publication status</option>
                    </Select>
                </label>
                {children}
                </div>
            </div>
            {selectedCount > 0 && (
                <div className="flex flex-wrap items-center gap-2 rounded-xl bg-neutral-100 px-3 py-2">
                    <span className="mr-auto text-sm font-medium">{selectedCount} selected</span>
                    {onBulkPublish && <Button size="sm" variant="subtle" disabled={pending} onClick={onBulkPublish}>Publish</Button>}
                    {onBulkUnpublish && <Button size="sm" variant="subtle" disabled={pending} onClick={onBulkUnpublish}>Unpublish</Button>}
                    {onBulkArchive && <Button size="sm" variant="ghost" disabled={pending} onClick={onBulkArchive}>Archive</Button>}
                </div>
            )}
        </div>
    )
}

export function ContentList({
    items,
    total = items.length,
    noun = "item",
    selectedIds,
    onToggleAll,
    selectable = true,
    children
}) {
    const allSelected = items.length > 0 && items.every((item) => selectedIds.includes(item.id))

    return (
        <div>
            {selectable && items.length > 0 && (
                <div className="flex items-center gap-3 border-b border-neutral-200 py-3 text-sm text-neutral-600">
                    <input
                        type="checkbox"
                        checked={allSelected}
                        onChange={(event) => onToggleAll(event.target.checked)}
                        aria-label={allSelected ? "Deselect all shown" : "Select all shown"}
                    />
                    <span className="mr-auto">Select all shown</span>
                    <span>{total} {total === 1 ? noun : `${noun}s`}</span>
                </div>
            )}
            <div className="divide-y divide-neutral-200">{children}</div>
        </div>
    )
}

export function ContentListRow({
    item,
    selected,
    onToggle,
    title,
    description,
    metadata,
    onEdit,
    onArchive,
    onPublish,
    onAnalyse,
    archiveLabel = "Archive",
    pending = false,
    children
}) {
    const canOpen = Boolean(item.capabilities?.update && onEdit)
    const canPublish = Boolean(item.capabilities?.publish && onPublish)
    const canArchive = Boolean(item.capabilities?.archive && onArchive)
    const canAnalyse = Boolean(item.capabilities?.update && onAnalyse)
    const statusLabel = item.is_published ? "Published" : "Draft"
    const publishLabel = item.is_published ? "Unpublish" : "Publish"
    const rowMenu = (canPublish || canAnalyse || canArchive) && (
        <RowMenu label={`Actions for ${title}`}>
            {canPublish && <RowMenuItem disabled={pending} onClick={() => onPublish(item)}>{publishLabel}</RowMenuItem>}
            {canAnalyse && <RowMenuItem onClick={() => onAnalyse(item)}>Analyse</RowMenuItem>}
            {canArchive && <RowMenuItem danger disabled={pending} onClick={() => onArchive(item)}>{archiveLabel}</RowMenuItem>}
        </RowMenu>
    )

    return (
        <article data-content-row data-selected={selected} className="content-row relative flex items-start gap-3 py-5 md:items-center md:gap-4">
            <div className="flex min-w-0 flex-1 items-start gap-3">
                {(item.capabilities?.publish || item.capabilities?.archive) && <input
                    type="checkbox"
                    className="relative z-10 mt-1.5"
                    checked={selected}
                    onChange={(event) => onToggle(item.id, event.target.checked)}
                    aria-label={`Select ${title}`}
                />}
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h3 className="break-words text-lg font-medium">
                            {canOpen
                                ? <button type="button" className="content-row-open text-left" onClick={() => onEdit(item)}>{title}</button>
                                : title}
                        </h3>
                        {canPublish
                            ? <button
                                type="button"
                                className={`content-row-status relative z-10 ${item.is_published ? "is-published" : ""}`}
                                disabled={pending}
                                title={publishLabel}
                                aria-label={`${statusLabel}. ${publishLabel} ${title}`}
                                onClick={() => onPublish(item)}
                            >{statusLabel}</button>
                            : <Badge variant={item.is_published ? "success" : "default"}>{statusLabel}</Badge>}
                        <span className="relative z-10 inline-flex flex-wrap items-center gap-2">{children}</span>
                    </div>
                    {description && <p className="mt-1 line-clamp-2 text-sm text-neutral-600">{description}</p>}
                    {metadata && <p className="mt-1 text-xs text-neutral-600">{metadata}</p>}
                </div>
            </div>
            {rowMenu && <div className="relative z-10 -mt-2 shrink-0 md:mt-0">{rowMenu}</div>}
        </article>
    )
}
