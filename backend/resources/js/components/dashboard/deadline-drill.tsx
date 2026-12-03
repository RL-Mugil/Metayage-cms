import { useEffect, useState } from "react"
import { router } from "@inertiajs/react"
import { Loader2, X } from "lucide-react"
import { api } from "@/lib/api-client"
import { ServiceLine } from "@/components/service-line"
import { fmtDate } from "@/lib/date-utils"

export type DeadlineBucket = "overdue" | "next_7_days" | "unreviewed" | "critical"
type Owner = "all" | "us" | "client"

interface DeadlineRow {
  id: number | string
  project_id: number | null
  docket_number: string | null
  case: string | null
  client: string | null
  title: string
  due_date: string | null
  days: number | null
  risk_level: string | null
  review_status: string | null
  owner: "us" | "client"
  kind: "deadline" | "renewal"
  service: { label: string; what?: string | null; why?: string | null; office?: string | null } | null
}

const TITLES: Record<DeadlineBucket, { staff: string; client: string; sub: string }> = {
  overdue: { staff: "Overdue deadlines", client: "Overdue", sub: "Open deadlines past their due date, and unpaid renewal fees past due" },
  next_7_days: { staff: "Deadlines in the next 7 days", client: "Due in the next 7 days", sub: "Open deadlines due this week, and renewal fees due this week" },
  unreviewed: { staff: "Unreviewed deadlines", client: "Dates being verified", sub: "Dates our attorneys are still confirming before they are treated as final" },
  critical: { staff: "Critical deadlines", client: "Critical", sub: "Deadlines marked Critical: missing one can put the right at risk" },
}

/**
 * The list behind a "Statutory deadline risk" tile, split between what is on us (the firm) and what is on the
 * client. `client` switches the wording to the client's point of view ("On you" / "With us") and calls an
 * unreviewed date "being verified".
 */
export function DeadlineDrillModal({ bucket, client = false, onClose }: { bucket: DeadlineBucket; client?: boolean; onClose: () => void }) {
  const [owner, setOwner] = useState<Owner>("all")
  const [rows, setRows] = useState<DeadlineRow[] | null>(null)
  const [error, setError] = useState("")

  useEffect(() => {
    setRows(null); setError("")
    api.getDashboardDeadlines(bucket, undefined, owner === "all" ? undefined : owner)
      .then((r) => setRows(r as unknown as DeadlineRow[])).catch((e: Error) => setError(e.message))
  }, [bucket, owner])

  const chips: { value: Owner; label: string }[] = client
    ? [{ value: "all", label: "All" }, { value: "client", label: "On you" }, { value: "us", label: "With us" }]
    : [{ value: "all", label: "All" }, { value: "us", label: "On us" }, { value: "client", label: "On client" }]
  const ownerLabel = (o: "us" | "client") => (client ? (o === "client" ? "You" : "Us") : (o === "client" ? "Client" : "Us"))
  const open = (r: DeadlineRow) => { if (r.project_id) router.visit(r.kind === "renewal" ? `/projects/${r.project_id}` : `/projects/${r.project_id}?tab=deadlines`) }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-sm">
      <div className="flex max-h-[88vh] w-full max-w-4xl flex-col rounded-xl border border-border bg-background shadow-2xl">
        <div className="flex flex-shrink-0 items-center justify-between border-b border-border px-6 py-4">
          <div>
            <h2 className="font-display text-lg font-semibold">{client ? TITLES[bucket].client : TITLES[bucket].staff}</h2>
            <p className="mt-0.5 text-xs text-muted-foreground">{TITLES[bucket].sub}{rows ? ` · ${rows.length} records` : ""}</p>
          </div>
          <button onClick={onClose} aria-label="Close"><X className="h-5 w-5 text-muted-foreground" /></button>
        </div>
        <div className="flex flex-shrink-0 gap-1.5 border-b border-border px-6 py-3">
          {chips.map((c) => (
            <button key={c.value} onClick={() => setOwner(c.value)}
              className={`rounded border px-3 py-1 text-xs font-medium transition-colors ${owner === c.value ? "border-gold bg-gold text-black" : "border-border text-muted-foreground hover:text-foreground"}`}>{c.label}</button>
          ))}
        </div>
        <div className="flex-1 overflow-auto">
          {error ? <p className="py-10 text-center text-sm text-destructive">{error}</p>
            : !rows ? <div className="flex justify-center py-16"><Loader2 className="h-6 w-6 animate-spin text-gold" /></div> : (
              <table className="w-full text-sm">
                <thead className="sticky top-0 bg-muted/60 text-xs uppercase tracking-wider text-muted-foreground backdrop-blur">
                  <tr><th className="px-4 py-3 text-left">What</th><th className="px-4 py-3 text-left">Deadline</th><th className="px-4 py-3 text-left">Due</th><th className="px-4 py-3 text-left">With</th>{bucket === "unreviewed" || client ? <th className="px-4 py-3 text-left">Date status</th> : <th className="px-4 py-3 text-left">Client</th>}</tr>
                </thead>
                <tbody>
                  {rows.map((r) => (
                    <tr key={r.id} onClick={() => open(r)} className={`border-t border-border hover:bg-muted/30 ${r.project_id ? "cursor-pointer" : ""}`}>
                      <td className="max-w-[260px] px-4 py-2.5 text-xs"><ServiceLine docket={r.docket_number} service={r.service} className="block truncate" /><span className="block truncate text-muted-foreground">{r.case ?? ""}</span></td>
                      <td className="px-4 py-2.5 text-sm">{r.title}{r.risk_level === "Critical" && <span className="ml-1.5 rounded-full bg-rose-500/15 px-1.5 text-[10px] font-semibold text-rose-600">Critical</span>}</td>
                      <td className="whitespace-nowrap px-4 py-2.5 font-mono text-xs">{fmtDate(r.due_date)}<span className={`ml-1.5 font-semibold ${r.days != null && r.days < 0 ? "text-destructive" : "text-muted-foreground"}`}>{r.days == null ? "" : r.days < 0 ? `${-r.days}d over` : r.days === 0 ? "today" : `in ${r.days}d`}</span></td>
                      <td className="px-4 py-2.5"><span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${r.owner === "client" ? "bg-amber-500/15 text-amber-600" : "bg-blue-500/10 text-blue-600"}`}>{ownerLabel(r.owner)}</span></td>
                      <td className="px-4 py-2.5 text-xs text-muted-foreground">{bucket === "unreviewed" || client ? (r.kind === "renewal" ? "Fee due" : r.review_status ?? "—") : (r.client ?? "—")}</td>
                    </tr>
                  ))}
                  {rows.length === 0 && <tr><td colSpan={5} className="px-4 py-10 text-center text-muted-foreground">No records found.</td></tr>}
                </tbody>
              </table>
            )}
        </div>
      </div>
    </div>
  )
}
