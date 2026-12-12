import { useState } from "react"
import { useMutation } from "@tanstack/react-query"
import { CalendarClock, CheckCircle2, Clock3, Lock, Loader2, Plus, RotateCcw, Unlock } from "lucide-react"
import { toast } from "sonner"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { TextField } from "@/components/ipo/party-fields"
import { api } from "@/lib/api-client"
import type { RenewalScheduleRow, RenewalTracking } from "@/types/matter-workspace"

function fmt(value?: string | null): string {
  if (!value) return "—"
  const d = new Date(value)
  return Number.isNaN(d.getTime()) ? "—" : new Intl.DateTimeFormat("en-GB", { day: "2-digit", month: "short", year: "numeric" }).format(d)
}

function money(amount: number | string | null | undefined, currency?: string | null): string {
  if (amount === null || amount === undefined || amount === "") return "—"
  return new Intl.NumberFormat("en-IN", { style: "currency", currency: currency || "INR", maximumFractionDigits: 0 }).format(Number(amount))
}

function dueText(row: RenewalScheduleRow): string {
  if (row.days === null) return ""
  if (row.days < 0) return `${Math.abs(row.days)}d overdue`
  return row.days === 0 ? "due today" : `in ${row.days}d`
}

const STATE_TONE: Record<string, string> = {
  paid: "bg-emerald-500/15 text-emerald-700", payment_received: "bg-emerald-500/10 text-emerald-700",
  invoiced: "bg-amber-500/15 text-amber-700", quote_sent: "bg-blue-500/15 text-blue-700", client_approved: "bg-blue-500/10 text-blue-700",
  lapse: "bg-destructive/15 text-destructive", lapsed: "bg-destructive/15 text-destructive", not_raised: "bg-muted text-muted-foreground", waived: "bg-muted text-muted-foreground",
}

export function PaymentStateChip({ state, label }: { state: string; label: string }) {
  return <span className={`inline-block whitespace-nowrap rounded-full px-2 py-0.5 text-[10px] font-medium ${STATE_TONE[state] ?? STATE_TONE.not_raised}`}>{label}</span>
}

type Dialogue = { kind: "due" | "paid" | "undo" | "decision" | "add"; row?: RenewalScheduleRow } | null

