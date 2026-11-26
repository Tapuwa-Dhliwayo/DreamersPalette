// A user whose every book lives in the studio has nothing to manage on the React list pages.
export function sendToStudioWhenAllManaged(books) {
    if (books.length === 0 || !books.every((book) => book.is_studio_managed)) return false
    window.location.assign("/studio")
    return true
}
