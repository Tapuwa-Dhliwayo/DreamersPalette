import { useActiveCollection } from "./useActiveCollection"
import { resolveReaderTheme } from "@/utils/readerTheme"

export function useCollectionTheme() {
    const collection = useActiveCollection()

    return resolveReaderTheme(collection)
}