/** Deadlines tab of a renewal matter: only the renewal fee schedule, with manual dates and payment recording. */
export function RenewalDeadlinesPanel({ projectId, renewal, canManage, onChanged }: { projectId: number | string; renewal: RenewalTracking; canManage: boolean; onChanged: () => void }) {
  const [dialogue, setDialogue] = useState<Dialogue>(null)
  const unlock = useMutation({
    mutationFn: (id: number) => api.unlockRenewalDueDate(id),
    onSuccess: () => { toast.success("Due date restored to the calculated date."); onChanged() },
    onError: (e: Error) => toast.error(e.message),
  })
  const tiles = [
    { label: "Overdue", value: renewal.overdue, alert: renewal.overdue > 0 },
    { label: "Due in 30 days", value: renewal.due_30 },
    { label: "Due in 90 days", value: renewal.due_90 },
    { label: "Awaiting client", value: renewal.awaiting_client },
    { label: "Paid", value: `${renewal.paid} of ${renewal.total}` },
  ]
  const next = renewal.next

  return (
    <section className="space-y-4">
      <div className="grid gap-px overflow-hidden rounded-md border border-border bg-border sm:grid-cols-5">
        {tiles.map((t) => (
          <div key={t.label} className="bg-background p-3"><p className="text-[11px] text-muted-foreground">{t.label}</p>
            <p className={`mt-1 text-xl font-semibold ${t.alert ? "text-destructive" : ""}`}>{t.value}</p></div>
        ))}
      </div>

      {next?.late && (next.late.months_late > 0 || next.late.ceased) && (
        <div className="rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
          <p className="font-medium">{next.label} is {Math.abs(next.days ?? 0)} days overdue</p>
          <p className="mt-1 text-xs text-muted-foreground">
            {next.late.ceased
              ? `The extension period ended ${fmt(next.late.extension_ends_on)}; the patent has ceased. Restoration (Form 15) can be requested until ${fmt(next.late.restoration_ends_on)}.`
              : `Rule 80(1A): the fee can still be paid with a Form 4 extension request until ${fmt(next.late.extension_ends_on)} (${next.late.months_late} month${next.late.months_late === 1 ? "" : "s"} late so far${next.late.monthly_fee ? `, ${money(next.late.monthly_fee, "INR")} per month` : ""}).`}
            {next.late.restoration_fee ? ` Form 15 restoration fee: ${money(next.late.restoration_fee, "INR")}${next.late.additional_restoration_fee ? ` plus ${money(next.late.additional_restoration_fee, "INR")} additional` : ""}.` : ""}{" "}See the Indian Patent Forms tab for Form 4 and Form 15.
          </p>
        </div>
      )}

      <div className="flex items-center justify-between">
        <h2 className="flex items-center gap-2 text-sm font-semibold"><CalendarClock className="h-4 w-4" />{renewal.is_india ? "Renewal fee schedule" : "Fee schedule"}</h2>
        {canManage && <button type="button" onClick={() => setDialogue({ kind: "add" })} className="flex items-center gap-1 text-xs font-medium text-gold hover:underline"><Plus className="h-3 w-3" />Add renewal year</button>}
      </div>

      {renewal.schedule.length === 0 ? (
        <p className="rounded-md border border-dashed border-border p-6 text-center text-sm text-muted-foreground">No renewal schedule yet. It is created when the patent is granted; you can also add a year by hand.</p>
      ) : (
        <div className="overflow-x-auto rounded-md border border-border">
          <table className="w-full text-sm">
            <thead className="bg-muted/40 text-left text-[11px] uppercase text-muted-foreground">
              <tr><th className="px-3 py-2">Renewal</th><th className="px-3 py-2">Due date</th><th className="px-3 py-2">Grace ends</th><th className="px-3 py-2">Est. fee</th><th className="px-3 py-2">Payment</th><th className="px-3 py-2">Client</th>{canManage && <th className="px-3 py-2 text-right">Actions</th>}</tr>
            </thead>
            <tbody>
              {renewal.schedule.map((row) => {
                const unpaid = row.status !== "Paid"
                const overdue = unpaid && row.days !== null && row.days < 0
                return (
                  <tr key={row.id} className={`border-t border-border align-top ${next?.id === row.id ? "bg-gold/5" : ""}`}>
                    <td className="px-3 py-2 font-medium">{row.label}</td>
                    <td className="px-3 py-2">
                      <span className={`font-mono text-xs ${overdue ? "font-semibold text-destructive" : ""}`}>{fmt(row.due_date)}</span>
                      {row.due_date_locked && <span title={`Set by hand. Calculated date: ${fmt(row.computed_due_date)}`} className="ml-1.5 inline-flex items-center gap-0.5 rounded bg-gold/20 px-1 text-[10px] text-gold"><Lock className="h-2.5 w-2.5" />manual</span>}
                      {unpaid && row.days !== null && <div className="text-[10px] text-muted-foreground">{dueText(row)}</div>}
                    </td>
                    <td className="px-3 py-2 font-mono text-xs text-muted-foreground">{fmt(row.grace_ends_on)}</td>
                    <td className="px-3 py-2 text-xs text-muted-foreground">{row.payment?.amount ? money(row.payment.amount, row.payment.currency) : row.estimate ? money(row.estimate.amount, row.estimate.currency) : "—"}</td>
                    <td className="px-3 py-2">
                      <PaymentStateChip state={row.payment_state} label={row.payment_state_label} />
                      {row.status === "Paid" && (
                        <div className="mt-1 text-[10px] text-muted-foreground">
                          {fmt(row.paid_at)}{row.payment?.reference ? ` · ${row.payment.reference}` : ""}
                          {row.payment && !row.payment.recorded && <div>payment details not recorded</div>}
                        </div>
                      )}
                      {row.invoice && <div className="text-[10px] text-muted-foreground">{row.invoice.invoice_uin}</div>}
                    </td>
                    <td className="px-3 py-2 text-xs">
                      {row.decision ? <Badge variant={row.decision.decision === "lapse" ? "destructive" : "secondary"} className="text-[10px]">{row.decision.decision === "renew" ? "Renew" : row.decision.decision === "lapse" ? "Do not renew" : "Asked first"}</Badge> : <span className="text-muted-foreground">—</span>}
                      {row.decision?.note && <div className="max-w-[160px] truncate text-[10px] text-muted-foreground" title={row.decision.note}>{row.decision.note}</div>}
                    </td>
                    {canManage && (
                      <td className="px-3 py-2">
                        <div className="flex flex-wrap justify-end gap-1">
                          {unpaid && <Button size="sm" variant="outline" className="h-7 px-2 text-xs" onClick={() => setDialogue({ kind: "paid", row })}><CheckCircle2 className="mr-1 h-3 w-3" />Mark paid</Button>}
                          {unpaid && <Button size="sm" variant="outline" className="h-7 px-2 text-xs" onClick={() => setDialogue({ kind: "due", row })}><Clock3 className="mr-1 h-3 w-3" />Date</Button>}
                          {unpaid && row.due_date_locked && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" title="Go back to the calculated date" disabled={unlock.isPending} onClick={() => unlock.mutate(row.id)}><Unlock className="h-3 w-3" /></Button>}
                          {unpaid && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => setDialogue({ kind: "decision", row })}>Instruction</Button>}
                          {!unpaid && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => setDialogue({ kind: "undo", row })}><RotateCcw className="mr-1 h-3 w-3" />Undo</Button>}
                        </div>
                      </td>
                    )}
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}

      <RowDialogue projectId={projectId} validYears={renewal.valid_years ?? null} existingYears={renewal.schedule.map((r) => r.year)} dialogue={dialogue} onClose={() => setDialogue(null)} onChanged={() => { setDialogue(null); onChanged() }} />
    </section>
  )
}

function RowDialogue({ projectId, validYears, existingYears, dialogue, onClose, onChanged }: { projectId: number | string; validYears: number[] | null; existingYears: number[]; dialogue: Dialogue; onClose: () => void; onChanged: () => void }) {
  return (
    <Dialog open={dialogue !== null} onOpenChange={(open) => { if (!open) onClose() }}>
      <DialogContent className="max-w-md">
        {dialogue && <DialogueBody key={`${dialogue.kind}-${dialogue.row?.id ?? "new"}`} projectId={projectId} validYears={validYears} existingYears={existingYears} dialogue={dialogue} onChanged={onChanged} onClose={onClose} />}
      </DialogContent>
    </Dialog>
  )
}

const today = () => new Date().toISOString().slice(0, 10)

function DialogueBody({ projectId, validYears, existingYears, dialogue, onChanged, onClose }: { projectId: number | string; validYears: number[] | null; existingYears: number[]; dialogue: NonNullable<Dialogue>; onChanged: () => void; onClose: () => void }) {
  const row = dialogue.row
  const [date, setDate] = useState(dialogue.kind === "paid" ? today() : row?.due_date ?? "")
  const [text, setText] = useState("")
  const [year, setYear] = useState("")
  const [amount, setAmount] = useState(row?.estimate ? String(row.estimate.amount) : "")
  const [currency, setCurrency] = useState(row?.estimate?.currency ?? "INR")
  const [reference, setReference] = useState("")
  const [decision, setDecision] = useState<"renew" | "lapse" | "ask">(row?.decision?.decision ?? "renew")

  const run = useMutation({
    mutationFn: async () => {
      if (dialogue.kind === "due" && row) return api.setRenewalDueDate(row.id, date, text)
      if (dialogue.kind === "paid" && row) return api.markRenewalPaid(row.id, { paid_date: date, amount: amount ? Number(amount) : null, currency: currency || null, reference: reference || null, notes: text || null })
      if (dialogue.kind === "undo" && row) return api.markRenewalUnpaid(row.id, text)
      if (dialogue.kind === "decision" && row) return api.recordRenewalDecision(row.id, decision, text)
      return api.addRenewal(projectId, { renewal_year: Number(year), due_date: date })
    },
    onSuccess: () => { toast.success("Saved."); onChanged() },
    onError: (e: Error) => toast.error(e.message),
  })

  const titles = { due: "Set the due date", paid: "Record payment", undo: "Undo payment", decision: "Client instruction", add: "Add a renewal year" } as const
  const needsReason = dialogue.kind === "due" || dialogue.kind === "undo"
  const valid = dialogue.kind === "decision" ? true : dialogue.kind === "add" ? !!year && !!date
    : needsReason ? !!date && text.trim().length >= 3 && (dialogue.kind === "undo" || !!date) : !!date

  return (
    <>
      <DialogHeader>
        <DialogTitle>{titles[dialogue.kind]}{row ? `: ${row.label}` : ""}</DialogTitle>
        <DialogDescription>
          {dialogue.kind === "due" && "A date set by hand is locked: automatic calculation will not change it. Use the unlock button to go back to the calculated date."}
          {dialogue.kind === "paid" && "Records this year as paid to the office. The linked quote or invoice is settled and the case, dashboard and Pending Payments update."}
          {dialogue.kind === "undo" && "Sets this year back to unpaid. The reason is kept in the audit log."}
          {dialogue.kind === "decision" && "What the client has told us about this renewal. Do not renew stops the reminders."}
          {dialogue.kind === "add" && "For a year the schedule does not have yet. The date is locked as a manual date."}
        </DialogDescription>
      </DialogHeader>
      <div className="space-y-3">
        {dialogue.kind === "add" && (validYears ? (
          <label className="block text-xs font-medium">Renewal year (only the years this office charges)
            <select value={year} onChange={(e) => setYear(e.target.value)} className="mt-1 h-9 w-full rounded-md border border-border bg-background px-2 text-sm">
              <option value="">Choose a year…</option>
              {validYears.map((y) => <option key={y} value={y}>Year {y}{existingYears.includes(y) ? " (already on the schedule: re-dates it)" : ""}</option>)}
            </select>
          </label>
        ) : <TextField label="Renewal year (no rule on file for this office: type the year)" type="number" value={year} onChange={setYear} />)}
        {(dialogue.kind === "due" || dialogue.kind === "add") && <TextField label="Due date" type="date" value={date} onChange={setDate} />}
        {dialogue.kind === "paid" && (
          <>
            <TextField label="Payment date" type="date" value={date} onChange={setDate} />
            <div className="grid grid-cols-3 gap-2">
              <div className="col-span-2"><TextField label="Amount paid" type="number" value={amount} onChange={setAmount} /></div>
              <TextField label="Currency" value={currency} onChange={(v) => setCurrency(v.toUpperCase().slice(0, 3))} />
            </div>
            <TextField label="Payment reference / receipt no." value={reference} onChange={setReference} />
          </>
        )}
        {dialogue.kind === "decision" && (
          <select className="h-9 w-full rounded-md border border-border bg-background px-2 text-sm" value={decision} onChange={(e) => setDecision(e.target.value as typeof decision)} aria-label="Instruction">
            <option value="renew">Renew</option><option value="lapse">Do not renew (let it lapse)</option><option value="ask">Client wants to discuss first</option>
          </select>
        )}
        {dialogue.kind !== "add" && <TextField label={dialogue.kind === "paid" ? "Notes (optional)" : dialogue.kind === "decision" ? "Note (optional)" : "Reason (required)"} value={text} onChange={setText} />}
      </div>
      <div className="flex justify-end gap-2 pt-2">
        <Button variant="outline" disabled={run.isPending} onClick={onClose}>Cancel</Button>
        <Button disabled={!valid || run.isPending} onClick={() => run.mutate()}>{run.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Save</Button>
      </div>
    </>
  )
}
