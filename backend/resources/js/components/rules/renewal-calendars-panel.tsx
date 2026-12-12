import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { Calculator, Check, Loader2, Pencil, Plus, RefreshCw, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Textarea } from "@/components/ui/textarea"
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { api } from "@/lib/api-client"
import type { CodeItem } from "@/lib/service-codes"
import type { CalendarPreview, CalendarSimulationRow, RenewalCalendarInput, RenewalCalendarRow } from "@/types/rules-editor"
import { FormField, NativeSelect, StatusPill, today } from "./form-bits"

const KEY = ["rules-editor", "calendars"]
const blank: RenewalCalendarInput = { first_year: 4, last_year: 20, early_months: 3, grace_months: 6, due_rule: null, stop_at_grant: false, anchor: "filing", starts: "pending", due_offset: 0, source: "", source_url: "" }

/** Settings → Rules & Workflows → Renewal calendars: when annual fees fall due at offices other than India and the US. */
export function RenewalCalendarsPanel({ userId, countries }: { userId: number | null; countries: CodeItem[] }) {
  const qc = useQueryClient()
  const [editing, setEditing] = useState<{ id: number | null; office: string; input: RenewalCalendarInput } | null>(null)
  const [sim, setSim] = useState<{ cal: RenewalCalendarRow; date: string; rows: CalendarSimulationRow[] } | null>(null)
  const list = useQuery<RenewalCalendarRow[]>({ queryKey: KEY, queryFn: () => api.listCalendars() })
  const refresh = () => qc.invalidateQueries({ queryKey: KEY })
  const fail = (e: Error) => toast.error(e.message)

  const save = useMutation({
    mutationFn: (v: { id: number | null; office: string; input: RenewalCalendarInput }) => (v.id ? api.saveCalendar(v.id, v.input) : api.createCalendar({ ...v.input, office: v.office })),
    onSuccess: () => { toast.success("Saved. A different admin or partner must approve it."); setEditing(null); refresh() }, onError: fail,
  })
  const approve = useMutation({ mutationFn: (id: number) => api.approveCalendar(id), onSuccess: () => { toast.success("Approved."); refresh() }, onError: fail })
  const discard = useMutation({ mutationFn: (id: number) => api.discardCalendar(id), onSuccess: () => { toast.success("Discarded."); refresh() }, onError: fail })
  const [changes, setChanges] = useState<{ cal: RenewalCalendarRow; data: CalendarPreview } | null>(null)
  const preview = useMutation({ mutationFn: async (c: RenewalCalendarRow) => ({ cal: c, data: await api.previewCalendar(c.id) }), onSuccess: setChanges, onError: fail })
  const regen = useMutation({
    mutationFn: (c: RenewalCalendarRow) => api.regenerateCalendar(c.id, false),
    onSuccess: (r) => { toast.success(`${r.applications} application(s) updated.`); setChanges(null) }, onError: fail,
  })

  const edit = (c: RenewalCalendarRow) => setEditing({ id: c.id, office: c.office, input: { first_year: c.first_year, last_year: c.last_year, early_months: c.early_months, grace_months: c.grace_months, due_rule: c.due_rule, stop_at_grant: c.stop_at_grant, anchor: c.anchor ?? "filing", starts: c.starts ?? "pending", due_offset: c.due_offset ?? 0, source: c.source ?? "", source_url: c.source_url ?? "", ...(c.pending_changes ?? {}) } })
  const used = new Set((list.data ?? []).map((c) => c.office))

  return (
    <div className="space-y-4">
      <div className="flex items-start gap-3">
        <p className="text-xs text-muted-foreground">
          The US has its own built-in maintenance schedule. For every other office, the fee for year N is due the chosen number of years after the filing date (or the grant date, or the renewal base date set on the application). A Draft office generates nothing until a second admin approves it. A change waits for a different admin or partner to approve it, and never alters rows already marked paid.
        </p>
        <Button size="sm" className="shrink-0" onClick={() => setEditing({ id: null, office: "", input: blank })}><Plus className="mr-1 h-4 w-4" />Add office</Button>
      </div>
      {list.isLoading ? <Loader2 className="mx-auto h-5 w-5 animate-spin text-gold" /> : (
        <div className="overflow-x-auto rounded-md border border-border">
          <table className="w-full text-xs">
            <thead className="bg-muted/30 text-left text-muted-foreground"><tr><th className="px-3 py-2">Office</th><th>Years</th><th>Pay early</th><th>Late period</th><th>Due</th><th>Status</th><th /></tr></thead>
            <tbody className="divide-y divide-border">
              {(list.data ?? []).map((c) => (
                <tr key={c.id} title={c.source ?? undefined}>
                  <td className="px-3 py-2 font-mono font-medium">{c.office}</td>
                  <td>{c.first_year}–{c.last_year}</td><td>{c.early_months} mo</td><td>{c.grace_months === null ? "not set" : `${c.grace_months} mo`}</td>
                  <td>{c.due_rule === "month_end" ? "end of anniversary month" : "on the anniversary"}{c.anchor === "grant" ? ", from grant" : ""}{c.starts === "grant" ? ", only once granted" : ", also while pending"}{c.stop_at_grant ? ", stops at grant" : ""}</td>
                  <td><StatusPill status={c.status} /></td>
                  <td className="px-2"><div className="flex justify-end gap-1">
                    <Button variant="ghost" size="icon" className="h-7 w-7" title="Test with a filing date" onClick={() => setSim({ cal: c, date: today(), rows: [] })}><Calculator className="h-3.5 w-3.5" /></Button>
                    <Button variant="ghost" size="icon" className="h-7 w-7" title="Edit" onClick={() => edit(c)}><Pencil className="h-3.5 w-3.5" /></Button>
                    {c.status !== "Approved" && c.pending_by !== userId && <Button variant="ghost" size="icon" className="h-7 w-7 text-emerald-600" title="Approve" onClick={() => approve.mutate(c.id)}><Check className="h-3.5 w-3.5" /></Button>}
                    {c.status !== "Approved" && <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive" title="Discard" onClick={() => discard.mutate(c.id)}><Trash2 className="h-3.5 w-3.5" /></Button>}
                    {c.status !== "Draft" && <Button variant="ghost" size="icon" className="h-7 w-7" title="Apply this calendar to existing cases: moves the due dates of renewals not yet paid" onClick={() => preview.mutate(c)}><RefreshCw className="h-3.5 w-3.5" /></Button>}
                  </div></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {editing && (() => {
        const i = editing.input
        const setI = (patch: Partial<RenewalCalendarInput>) => setEditing({ ...editing, input: { ...editing.input, ...patch } })
        const num = (v: string) => (v === "" ? 0 : Number(v))
        const problem = !editing.id && !editing.office ? "Choose the office."
          : !(i.first_year >= 1) ? "Type the first fee year."
          : !(i.last_year >= i.first_year) ? "The last year must not be before the first year."
          : i.early_months < 0 ? "Months cannot be negative." : ""
        return (
        <Dialog open onOpenChange={(o) => !o && setEditing(null)}>
          <DialogContent className="max-h-[90vh] max-w-xl overflow-y-auto">
            <DialogHeader><DialogTitle>{editing.id ? `Renewal fees: ${editing.office}` : "Add a renewal fee calendar"}</DialogTitle></DialogHeader>
            <p className="text-xs text-muted-foreground">Fill in the sentence. The portal then creates each year's renewal row for patents at this office. Nothing is used until a second admin or partner approves it, and rows already marked paid never change.</p>
            <div className="space-y-3 rounded-lg border border-border bg-muted/20 p-3 text-sm">
              <div className="flex flex-wrap items-center gap-2">
                <span>For</span>
                {editing.id ? <b>{editing.office}</b> : (
                  <NativeSelect className="w-64" value={editing.office} onChange={(e) => setEditing({ ...editing, office: e.target.value })}>
                    <option value="">Choose the office…</option>
                    {countries.filter((c) => !used.has(c.code) && c.code !== "US").map((c) => <option key={c.code} value={c.code}>{c.code} – {c.label}</option>)}
                  </NativeSelect>
                )}
                <span>, a renewal fee is due every year from year</span>
                <Input className="w-16" type="number" min={1} value={i.first_year} onChange={(e) => setI({ first_year: num(e.target.value) })} />
                <span>up to year</span>
                <Input className="w-16" type="number" min={1} value={i.last_year} onChange={(e) => setI({ last_year: num(e.target.value) })} />
                <span>, counted from the filing date.</span>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <span>Each fee falls due</span>
                <NativeSelect className="w-64" value={i.due_rule ?? ""} onChange={(e) => setI({ due_rule: e.target.value || null })}>
                  <option value="">on the anniversary of the filing date</option>
                  <option value="month_end">on the last day of the anniversary month</option>
                </NativeSelect>
                <span>.</span>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <span>It can be paid</span>
                <Input className="w-16" type="number" min={0} value={i.early_months} onChange={(e) => setI({ early_months: num(e.target.value) })} />
                <span>months early, and still paid late for</span>
                <Input className="w-16" type="number" min={0} placeholder="?" value={i.grace_months ?? ""} onChange={(e) => setI({ grace_months: e.target.value === "" ? null : Number(e.target.value) })} />
                <span>months after the due date (leave empty if the office's late period is not confirmed).</span>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <span>Years are counted from the</span>
                <NativeSelect className="w-40" value={i.anchor ?? "filing"} onChange={(e) => setI({ anchor: e.target.value as "filing" | "grant" })}>
                  <option value="filing">filing date</option><option value="grant">grant date</option>
                </NativeSelect>
                <span>; fees are payable</span>
                <NativeSelect className="w-52" value={i.starts ?? "pending"} onChange={(e) => setI({ starts: e.target.value as "pending" | "grant" })}>
                  <option value="pending">while the application is pending</option><option value="grant">only once granted</option>
                </NativeSelect>
                <span>; the fee for year N is due N minus</span>
                <Input className="w-14" type="number" min={0} max={5} value={i.due_offset ?? 0} onChange={(e) => setI({ due_offset: num(e.target.value) })} />
                <span>year(s) after that date (India: 1, because the year 3 fee is due at the end of year 2).</span>
              </div>
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={i.stop_at_grant} onChange={(e) => setI({ stop_at_grant: e.target.checked })} />Fees to this office stop once the patent is granted.</label>
            </div>
            <FormField label="Where this rule comes from (optional)" hint="Cite the office's published rule or fee schedule, so the next person can check it.">
              <Textarea rows={2} value={i.source} onChange={(e) => setI({ source: e.target.value })} />
            </FormField>
            <DialogFooter className="items-center">
              <span className="mr-auto text-xs text-amber-600">{problem}</span>
              <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
              <Button disabled={save.isPending || !!problem} onClick={() => save.mutate(editing)}>Save for approval</Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
        )
      })()}

      {changes && (
        <Dialog open onOpenChange={(o) => !o && setChanges(null)}>
          <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
            <DialogHeader><DialogTitle>Changes to {changes.cal.office} renewal dates</DialogTitle></DialogHeader>
            <p className="text-xs text-muted-foreground">
              {changes.data.count === 0 ? "No unpaid row would move." : `${changes.data.count} unpaid row(s) would move to this calendar. Rows already paid, invoiced or dated by hand are not touched.`}
              {changes.data.past > 0 && ` ${changes.data.past} would fall in the past: the portal never rewrites past dates, so those stay as they are and need your decision.`}
            </p>
            {changes.data.rows.length > 0 && (
              <table className="w-full text-xs"><thead className="text-left text-muted-foreground"><tr><th>Case</th><th>Year</th><th>Now</th><th>New</th><th /></tr></thead>
                <tbody>{changes.data.rows.map((r, i) => <tr key={i} className={r.new_is_past ? "text-amber-600" : ""}><td className="font-mono">{r.docket ?? "—"}</td><td>{r.year}</td><td className="font-mono">{r.current_due ?? "—"}</td><td className="font-mono">{r.new_due}</td><td>{r.new_is_past ? "past: not applied" : ""}</td></tr>)}</tbody></table>
            )}
            <DialogFooter>
              <Button variant="outline" onClick={() => setChanges(null)}>Cancel</Button>
              <Button disabled={regen.isPending || changes.data.count === changes.data.past} onClick={() => regen.mutate(changes.cal)}>Apply to {changes.data.count - changes.data.past} row(s)</Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}

      {sim && (
        <Dialog open onOpenChange={(o) => !o && setSim(null)}>
          <DialogContent className="max-w-lg">
            <DialogHeader><DialogTitle>Test {sim.cal.office} calendar{sim.cal.pending_changes ? " (with the pending change)" : ""}</DialogTitle></DialogHeader>
            <FormField label="Filing date"><Input type="date" value={sim.date} onChange={(e) => setSim({ ...sim, date: e.target.value, rows: [] })} /></FormField>
            {sim.rows.length > 0 && (
              <table className="w-full text-xs"><thead className="text-left text-muted-foreground"><tr><th>Year</th><th>Window opens</th><th>Due</th><th>Late period ends</th></tr></thead>
                <tbody>{sim.rows.map((r) => <tr key={r.year}><td>{r.year}</td><td className="font-mono">{r.window_opens_on}</td><td className="font-mono">{r.due_date}</td><td className="font-mono">{r.grace_ends_on ?? "—"}</td></tr>)}</tbody></table>
            )}
            <DialogFooter><Button onClick={async () => { try { setSim({ ...sim, rows: await api.simulateCalendar(sim.cal.id, sim.date) }) } catch (e) { fail(e as Error) } }}>Calculate</Button></DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </div>
  )
}
