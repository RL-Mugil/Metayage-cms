import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { Calculator, Check, Copy, Loader2, Pencil, Plus, Trash2, Undo2 } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Textarea } from "@/components/ui/textarea"
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { api } from "@/lib/api-client"
import type { CodeItem } from "@/lib/service-codes"
import type { BuiltinRule, DeadlineRule, DeadlineRuleInput, RuleSimulation, RulesMeta } from "@/types/rules-editor"
import { FormField, NativeSelect, StatusPill, today } from "./form-bits"

const KEY = ["rules-editor", "rules"]

const blank = (office = "", service: string | null = null): DeadlineRuleInput => ({
  jurisdiction: office, service_code: service, event_type: "granted", title: "", legal_basis: "", anchor_field: "event_date", offset_unit: "months", offset_value: 3,
  adjust_rule: "none", outer_offset_value: null, outer_offset_unit: null, risk_level: "High", suppress_builtin: false, effective_from: today(), effective_to: null, notes: "",
})

const toInput = (r: DeadlineRule): DeadlineRuleInput => ({
  jurisdiction: r.jurisdiction, service_code: r.service_code, event_type: r.event_type, title: r.title, legal_basis: r.legal_basis ?? "", anchor_field: r.anchor_field,
  offset_unit: r.offset_unit, offset_value: r.offset_value, adjust_rule: r.adjust_rule || "none", outer_offset_value: r.outer_offset_value, outer_offset_unit: r.outer_offset_unit,
  risk_level: r.risk_level || "High", suppress_builtin: r.suppress_builtin, effective_from: r.effective_from.slice(0, 10), effective_to: r.effective_to ? r.effective_to.slice(0, 10) : null, notes: r.notes ?? "",
})

/** Plain calendar arithmetic for the example line under the rule sentence (the server does the real calculation). */
function exampleResult(date: string, n: number, unit: string): string {
  const d = new Date(date + "T00:00:00")
  if (isNaN(d.getTime())) return "—"
  const u = unit.toLowerCase()
  if (u.startsWith("day")) d.setDate(d.getDate() + n)
  else if (u.startsWith("week")) d.setDate(d.getDate() + n * 7)
  else if (u.startsWith("month")) { const day = d.getDate(); d.setDate(1); d.setMonth(d.getMonth() + n); d.setDate(Math.min(day, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate())) }
  else if (u.startsWith("year")) { const day = d.getDate(); d.setDate(1); d.setFullYear(d.getFullYear() + n); d.setDate(Math.min(day, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate())) }
  return d.toLocaleDateString("en-GB", { day: "numeric", month: "long", year: "numeric" })
}

interface Props { userId: number | null; countries: CodeItem[]; services: CodeItem[] }

