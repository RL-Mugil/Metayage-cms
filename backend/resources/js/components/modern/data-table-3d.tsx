import { useEffect, useMemo, useState, type ReactNode } from "react"
import { ArrowDown, ArrowUp, ArrowUpDown, ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight, Rows3, Search, X } from "lucide-react"
import { TableCard } from "@/components/modern/table-card"
import { cn } from "@/lib/utils"

/** One column. `sortKey` is what the server sorts by; `sortValue` is what client mode sorts by (omit both for an unsortable column). */
export interface Column<T> {
  key: string
  header: ReactNode
  render: (row: T) => ReactNode
  sortKey?: string
  sortValue?: (row: T) => string | number | null | undefined
  align?: "left" | "right" | "center"
  className?: string
  /** Hide the column below this breakpoint. */
  hideBelow?: "sm" | "md" | "lg" | "xl"
}

export type SortDir = "asc" | "desc"
export interface TableQuery { page: number; perPage: number; sortBy: string | null; sortDir: SortDir; search: string }

type Common<T> = {
  columns: Column<T>[]
  rowKey: (row: T) => string | number
  onRowClick?: (row: T) => void
  rowClassName?: (row: T) => string | undefined
  loading?: boolean
  empty?: ReactNode
  /** Search box in the header (omit for no search). */
  searchPlaceholder?: string
  /** Extra controls on the right of the header row (filters, export, 3D toggle ...). */
  toolbar?: ReactNode
  /** Left of the search box (e.g. chips). */
  toolbarStart?: ReactNode
  pageSizes?: number[]
  /** localStorage key to remember density per table. */
  densityKey?: string
  className?: string
}

type ServerMode<T> = Common<T> & {
  mode: "server"
  rows: T[]
  total: number
  query: TableQuery
  onQuery: (next: Partial<TableQuery>) => void
}

type ClientMode<T> = Common<T> & {
  mode: "client"
  rows: T[]
  /** Fields the search box looks at. */
  searchText?: (row: T) => string
  initialSort?: { sortBy: string; sortDir: SortDir }
  initialPerPage?: number
}

const HIDE: Record<NonNullable<Column<unknown>["hideBelow"]>, string> = { sm: "hidden sm:table-cell", md: "hidden md:table-cell", lg: "hidden lg:table-cell", xl: "hidden xl:table-cell" }
const ALIGN = { left: "text-left", right: "text-right", center: "text-center" } as const

/** Page numbers around the current one: 1 … 4 5 [6] 7 8 … 20. */
function pageWindow(page: number, last: number): (number | "…")[] {
  const keep = new Set([1, last, page, page - 1, page + 1, page - 2, page + 2].filter((n) => n >= 1 && n <= last))
  const out: (number | "…")[] = []
  let prev = 0
  for (const n of [...keep].sort((a, b) => a - b)) {
    if (n - prev > 1) out.push("…")
    out.push(n)
    prev = n
  }
  return out
}

/**
 * The portal's 3D list table: a glass card with a sticky header, lifting rows, sortable column headers,
 * a search box, a density switch and a pager (rows per page, "x–y of N", first / previous / numbers / next / last).
 * `mode="server"` hands the query (page, size, sort, search) to the caller to fetch; `mode="client"` sorts, searches and
 * pages an array it already has. Build the toolbar controls (filters, export, a 3D toggle) and pass them as `toolbar`.
 */
