import { CheckCircle2, Clock3, CircleDashed } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { PaymentStateChip } from "@/components/case/renewal-deadlines-panel"
import type { RenewalTracking, RenewalScheduleRow } from "@/types/matter-workspace"

function fmt(value?: string | null): string {
  if (!value) return "—"
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? "—" : new Intl.DateTimeFormat("en-GB", { day: "2-digit", month: "short", year: "numeric" }).format(d)
}

function money(amount: number, currency: string): string {
  return new Intl.NumberFormat("en-IN", { style: "currency", currency, maximumFractionDigits: 0 }).format(amount)
}

function dueText(row: RenewalScheduleRow): string {
  if (row.days === null) return ""
  if (row.days < 0) return `${Math.abs(row.days)} day${Math.abs(row.days) === 1 ? "" : "s"} overdue`
  if (row.days === 0) return "due today"
  return `in ${row.days} day${row.days === 1 ? "" : "s"}`
}

/** Renewal tracking: year-by-year fee schedule, replacing the matter case-health / journey view. */
export function RenewalTrackingPanel({ renewal }: { renewal: RenewalTracking }) {
  const { schedule, next } = renewal
  const pct = renewal.total ? Math.round((renewal.paid / renewal.total) * 100) : 0

  return (
    <section className="space-y-4">
      <div className="glass rounded-2xl p-4">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <p className="flex items-center gap-2 text-[11px] uppercase tracking-wide text-muted-foreground">Next renewal{next && <PaymentStateChip state={next.payment_state} label={next.payment_state_label} />}{next?.due_date_locked && <span className="rounded bg-gold/20 px-1 text-[10px] normal-case text-gold">manual date</span>}</p>
            {next ? (
              <>
                <p className={`mt-1 text-2xl font-semibold ${next.days !== null && next.days < 0 ? "text-destructive" : ""}`}>{fmt(next.due_date)}</p>
                <p className="text-sm text-muted-foreground">
                  {next.label} · {dueText(next)}
                  {next.estimate ? ` · est. fee ${money(next.estimate.amount, next.estimate.currency)}` : ""}
                </p>
                {(next.window_opens_on || next.grace_ends_on) && (
                  <p className="mt-1 text-xs text-muted-foreground">
                    {next.window_opens_on ? `Window opens ${fmt(next.window_opens_on)}` : ""}
                    {next.window_opens_on && next.grace_ends_on ? " · " : ""}
                    {next.grace_ends_on ? `Grace period ends ${fmt(next.grace_ends_on)}` : ""}
                  </p>
                )}
              </>
            ) : (
              <p className="mt-1 text-lg font-semibold text-muted-foreground">{renewal.total ? "All scheduled renewals are paid" : "No renewal schedule recorded yet"}</p>
            )}
          </div>
          <div className="min-w-[220px]">
            <div className="flex justify-between text-xs text-muted-foreground"><span>{renewal.paid} of {renewal.total} paid</span><span>{pct}%</span></div>
            <div className="mt-1 h-2 overflow-hidden rounded-full bg-muted"><div className="h-full bg-gold" style={{ width: `${pct}%` }} /></div>
            <p className="mt-2 text-xs text-muted-foreground">Last paid {fmt(renewal.last_paid_at)} · patent term ends {fmt(renewal.patent_expires_on)}</p>
          </div>
        </div>
      </div>

      {schedule.length > 0 && (
        <div className="overflow-x-auto rounded-md border border-border">
          <table className="w-full text-sm">
            <thead className="bg-muted/40 text-left text-[11px] uppercase text-muted-foreground">
              <tr><th className="px-3 py-2">Renewal</th><th className="px-3 py-2">Due date</th><th className="px-3 py-2">Window opens</th><th className="px-3 py-2">Grace ends</th><th className="px-3 py-2">Est. fee</th><th className="px-3 py-2">Status</th></tr>
            </thead>
            <tbody>
              {schedule.map((row) => {
                const overdue = row.status !== "Paid" && row.days !== null && row.days < 0
                const isNext = next?.id === row.id
                return (
                  <tr key={row.id} className={`border-t border-border ${isNext ? "bg-gold/5" : ""}`}>
                    <td className="px-3 py-2 font-medium">{row.label}</td>
                    <td className={`px-3 py-2 font-mono text-xs ${overdue ? "font-semibold text-destructive" : ""}`}>{fmt(row.due_date)}{row.status !== "Paid" && row.days !== null && <span className="ml-2 font-sans text-[11px] font-normal text-muted-foreground">{dueText(row)}</span>}</td>
                    <td className="px-3 py-2 font-mono text-xs text-muted-foreground">{fmt(row.window_opens_on)}</td>
                    <td className="px-3 py-2 font-mono text-xs text-muted-foreground">{fmt(row.grace_ends_on)}</td>
                    <td className="px-3 py-2 text-xs text-muted-foreground">{row.estimate ? money(row.estimate.amount, row.estimate.currency) : "—"}</td>
                    <td className="px-3 py-2">
                      {row.status === "Paid"
                        ? <Badge variant="default" className="gap-1 text-[10px]"><CheckCircle2 className="h-3 w-3" />Paid {fmt(row.paid_at)}{row.payment?.reference ? ` · ${row.payment.reference}` : ""}</Badge>
                        : overdue
                          ? <Badge variant="destructive" className="gap-1 text-[10px]"><Clock3 className="h-3 w-3" />Overdue</Badge>
                          : <PaymentStateChip state={row.payment_state} label={row.payment_state_label} />}
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )
}
