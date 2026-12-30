import { useEffect, useRef, useState } from "react";
import clsx from "clsx";
import { useAtlas, A9 } from "../../hooks/useAtlas.js";

export default function Search() {
  const atlas = useAtlas("world");
  const inputRef = useRef(null);
  const [query, setQuery] = useState("");
  const [isOpen, setIsOpen] = useState(false);
  const [highlighted, setHighlighted] = useState(0);
  const results = isOpen ? atlas.search(query) : [];

  // the "/" shortcut lives in the engine's keyboard handler
  useEffect(() => atlas.onSearchShortcut(() => inputRef.current?.focus()), [atlas]);

  const goTo = (item) => {
    if (!item) {
      return;
    }
    setIsOpen(false);
    setQuery(item.name);
    inputRef.current.blur();
    atlas.goToSearchResult(item);
  };
  const onKeyDown = (event) => {
    if (event.key === "ArrowDown") {
      event.preventDefault();
      setHighlighted(Math.min(results.length - 1, highlighted + 1));
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      setHighlighted(Math.max(0, highlighted - 1));
    } else if (event.key === "Enter") {
      goTo(results[highlighted]);
    }
  };

  return (
    <div className="search">
      <input
        id="search"
        type="search"
        placeholder="Search places"
        title="Search places, including older spellings (/)"
        aria-label="Search locations"
        autoComplete="off"
        ref={inputRef}
        value={query}
        onChange={(event) => {
          setQuery(event.target.value);
          setHighlighted(0);
          setIsOpen(event.target.value.trim() !== "");
        }}
        onKeyDown={onKeyDown}
        onBlur={() => setTimeout(() => setIsOpen(false), 150)}
      />
      <ul id="searchResults" className="results" role="listbox" hidden={!isOpen}>
        {results.length ? (
          results.map((item, i) => (
            <li
              key={[item.realm, item.key, item.name, i].join("|")}
              role="option"
              aria-selected={i === highlighted}
              data-i={i}
              className={clsx(i === highlighted && "hi")}
              onPointerDown={(event) => {
                event.preventDefault();
                goTo(item);
              }}
            >
              <span>{item.name}</span>
              <em>
                {A9.rules.topology ? A9.realms.displayName(item.realm) : item.realm}
                {item.viaAlias ? " · alias" : ""}
              </em>
            </li>
          ))
        ) : (
          <li className="none">No match</li>
        )}
      </ul>
    </div>
  );
}