export function DataTable3D<T>(props: ServerMode<T> | ClientMode<T>) {
  const { columns, rowKey, onRowClick, rowClassName, loading, empty, searchPlaceholder, toolbar, toolbarStart, className, densityKey } = props
  const pageSizes = props.pageSizes ?? [10, 25, 50, 100]

  // client-mode state (server mode keeps it in the caller)
  const [cPage, setCPage] = useState(1)
  const [cSize, setCSize] = useState(props.mode === "client" ? (props.initialPerPage ?? 25) : 25)
  const [cSortBy, setCSortBy] = useState<string | null>(props.mode === "client" ? (props.initialSort?.sortBy ?? null) : null)
  const [cSortDir, setCSortDir] = useState<SortDir>(props.mode === "client" ? (props.initialSort?.sortDir ?? "asc") : "asc")
  const [cSearch, setCSearch] = useState("")
  // server-mode search box is debounced here, then handed up
  const [typed, setTyped] = useState(props.mode === "server" ? props.query.search : "")
  const [dense, setDense] = useState(() => {
    try { return densityKey ? window.localStorage.getItem(`ipflow.density.${densityKey}`) === "compact" : false } catch { return false }
  })
  const toggleDense = () => setDense((d) => {
    try { if (densityKey) window.localStorage.setItem(`ipflow.density.${densityKey}`, d ? "comfortable" : "compact") } catch { /* not remembered */ }
    return !d
  })

  const serverQuery = props.mode === "server" ? props.query : null
  const onQuery = props.mode === "server" ? props.onQuery : null
  useEffect(() => {
    if (!onQuery || !serverQuery || typed === serverQuery.search) return
    const t = window.setTimeout(() => onQuery({ search: typed, page: 1 }), 300)
    return () => window.clearTimeout(t)
  }, [typed]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (serverQuery && serverQuery.search !== typed && serverQuery.search === "") setTyped("") }, [serverQuery?.search]) // eslint-disable-line react-hooks/exhaustive-deps

  const client = useMemo(() => {
    if (props.mode !== "client") return null
    let rows = props.rows
    const needle = cSearch.trim().toLowerCase()
    if (needle && props.searchText) rows = rows.filter((r) => props.searchText!(r).toLowerCase().includes(needle))
    const col = columns.find((c) => c.key === cSortBy || c.sortKey === cSortBy)
    if (col?.sortValue) {
      const dir = cSortDir === "asc" ? 1 : -1
      rows = [...rows].sort((a, b) => {
        const av = col.sortValue!(a), bv = col.sortValue!(b)
        if (av == null && bv == null) return 0
        if (av == null) return 1
        if (bv == null) return -1
        return (typeof av === "number" && typeof bv === "number" ? av - bv : String(av).localeCompare(String(bv), undefined, { numeric: true })) * dir
      })
    }
    return rows
  }, [props.mode, props.rows, cSearch, cSortBy, cSortDir, columns]) // eslint-disable-line react-hooks/exhaustive-deps

  const total = props.mode === "server" ? props.total : (client?.length ?? 0)
  const perPage = props.mode === "server" ? props.query.perPage : cSize
  const lastPage = Math.max(1, Math.ceil(total / perPage))
  const page = Math.min(props.mode === "server" ? props.query.page : cPage, lastPage)
  const sortBy = props.mode === "server" ? props.query.sortBy : cSortBy
  const sortDir = props.mode === "server" ? props.query.sortDir : cSortDir
  const visible = props.mode === "server" ? props.rows : (client ?? []).slice((page - 1) * perPage, page * perPage)

  useEffect(() => { if (props.mode === "client") setCPage(1) }, [cSearch, cSortBy, cSortDir, cSize]) // eslint-disable-line react-hooks/exhaustive-deps

  const go = (next: number) => { const n = Math.max(1, Math.min(lastPage, next)); props.mode === "server" ? props.onQuery({ page: n }) : setCPage(n) }
  const setSize = (n: number) => { props.mode === "server" ? props.onQuery({ perPage: n, page: 1 }) : setCSize(n) }
  const sortOn = (col: Column<T>) => {
    const key = col.sortKey ?? col.key
    const dir: SortDir = sortBy === key && sortDir === "asc" ? "desc" : "asc"
    if (props.mode === "server") props.onQuery({ sortBy: key, sortDir: dir, page: 1 })
    else { setCSortBy(key); setCSortDir(dir) }
  }
  const sortable = (c: Column<T>) => !!c.sortKey || (props.mode === "client" ? !!c.sortValue : false)

  const searchValue = props.mode === "server" ? typed : cSearch
  const setSearch = (v: string) => (props.mode === "server" ? setTyped(v) : setCSearch(v))
  const from = total === 0 ? 0 : (page - 1) * perPage + 1
  const to = Math.min(page * perPage, total)
  const cell = dense ? "px-3 py-1.5" : "px-3 py-2.5"

  const header = (searchPlaceholder || toolbar || toolbarStart) ? (
    <div className="flex flex-nowrap items-center gap-2">
      {toolbarStart}
      {searchPlaceholder && (
        <div className="relative min-w-[160px] max-w-sm flex-1">
          <Search className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
          <input value={searchValue} onChange={(e) => setSearch(e.target.value)} placeholder={searchPlaceholder} aria-label={searchPlaceholder}
            className="h-9 w-full rounded-md border border-border bg-background/70 pl-8 pr-7 text-sm outline-none focus:border-gold/60 focus:ring-2 focus:ring-gold/20" />
          {searchValue && <button type="button" onClick={() => setSearch("")} aria-label="Clear search" className="absolute right-2 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"><X className="h-3.5 w-3.5" /></button>}
        </div>
      )}
      <div className="ml-auto flex shrink-0 items-center gap-2">{toolbar}</div>
    </div>
  ) : undefined

  const footer = (
    <div className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs text-muted-foreground">
      <div className="flex items-center gap-3">
        <label className="flex items-center gap-1.5">Rows
          <select value={perPage} onChange={(e) => setSize(Number(e.target.value))} className="h-7 rounded border border-border bg-background px-1 text-xs outline-none focus:border-gold/60">
            {[...new Set([...pageSizes, perPage])].sort((a, b) => a - b).map((n) => <option key={n} value={n}>{n}</option>)}
          </select>
        </label>
        <span className="tabular-nums">{from}–{to} of {total.toLocaleString("en-IN")}</span>
        <button type="button" onClick={toggleDense} title={dense ? "Comfortable rows" : "Compact rows"} aria-label="Toggle row density"
          className={cn("grid h-7 w-7 place-items-center rounded border", dense ? "border-gold/60 text-gold" : "border-border hover:text-foreground")}><Rows3 className="h-3.5 w-3.5" /></button>
      </div>
      <div className="flex items-center gap-1">
        <button type="button" onClick={() => go(1)} disabled={page <= 1} aria-label="First page" className="grid h-7 w-7 place-items-center rounded border border-border hover:bg-muted/40 disabled:opacity-40"><ChevronsLeft className="h-3.5 w-3.5" /></button>
        <button type="button" onClick={() => go(page - 1)} disabled={page <= 1} aria-label="Previous page" className="grid h-7 w-7 place-items-center rounded border border-border hover:bg-muted/40 disabled:opacity-40"><ChevronLeft className="h-3.5 w-3.5" /></button>
        {pageWindow(page, lastPage).map((n, i) => n === "…"
          ? <span key={`g${i}`} className="px-1">…</span>
          : <button key={n} type="button" onClick={() => go(n)} aria-current={n === page ? "page" : undefined}
              className={cn("h-7 min-w-7 rounded border px-1.5 tabular-nums", n === page ? "border-gold bg-gold/15 font-semibold text-foreground" : "border-border hover:bg-muted/40")}>{n}</button>)}
        <button type="button" onClick={() => go(page + 1)} disabled={page >= lastPage} aria-label="Next page" className="grid h-7 w-7 place-items-center rounded border border-border hover:bg-muted/40 disabled:opacity-40"><ChevronRight className="h-3.5 w-3.5" /></button>
        <button type="button" onClick={() => go(lastPage)} disabled={page >= lastPage} aria-label="Last page" className="grid h-7 w-7 place-items-center rounded border border-border hover:bg-muted/40 disabled:opacity-40"><ChevronsRight className="h-3.5 w-3.5" /></button>
      </div>
    </div>
  )

  return (
    <TableCard className={className} header={header} footer={footer}>
      <table className="w-full text-sm">
        <thead className="table-sticky-head">
          <tr>
            {columns.map((c) => {
              const key = c.sortKey ?? c.key
              const active = sortBy === key
              return (
                <th key={c.key} scope="col" aria-sort={active ? (sortDir === "asc" ? "ascending" : "descending") : undefined}
                  className={cn("whitespace-nowrap px-3 py-2.5 text-[10px] font-semibold uppercase tracking-wider text-muted-foreground", ALIGN[c.align ?? "left"], c.hideBelow && HIDE[c.hideBelow])}>
                  {sortable(c) ? (
                    <button type="button" onClick={() => sortOn(c)} className={cn("inline-flex items-center gap-1 uppercase tracking-wider hover:text-foreground", active && "text-foreground")}>
                      {c.header}
                      {active ? (sortDir === "asc" ? <ArrowUp className="h-3 w-3 text-gold" /> : <ArrowDown className="h-3 w-3 text-gold" />) : <ArrowUpDown className="h-3 w-3 opacity-40" />}
                    </button>
                  ) : c.header}
                </th>
              )
            })}
          </tr>
        </thead>
        <tbody className="table-rows-3d">
          {loading && visible.length === 0 && Array.from({ length: 6 }).map((_, i) => (
            <tr key={`s${i}`} className="border-t border-border/60">{columns.map((c) => <td key={c.key} className={cn(cell, c.hideBelow && HIDE[c.hideBelow])}><span className="block h-3.5 w-3/4 animate-pulse rounded bg-muted" /></td>)}</tr>
          ))}
          {visible.map((row) => (
            <tr key={rowKey(row)} onClick={onRowClick ? () => onRowClick(row) : undefined}
              className={cn("border-t border-border/60", onRowClick && "cursor-pointer", loading && "opacity-60", rowClassName?.(row))}>
              {columns.map((c) => <td key={c.key} className={cn(cell, ALIGN[c.align ?? "left"], c.hideBelow && HIDE[c.hideBelow], c.className)}>{c.render(row)}</td>)}
            </tr>
          ))}
          {!loading && visible.length === 0 && (
            <tr><td colSpan={columns.length} className="px-4 py-14 text-center text-sm text-muted-foreground">{empty ?? "Nothing to show."}</td></tr>
          )}
        </tbody>
      </table>
    </TableCard>
  )
}
