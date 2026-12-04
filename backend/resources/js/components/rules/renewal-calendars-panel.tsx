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
import type { CalendarSimulationRow, RenewalCalendarInput, RenewalCalendarRow } from "@/types/rules-editor"
import { FormField, NativeSelect, StatusPill, today } from "./form-bits"

const KEY = ["rules-editor", "calendars"]
const blank: RenewalCalendarInput = { first_year: 4, last_year: 20, early_months: 3, grace_months: 6, due_rule: null, stop_at_grant: false, source: "" }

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
  const regen = useMutation({
    mutationFn: async (c: RenewalCalendarRow) => {
      const dry = await api.regenerateCalendar(c.id, true)
      if (!window.confirm(`Re-date the unpaid future renewal rows of ${dry.applications} application(s) at ${c.office} to this calendar? Paid rows are not touched.`)) return null
      return api.regenerateCalendar(c.id, false)
    },
    onSuccess: (r) => r && toast.success(`${r.applications} application(s) updated.`), onError: fail,
  })

  const edit = (c: RenewalCalendarRow) => setEditing({ id: c.id, office: c.office, input: { first_year: c.first_year, last_year: c.last_year, early_months: c.early_months, grace_months: c.grace_months, due_rule: c.due_rule, stop_at_grant: c.stop_at_grant, source: c.source ?? "", ...(c.pending_changes ?? {}) } })
  const used = new Set((list.data ?? []).map((c) => c.office))

  return (
    <div className="space-y-4">
      <div className="flex items-start gap-3">
        <p className="text-xs text-muted-foreground">
          India and the US have their own built-in schedules. For every other office, the fee for year N is due on the Nth anniversary of the filing date
          (or of the renewal base date set on the application). A change waits for a different admin or partner to approve it, and never alters rows already marked paid.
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
                  <td>{c.due_rule === "month_end" ? "end of anniversary month" : "on the anniversary"}{c.stop_at_grant ? ", stops at grant" : ""}</td>
                  <td><StatusPill status={c.status} /></td>
                  <td className="px-2"><div className="flex justify-end gap-1">
                    <Button variant="ghost" size="icon" className="h-7 w-7" title="Test with a filing date" onClick={() => setSim({ cal: c, date: today(), rows: [] })}><Calculator className="h-3.5 w-3.5" /></Button>
                    <Button variant="ghost" size="icon" className="h-7 w-7" title="Edit" onClick={() => edit(c)}><Pencil className="h-3.5 w-3.5" /></Button>
                    {c.status !== "Approved" && c.pending_by !== userId && <Button variant="ghost" size="icon" className="h-7 w-7 text-emerald-600" title="Approve" onClick={() => approve.mutate(c.id)}><Check className="h-3.5 w-3.5" /></Button>}
                    {c.status !== "Approved" && <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive" title="Discard" onClick={() => discard.mutate(c.id)}><Trash2 className="h-3.5 w-3.5" /></Button>}
                    {c.status !== "Draft" && <Button variant="ghost" size="icon" className="h-7 w-7" title="Re-date unpaid rows of open cases" onClick={() => regen.mutate(c)}><RefreshCw className="h-3.5 w-3.5" /></Button>}
                  </div></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {editing && (
        <Dialog open onOpenChange={(o) => !o && setEditing(null)}>
          <DialogContent className="max-w-lg">
            <DialogHeader><DialogTitle>{editing.id ? `Renewal calendar: ${editing.office}` : "New renewal calendar"}</DialogTitle></DialogHeader>
            <div className="grid grid-cols-2 gap-3">
              {!editing.id && <FormField label="Office" className="col-span-2"><NativeSelect value={editing.office} onChange={(e) => setEditing({ ...editing, office: e.target.value })}><option value="">Choose…</option>{countries.filter((c) => !used.has(c.code) && c.code !== "IN" && c.code !== "US").map((c) => <option key={c.code}>{c.code}</option>)}</NativeSelect></FormField>}
              <FormField label="First fee year"><Input type="number" min={1} value={editing.input.first_year} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, first_year: Number(e.target.value) } })} /></FormField>
              <FormField label="Last fee year"><Input type="number" min={1} value={editing.input.last_year} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, last_year: Number(e.target.value) } })} /></FormField>
              <FormField label="Can be paid early (months)"><Input type="number" min={0} value={editing.input.early_months} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, early_months: Number(e.target.value) } })} /></FormField>
              <FormField label="Late period (months)" hint="Empty if not confirmed"><Input type="number" min={0} value={editing.input.grace_months ?? ""} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, grace_months: e.target.value === "" ? null : Number(e.target.value) } })} /></FormField>
              <FormField label="Due date"><NativeSelect value={editing.input.due_rule ?? ""} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, due_rule: e.target.value || null } })}><option value="">On the anniversary</option><option value="month_end">End of the anniversary month</option></NativeSelect></FormField>
              <label className="flex items-center gap-2 self-end pb-2 text-xs"><input type="checkbox" checked={editing.input.stop_at_grant} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, stop_at_grant: e.target.checked } })} />Fees to this office end at grant</label>
              <FormField label="Source of the rule" className="col-span-2" hint="Cite the office's published rule."><Textarea rows={3} value={editing.input.source} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, source: e.target.value } })} /></FormField>
            </div>
            <DialogFooter><Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button><Button disabled={save.isPending || (!editing.id && !editing.office)} onClick={() => save.mutate(editing)}>Save for approval</Button></DialogFooter>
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