/** Settings → Rules & Workflows → Deadline rules: per office and service, drafted here and approved by a second person. */
export function DeadlineRulesPanel({ userId, countries, services }: Props) {
  const qc = useQueryClient()
  const [office, setOffice] = useState("")
  const [service, setService] = useState("")
  const [editing, setEditing] = useState<{ id: number | null; input: DeadlineRuleInput } | null>(null)
  const [builtinOffice, setBuiltinOffice] = useState<string | null>(null)
  const [more, setMore] = useState(false)
  const [exampleDate, setExampleDate] = useState(today())
  const [sim, setSim] = useState<{ rule: DeadlineRule; date: string; result: RuleSimulation | null } | null>(null)

  const meta = useQuery<RulesMeta>({ queryKey: ["rules-editor", "meta"], queryFn: () => api.rulesMeta() })
  const rules = useQuery<DeadlineRule[]>({ queryKey: [...KEY, office, service], queryFn: () => api.listDeadlineRules({ office, service }) })
  const refresh = () => qc.invalidateQueries({ queryKey: KEY })
  const fail = (e: Error) => toast.error(e.message)

  const save = useMutation({
    mutationFn: (v: { id: number | null; input: DeadlineRuleInput }) => (v.id ? api.saveDeadlineRule(v.id, v.input) : api.createDeadlineRule(v.input)),
    onSuccess: () => { toast.success("Saved as a draft. A different admin or partner must approve it before it is used."); setEditing(null); refresh() },
    onError: fail,
  })
  const status = useMutation({ mutationFn: (v: { id: number; status: "Approved" | "Retired" }) => api.setDeadlineRuleStatus(v.id, v.status), onSuccess: () => { toast.success("Updated."); refresh() }, onError: fail })
  const remove = useMutation({ mutationFn: (id: number) => api.deleteDeadlineRule(id), onSuccess: () => { toast.success("Draft deleted."); refresh() }, onError: fail })
  const copy = useMutation({
    mutationFn: (r: DeadlineRule) => api.copyDeadlineRule(r.id, `${r.version}.${Date.now().toString().slice(-4)}`, today()),
    onSuccess: () => { toast.success("A draft copy was created."); refresh() }, onError: fail,
  })

  const set = <K extends keyof DeadlineRuleInput>(k: K, v: DeadlineRuleInput[K]) => setEditing((e) => (e ? { ...e, input: { ...e.input, [k]: v } } : e))
  const offices = countries.map((c) => c.code)

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <FormField label="Office" className="w-32">
          <NativeSelect value={office} onChange={(e) => setOffice(e.target.value)}><option value="">All</option>{offices.map((o) => <option key={o}>{o}</option>)}</NativeSelect>
        </FormField>
        <FormField label="Service" className="w-40">
          <NativeSelect value={service} onChange={(e) => setService(e.target.value)}><option value="">All</option>{services.map((s) => <option key={s.code}>{s.code}</option>)}</NativeSelect>
        </FormField>
        <div className="ml-auto flex gap-2">
          <Button variant="outline" size="sm" onClick={() => setBuiltinOffice(office || "IN")}>Built-in rules</Button>
          <Button size="sm" onClick={() => { setMore(false); setEditing({ id: null, input: blank(office, service || null) }) }}><Plus className="mr-1 h-4 w-4" />New rule</Button>
        </div>
      </div>
      <p className="text-xs text-muted-foreground">
        An approved rule creates its deadline when the event is recorded on a case of that office (and service, if set). A rule with the same title as a built-in
        deadline replaces it; "switch off the built-in" removes it without adding one. Drafts do nothing until a different admin or partner approves them.
      </p>

      {rules.isLoading ? <div className="flex justify-center py-8"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div> : (
        <div className="overflow-x-auto rounded-md border border-border">
          <table className="w-full text-xs">
            <thead className="bg-muted/30 text-left text-muted-foreground">
              <tr><th className="px-3 py-2">Office / service</th><th className="px-3 py-2">When this happens</th><th className="px-3 py-2">Deadline</th><th className="px-3 py-2">Date rule</th><th className="px-3 py-2">Status</th><th className="px-3 py-2" /></tr>
            </thead>
            <tbody className="divide-y divide-border">
              {(rules.data ?? []).length === 0 && <tr><td colSpan={6} className="px-3 py-6 text-center text-muted-foreground">No rules yet. Create one with “New rule”.</td></tr>}
              {(rules.data ?? []).map((r) => (
                <tr key={r.id}>
                  <td className="px-3 py-2 font-mono">{r.jurisdiction} · {r.service_code ?? "all services"}</td>
                  <td className="px-3 py-2">{meta.data?.event_types[r.event_type] ?? r.event_type}</td>
                  <td className="px-3 py-2"><span className="font-medium">{r.suppress_builtin ? "Switch off: " : ""}{r.title}</span><div className="text-muted-foreground">{r.legal_basis}</div>{r.notes && <div className="mt-1 rounded bg-muted/40 px-2 py-1">Note: {r.notes}</div>}</td>
                  <td className="px-3 py-2">{r.offset_value} {r.offset_unit} after {(meta.data?.anchors[r.anchor_field] ?? r.anchor_field).toLowerCase()}{r.adjust_rule !== "none" && <div className="text-muted-foreground">{meta.data?.adjustments[r.adjust_rule]}</div>}{r.outer_offset_value !== null && <div className="text-muted-foreground">outer limit {r.outer_offset_value} {r.outer_offset_unit ?? r.offset_unit}</div>}</td>
                  <td className="px-3 py-2"><StatusPill status={r.status} /><div className="mt-0.5 text-muted-foreground">v{r.version}</div></td>
                  <td className="px-3 py-2">
                    <div className="flex flex-wrap justify-end gap-1">
                      <Button variant="ghost" size="icon" className="h-7 w-7" title="Test the dates" onClick={() => setSim({ rule: r, date: today(), result: null })}><Calculator className="h-3.5 w-3.5" /></Button>
                      {r.status === "Draft" && <Button variant="ghost" size="icon" className="h-7 w-7" title="Edit" onClick={() => { setMore(false); setEditing({ id: r.id, input: toInput(r) }) }}><Pencil className="h-3.5 w-3.5" /></Button>}
                      {r.status === "Draft" && r.created_by !== userId && <Button variant="ghost" size="icon" className="h-7 w-7 text-emerald-600" title="Approve" onClick={() => status.mutate({ id: r.id, status: "Approved" })}><Check className="h-3.5 w-3.5" /></Button>}
                      {r.status === "Draft" && <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive" title="Delete draft" onClick={() => remove.mutate(r.id)}><Trash2 className="h-3.5 w-3.5" /></Button>}
                      {r.status === "Approved" && <Button variant="ghost" size="icon" className="h-7 w-7" title="Copy as a new version" onClick={() => copy.mutate(r)}><Copy className="h-3.5 w-3.5" /></Button>}
                      {r.status === "Approved" && <Button variant="ghost" size="icon" className="h-7 w-7 text-amber-600" title="Retire" onClick={() => status.mutate({ id: r.id, status: "Retired" })}><Undo2 className="h-3.5 w-3.5" /></Button>}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {editing && meta.data && (
        <Dialog open onOpenChange={(o) => !o && setEditing(null)}>
          <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
            <DialogHeader><DialogTitle>{editing.id ? "Edit draft deadline rule" : "Add a deadline rule"}</DialogTitle></DialogHeader>
            <p className="text-xs text-muted-foreground">Fill in the sentence below. When the event is recorded on a case, the portal will create this deadline for you. Nothing is used until a second admin or partner approves it.</p>
            <div className="space-y-3 rounded-lg border border-border bg-muted/20 p-3 text-sm">
              <div className="flex flex-wrap items-center gap-2">
                <span>When</span>
                <NativeSelect className="w-56" value={editing.input.event_type} onChange={(e) => set("event_type", e.target.value)}>{Object.entries(meta.data.event_types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</NativeSelect>
                <span>is recorded on</span>
                <NativeSelect className="w-28" value={editing.input.jurisdiction} onChange={(e) => set("jurisdiction", e.target.value)}><option value="">Office…</option>{offices.map((o) => <option key={o}>{o}</option>)}</NativeSelect>
                <NativeSelect className="w-44" value={editing.input.service_code ?? ""} onChange={(e) => set("service_code", e.target.value || null)}><option value="">any service</option>{services.map((s) => <option key={s.code} value={s.code}>{s.code} – {s.label}</option>)}</NativeSelect>
                <span>cases,</span>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <span>create the deadline</span>
                <Input className="w-80" value={editing.input.title} onChange={(e) => set("title", e.target.value)} placeholder="e.g. File response to examination report" />
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <span>due</span>
                <Input className="w-20" type="number" min={0} value={editing.input.offset_value} onChange={(e) => set("offset_value", Number(e.target.value))} />
                <NativeSelect className="w-28" value={editing.input.offset_unit} onChange={(e) => set("offset_unit", e.target.value as DeadlineRuleInput["offset_unit"])}>{meta.data.units.map((u) => <option key={u}>{u}</option>)}</NativeSelect>
                <span>after</span>
                <NativeSelect className="w-52" value={editing.input.anchor_field} onChange={(e) => set("anchor_field", e.target.value)}>{Object.entries(meta.data.anchors).map(([k, v]) => <option key={k} value={k}>{v.toLowerCase()}</option>)}</NativeSelect>
                <span>.</span>
              </div>
              <div className="rounded-md bg-background px-3 py-2 text-xs">
                <span className="text-muted-foreground">Example: if the date it counts from is </span>
                <Input className="mx-1 inline-block h-7 w-36 align-middle text-xs" type="date" value={exampleDate} onChange={(e) => setExampleDate(e.target.value)} />
                <span className="text-muted-foreground"> the deadline will be </span>
                <span className="font-semibold text-gold">{exampleResult(exampleDate, editing.input.offset_value, editing.input.offset_unit)}</span>
              </div>
            </div>
            <FormField label="Legal basis (optional)" hint="The law or rule behind the deadline, e.g. Section 25(1), Patents Act.">
              <Input value={editing.input.legal_basis} onChange={(e) => set("legal_basis", e.target.value)} placeholder="Section / rule / treaty article" />
            </FormField>
            <button type="button" className="text-xs font-medium text-blue-600 hover:underline" onClick={() => setMore((m) => !m)}>{more ? "▾ Hide more options" : "▸ More options (most rules do not need these)"}</button>
            {more && (
              <div className="grid grid-cols-2 gap-3 rounded-lg border border-border p-3">
                <FormField label="If the date is a holiday or weekend" hint="Move the due date to the next or previous working day. Holidays come from the Holidays tab.">
                  <NativeSelect value={editing.input.adjust_rule} onChange={(e) => set("adjust_rule", e.target.value)}>{Object.entries(meta.data.adjustments).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</NativeSelect>
                </FormField>
                <FormField label="How urgent" hint="Shown on the deadline. High and Critical stand out in the calendar.">
                  <NativeSelect value={editing.input.risk_level} onChange={(e) => set("risk_level", e.target.value)}>{meta.data.risk_levels.map((u) => <option key={u}>{u}</option>)}</NativeSelect>
                </FormField>
                <div className="grid grid-cols-2 gap-2">
                  <FormField label="Extended deadline" hint="A later date allowed with a fee, e.g. 3 + 3 months.">
                    <Input type="number" min={0} value={editing.input.outer_offset_value ?? ""} onChange={(e) => set("outer_offset_value", e.target.value === "" ? null : Number(e.target.value))} />
                  </FormField>
                  <FormField label="Unit">
                    <NativeSelect value={editing.input.outer_offset_unit ?? ""} onChange={(e) => set("outer_offset_unit", (e.target.value || null) as DeadlineRuleInput["outer_offset_unit"])}><option value="">Same as above</option>{meta.data.units.map((u) => <option key={u}>{u}</option>)}</NativeSelect>
                  </FormField>
                </div>
                <div className="grid grid-cols-2 gap-2">
                  <FormField label="Starts on" hint="Cases recorded before this date are not affected."><Input type="date" value={editing.input.effective_from} onChange={(e) => set("effective_from", e.target.value)} /></FormField>
                  <FormField label="Ends on (optional)" hint="Leave empty for no end."><Input type="date" value={editing.input.effective_to ?? ""} onChange={(e) => set("effective_to", e.target.value || null)} /></FormField>
                </div>
                <label className="col-span-2 flex items-start gap-2 text-xs"><input className="mt-0.5" type="checkbox" checked={editing.input.suppress_builtin} onChange={(e) => set("suppress_builtin", e.target.checked)} /><span><b>Switch off</b> the built-in deadline with this title instead of adding one. Use this when the portal's built-in rule is wrong for this office.</span></label>
                <FormField label="Notes" className="col-span-2"><Textarea rows={2} value={editing.input.notes} onChange={(e) => set("notes", e.target.value)} /></FormField>
              </div>
            )}
            <DialogFooter className="items-center">
              <span className="mr-auto text-xs text-amber-600">{!editing.input.jurisdiction ? "Choose an office." : !editing.input.title.trim() ? "Type the deadline name." : ""}</span>
              <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
              <Button disabled={save.isPending || !editing.input.jurisdiction || !editing.input.title.trim()} onClick={() => save.mutate(editing)}>{save.isPending && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Save draft</Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}

      {sim && (
        <Dialog open onOpenChange={(o) => !o && setSim(null)}>
          <DialogContent className="max-w-md">
            <DialogHeader><DialogTitle>Test: {sim.rule.title}</DialogTitle></DialogHeader>
            <FormField label="Date the rule counts from"><Input type="date" value={sim.date} onChange={(e) => setSim({ ...sim, date: e.target.value, result: null })} /></FormField>
            {sim.result && (
              <dl className="grid grid-cols-2 gap-1 text-sm">
                <dt className="text-muted-foreground">Statutory date</dt><dd className="font-mono">{sim.result.statutory_due_date}</dd>
                <dt className="text-muted-foreground">Due date (after adjustment)</dt><dd className="font-mono">{sim.result.adjusted_due_date}</dd>
                <dt className="text-muted-foreground">Outer limit</dt><dd className="font-mono">{sim.result.outer_limit_date ?? "—"}</dd>
              </dl>
            )}
            <DialogFooter><Button onClick={async () => { try { setSim({ ...sim, result: await api.simulateDeadlineRule(sim.rule.id, sim.date) }) } catch (e) { fail(e as Error) } }}>Calculate</Button></DialogFooter>
          </DialogContent>
        </Dialog>
      )}

      {builtinOffice && <BuiltinDialog office={builtinOffice} offices={offices} onOffice={setBuiltinOffice} onClose={() => setBuiltinOffice(null)} />}
    </div>
  )
}

function BuiltinDialog({ office, offices, onOffice, onClose }: { office: string; offices: string[]; onOffice: (o: string) => void; onClose: () => void }) {
  const { data, isLoading } = useQuery<BuiltinRule[]>({ queryKey: ["rules-editor", "builtin", office], queryFn: () => api.builtinRules(office) })
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[85vh] max-w-3xl overflow-y-auto">
        <DialogHeader><DialogTitle>Built-in deadline rules</DialogTitle></DialogHeader>
        <div className="flex items-end gap-3">
          <FormField label="Office" className="w-32"><NativeSelect value={office} onChange={(e) => onOffice(e.target.value)}>{offices.map((o) => <option key={o}>{o}</option>)}</NativeSelect></FormField>
          <p className="text-xs text-muted-foreground">Written into the software for India and the US. To change one, create a rule with the same title (it replaces the built-in) or switch it off.</p>
        </div>
        {isLoading ? <Loader2 className="mx-auto h-5 w-5 animate-spin text-gold" /> : (data ?? []).length === 0 ? <p className="py-4 text-center text-sm text-muted-foreground">No built-in rules for {office}.</p> : (
          <table className="w-full text-xs">
            <thead className="text-left text-muted-foreground"><tr><th className="py-1 pr-2">Event</th><th className="pr-2">Deadline</th><th className="pr-2">Days after event</th><th>Basis</th></tr></thead>
            <tbody className="divide-y divide-border">
              {(data ?? []).map((b, i) => <tr key={i}><td className="py-1 pr-2">{b.event}</td><td className="pr-2 font-medium">{b.title}</td><td className="pr-2">{b.days_after_event}{b.outer_days_after_event !== null && ` (to ${b.outer_days_after_event})`}</td><td className="text-muted-foreground">{b.legal_basis}{b.note && <div className="mt-1 rounded bg-muted/40 px-2 py-1 text-foreground">Note: {b.note}</div>}</td></tr>)}
            </tbody>
          </table>
        )}
      </DialogContent>
    </Dialog>
  )
}
