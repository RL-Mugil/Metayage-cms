import { useEffect, useRef, useState } from "react"
import { Search, X } from "lucide-react"
import { SegmentTabs } from "@/components/modern/segment-tabs"

/**
 * One-line header for a "Needs attention" card: the tabs on the left and a magnifier icon on the right.
 * Pressing the magnifier swaps the tabs for a search box (the active tab's list is what gets searched);
 * closing it brings the tabs back and clears the search. Nothing wraps onto a second line.
 */
export function AttentionHeader<T extends string>({ value, onChange, options, query, onQuery, placeholder = "Search…" }: {
  value: T
  onChange: (value: T) => void
  options: { value: T; label: string; badge?: number }[]
  query: string
  onQuery: (q: string) => void
  placeholder?: string
}) {
  const [searching, setSearching] = useState(false)
  const input = useRef<HTMLInputElement>(null)
  useEffect(() => { if (searching) input.current?.focus() }, [searching])
  const close = () => { setSearching(false); onQuery("") }

  return (
    <div className="flex shrink-0 flex-nowrap items-center gap-2 px-3 pt-3 pb-2">
      {searching ? (
        <div className="relative min-w-0 flex-1">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
          <input ref={input} value={query} onChange={(e) => onQuery(e.target.value)} onKeyDown={(e) => e.key === "Escape" && close()} placeholder={placeholder}
            aria-label="Search this list" className="h-8 w-full rounded-md border border-border bg-background/70 pl-8 pr-3 text-xs outline-none focus:border-gold/60 focus:ring-2 focus:ring-gold/20" />
        </div>
      ) : (
        <div className="no-scrollbar min-w-0 flex-1 overflow-x-auto"><SegmentTabs size="sm" value={value} onChange={onChange} options={options} /></div>
      )}
      <button type="button" onClick={() => (searching ? close() : setSearching(true))} aria-label={searching ? "Close search" : "Search"} title={searching ? "Close search" : "Search"}
        className={`inline-grid h-8 w-8 shrink-0 place-items-center rounded-md border transition-colors ${searching ? "border-gold bg-gold/15 text-gold" : "border-border bg-background text-muted-foreground hover:border-gold/50 hover:text-foreground"}`}>
        {searching ? <X className="h-3.5 w-3.5" /> : <Search className="h-3.5 w-3.5" />}
      </button>
    </div>
  )
}
