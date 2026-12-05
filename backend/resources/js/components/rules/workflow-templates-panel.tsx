import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { ArrowDown, ArrowUp, Check, Copy, Loader2, Pencil, Plus, RefreshCw, Trash2, X } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { api } from "@/lib/api-client"
import type { CodeItem } from "@/lib/service-codes"
import type { LifecycleTemplate, RestageRow, TemplateInput, TemplateStageInput, TemplatesMeta } from "@/types/rules-editor"
import { FormField, NativeSelect, StatusPill } from "./form-bits"

const KEY = ["rules-editor", "templates"]
const blankStage = (): TemplateStageInput => ({ stage_name: "", target_duration_days: null, project_status: "In Progress", advances_on_event_types: [] })

interface Props { userId: number | null; countries: CodeItem[]; services: CodeItem[] }

/** Settings → Rules & Workflows → Workflows: the stages a case goes through, per office and service. */
export function WorkflowTemplatesPanel({ userId, countries, services }: Props) {
  const qc = useQueryClient()
  const [office, setOffice] = useState("")
  const [editing, setEditing] = useState<{ id: number | null; input: TemplateInput } | null>(null)
  const [restage, setRestage] = useState<LifecycleTemplate | null>(null)

  const meta = useQuery<TemplatesMeta>({ queryKey: [...KEY, "meta"], queryFn: () => api.templatesMeta() })
  const list = useQuery<LifecycleTemplate[]>({ queryKey: [...KEY, office], queryFn: () => api.listTemplates(office || undefined) })
  const refresh = () => qc.invalidateQueries({ queryKey: KEY })
  const fail = (e: Error) => toast.error(e.message)

  const save = useMutation({
    mutationFn: (v: { id: number | null; input: TemplateInput }) => (v.id ? api.saveTemplate(v.id, v.input) : api.createTemplate(v.input)),
    onSuccess: () => { toast.success("Saved as a draft. A different admin or partner must approve it."); setEditing(null); refresh() }, onError: fail,
  })
  const [approving, setApproving] = useState<LifecycleTemplate | null>(null)
  const [moveExisting, setMoveExisting] = useState(true)
  const approve = useMutation({
    mutationFn: (v: { id: number; move: boolean }) => api.approveTemplate(v.id, v.move),
    onSuccess: (r) => {
      setApproving(null)
      if (r.moved && r.migration_version && r.project_ids) {
        const version = r.migration_version, ids = r.project_ids
        toast.success(`Approved. ${r.moved} existing case(s) moved onto it; their old stages are saved.`, {
          duration: 30000,
          action: { label: "Undo move", onClick: () => api.restageRevert(version, ids).then((x) => { toast.success(`${x.reverted} case(s) put back.`); refresh() }).catch((e: Error) => toast.error(e.message)) },
        })
      } else {
        toast.success("Approved: new cases use this workflow.")
      }
      refresh()
    },
    onError: fail,
  })
  const remove = useMutation({ mutationFn: (id: number) => api.deleteTemplate(id), onSuccess: () => { toast.success("Draft deleted."); refresh() }, onError: fail })

  const fromTemplate = (t: LifecycleTemplate, asNewVersion: boolean): TemplateInput => ({
    jurisdiction: t.jurisdiction, service_code: t.service_code, name: t.name, notes: t.notes ?? "", parent_template_id: asNewVersion ? t.id : null,
    stages: t.stages.map((s) => ({ ...s, advances_on_event_types: [...s.advances_on_event_types] })),
  })
  const setStage = (i: number, patch: Partial<TemplateStageInput>) => setEditing((e) => e && { ...e, input: { ...e.input, stages: e.input.stages.map((s, j) => (j === i ? { ...s, ...patch } : s)) } })
  const move = (i: number, d: number) => setEditing((e) => {
    if (!e) return e
    const s = [...e.input.stages]
    const j = i + d
    if (j < 0 || j >= s.length) return e
    ;[s[i], s[j]] = [s[j], s[i]]
    return { ...e, input: { ...e.input, stages: s } }
  })

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <FormField label="Office" className="w-32"><NativeSelect value={office} onChange={(e) => setOffice(e.target.value)}><option value="">All</option><option value="*">Other offices</option>{countries.map((c) => <option key={c.code}>{c.code}</option>)}</NativeSelect></FormField>
        <Button className="ml-auto" size="sm" onClick={() => setEditing({ id: null, input: { jurisdiction: office, service_code: "", name: "", notes: "", stages: [{ ...blankStage(), project_status: "Open" }, blankStage()] } })}><Plus className="mr-1 h-4 w-4" />New workflow</Button>
      </div>
      <p className="text-xs text-muted-foreground">
        A workflow is the list of stages a case moves through. New cases at that office and service use the approved workflow. Approving a new version never
        changes existing cases: use “Move cases” to preview and move them (it can be undone). A stage can name the events that complete it, and the case
        status (Open, In Progress, On Hold …) it sets while it is the current stage.
      </p>

      {list.isLoading ? <div className="flex justify-center py-8"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div> : (
        <div className="space-y-2">
          {(list.data ?? []).length === 0 && <p className="rounded-md border border-dashed p-6 text-center text-sm text-muted-foreground">No workflows for this office yet. Cases use the “Other offices” workflow for the service until you add one.</p>}
          {(list.data ?? []).map((t) => (
            <details key={t.id} className="rounded-md border border-border">
              <summary className="flex cursor-pointer flex-wrap items-center gap-2 px-3 py-2 text-sm">
                <span className="font-mono text-xs">{t.jurisdiction === "*" ? "Other offices" : t.jurisdiction} · {t.service_code === "*" ? "any service" : t.service_code}</span>
                <span className="font-medium">{t.name}</span>
                <StatusPill status={t.status} />
                <span className="text-xs text-muted-foreground">{t.stages.length} stages · {t.cases} case{t.cases === 1 ? "" : "s"} · v{t.version}</span>
                <span className="ml-auto flex gap-1" onClick={(e) => e.preventDefault()}>
                  {t.status === "Draft" && <Button variant="ghost" size="icon" className="h-7 w-7" title="Edit" onClick={() => setEditing({ id: t.id, input: fromTemplate(t, false) })}><Pencil className="h-3.5 w-3.5" /></Button>}
                  {t.status === "Draft" && t.created_by !== userId && <Button variant="ghost" size="icon" className="h-7 w-7 text-emerald-600" title="Approve" onClick={() => { setMoveExisting(true); setApproving(t) }}><Check className="h-3.5 w-3.5" /></Button>}
                  {t.status === "Draft" && <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive" title="Delete draft" onClick={() => remove.mutate(t.id)}><Trash2 className="h-3.5 w-3.5" /></Button>}
                  {t.status === "Active" && <Button variant="ghost" size="icon" className="h-7 w-7" title="New version from this" onClick={() => setEditing({ id: null, input: fromTemplate(t, true) })}><Copy className="h-3.5 w-3.5" /></Button>}
                  {t.status === "Active" && t.service_code !== "*" && <Button variant="ghost" size="icon" className="h-7 w-7" title="Move cases onto this workflow" onClick={() => setRestage(t)}><RefreshCw className="h-3.5 w-3.5" /></Button>}
                </span>
              </summary>
              <ol className="space-y-1 border-t border-border px-4 py-2 text-xs">
                {t.stages.map((s, i) => (
                  <li key={i} className="flex flex-wrap gap-2"><span className="w-5 text-muted-foreground">{i + 1}.</span><span className="font-medium">{s.stage_name}</span>
                    {s.project_status && <span className="rounded bg-muted px-1.5">{s.project_status}</span>}
                    {s.advances_on_event_types.length > 0 && <span className="text-muted-foreground">completed by: {s.advances_on_event_types.map((e) => meta.data?.event_types[e] ?? e).join(", ")}</span>}</li>
                ))}
              </ol>
            </details>
          ))}
        </div>
      )}

      {editing && meta.data && (
        <Dialog open onOpenChange={(o) => !o && setEditing(null)}>
          <DialogContent className="max-h-[92vh] max-w-3xl overflow-y-auto">
            <DialogHeader><DialogTitle>{editing.id ? "Edit draft workflow" : "New workflow"}</DialogTitle></DialogHeader>
            <div className="grid grid-cols-3 gap-3">
              <FormField label="Office"><NativeSelect disabled={!!editing.id} value={editing.input.jurisdiction} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, jurisdiction: e.target.value } })}><option value="">Choose…</option><option value="*">Other offices (default)</option>{countries.map((c) => <option key={c.code}>{c.code}</option>)}</NativeSelect></FormField>
              <FormField label="Service"><NativeSelect disabled={!!editing.id} value={editing.input.service_code} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, service_code: e.target.value } })}><option value="">Choose…</option>{services.map((s) => <option key={s.code} value={s.code}>{s.code} – {s.label}</option>)}</NativeSelect></FormField>
              <FormField label="Name"><Input value={editing.input.name} onChange={(e) => setEditing({ ...editing, input: { ...editing.input, name: e.target.value } })} /></FormField>
            </div>
            <div className="space-y-2">
              {editing.input.stages.map((s, i) => (
                <div key={i} className="rounded-md border border-border p-2">
                  <div className="flex items-center gap-2">
                    <span className="w-5 text-xs text-muted-foreground">{i + 1}.</span>
                    <Input className="h-8" placeholder="Stage name" value={s.stage_name} onChange={(e) => setStage(i, { stage_name: e.target.value })} />
                    <NativeSelect className="h-8 w-36" value={s.project_status ?? ""} onChange={(e) => setStage(i, { project_status: e.target.value || null })}><option value="">No status</option>{meta.data.statuses.map((x) => <option key={x}>{x}</option>)}</NativeSelect>
                    <Button variant="ghost" size="icon" className="h-7 w-7" onClick={() => move(i, -1)}><ArrowUp className="h-3.5 w-3.5" /></Button>
                    <Button variant="ghost" size="icon" className="h-7 w-7" onClick={() => move(i, 1)}><ArrowDown className="h-3.5 w-3.5" /></Button>
                    <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive" onClick={() => setEditing({ ...editing, input: { ...editing.input, stages: editing.input.stages.filter((_, j) => j !== i) } })}><X className="h-3.5 w-3.5" /></Button>
                  </div>
                  <div className="mt-1.5 flex flex-wrap items-center gap-1 pl-7">
                    {s.advances_on_event_types.map((ev) => (
                      <span key={ev} className="inline-flex items-center gap-1 rounded bg-muted px-1.5 py-0.5 text-[11px]">{meta.data!.event_types[ev] ?? ev}<button type="button" onClick={() => setStage(i, { advances_on_event_types: s.advances_on_event_types.filter((x) => x !== ev) })}><X className="h-3 w-3" /></button></span>
                    ))}
                    <NativeSelect className="h-7 w-56 text-xs" value="" onChange={(e) => e.target.value && setStage(i, { advances_on_event_types: [...s.advances_on_event_types, e.target.value] })}>
                      <option value="">+ completed when this event is recorded…</option>
                      {Object.entries(meta.data!.event_types).filter(([k]) => !s.advances_on_event_types.includes(k)).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </NativeSelect>
                  </div>
                </div>
              ))}
              <Button variant="outline" size="sm" onClick={() => setEditing({ ...editing, input: { ...editing.input, stages: [...editing.input.stages, blankStage()] } })}><Plus className="mr-1 h-4 w-4" />Add stage</Button>
            </div>
            <DialogFooter>
              <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
              <Button disabled={save.isPending || !editing.input.jurisdiction || !editing.input.service_code || !editing.input.name || editing.input.stages.some((s) => !s.stage_name.trim())} onClick={() => save.mutate(editing)}>
                {save.isPending && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Save draft</Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}

      {approving && (
        <Dialog open onOpenChange={(o) => !o && setApproving(null)}>
          <DialogContent className="max-w-lg">
            <DialogHeader><DialogTitle>Approve “{approving.name}”</DialogTitle></DialogHeader>
            <div className="space-y-3 text-sm">
              <p>New cases at {approving.jurisdiction === "*" ? "other offices" : approving.jurisdiction} · {approving.service_code === "*" ? "any service" : approving.service_code} will use this workflow, and the workflow it replaces is retired.</p>
              {approving.jurisdiction !== "*" && approving.service_code !== "*" && (
                <label className="flex items-start gap-2 rounded-md border border-border p-3">
                  <input type="checkbox" className="mt-1" checked={moveExisting} onChange={(e) => setMoveExisting(e.target.checked)} />
                  <span>Also move the existing open cases at this office and service onto it. Progress is carried over by the share of stages completed, finished cases are left as they are, and the whole move can be undone.</span>
                </label>
              )}
            </div>
            <DialogFooter>
              <Button variant="outline" onClick={() => setApproving(null)}>Cancel</Button>
              <Button disabled={approve.isPending} onClick={() => approve.mutate({ id: approving.id, move: moveExisting && approving.jurisdiction !== "*" && approving.service_code !== "*" })}>Approve</Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
      {restage && <RestageDialog template={restage} onClose={() => { setRestage(null); refresh() }} />}
    </div>
  )
}

function RestageDialog({ template, onClose }: { template: LifecycleTemplate; onClose: () => void }) {
  const preview = useQuery<RestageRow[]>({ queryKey: ["rules-editor", "restage", template.id], queryFn: () => api.restagePreview(template.id) })
  const [picked, setPicked] = useState<Set<number> | null>(null)
  const [done, setDone] = useState<{ version: string; ids: number[]; moved: number } | null>(null)
  const rows = preview.data ?? []
  const selected = picked ?? new Set(rows.map((r) => r.project_id))
  const run = useMutation({
    mutationFn: () => api.restageApply(template.id, [...selected]),
    onSuccess: (r) => setDone({ version: r.migration_version, ids: [...selected], moved: r.moved }), onError: (e: Error) => toast.error(e.message),
  })
  const undo = useMutation({
    mutationFn: () => api.restageRevert(done!.version, done!.ids),
    onSuccess: (r) => { toast.success(`${r.reverted} case(s) put back.`); setDone(null); preview.refetch() }, onError: (e: Error) => toast.error(e.message),
  })

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[88vh] max-w-3xl overflow-y-auto">
        <DialogHeader><DialogTitle>Move cases onto “{template.name}”</DialogTitle></DialogHeader>
        {done ? (
          <div className="space-y-3 text-sm">
            <p>{done.moved} case(s) moved. Their old stages are saved, so this can be undone.</p>
            <Button variant="outline" disabled={undo.isPending} onClick={() => undo.mutate()}>Undo this move</Button>
          </div>
        ) : preview.isLoading ? <Loader2 className="mx-auto h-5 w-5 animate-spin text-gold" /> : rows.length === 0 ? (
          <p className="py-6 text-center text-sm text-muted-foreground">Every case at {template.jurisdiction} · {template.service_code} is already on this workflow.</p>
        ) : (
          <>
            <p className="text-xs text-muted-foreground">Progress is carried over by the share of stages completed. Tick the cases to move.</p>
            <table className="w-full text-xs">
              <thead className="text-left text-muted-foreground"><tr><th className="w-6" /><th>Case</th><th>Status</th><th>From</th><th>Completed stages</th></tr></thead>
              <tbody className="divide-y divide-border">
                {rows.map((r) => (
                  <tr key={r.project_id}>
                    <td><input type="checkbox" checked={selected.has(r.project_id)} onChange={(e) => { const n = new Set(selected); if (e.target.checked) n.add(r.project_id); else n.delete(r.project_id); setPicked(n) }} /></td>
                    <td className="py-1 font-mono">{r.docket_number}</td><td>{r.status}</td><td className="text-muted-foreground">{r.from ?? "—"}</td><td>{r.old_completed} → {r.new_completed}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <DialogFooter><Button disabled={run.isPending || selected.size === 0} onClick={() => run.mutate()}>{run.isPending && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Move {selected.size} case(s)</Button></DialogFooter>
          </>
        )}
      </DialogContent>
    </Dialog>
  )
}
