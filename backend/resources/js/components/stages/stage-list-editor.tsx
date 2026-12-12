import { useEffect, useMemo, useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { ArrowDown, ArrowUp, ChevronDown, ChevronRight, Loader2, Plus, X } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { api } from "@/lib/api-client"
import type { StageListInfo, StageListRow } from "@/types/rules-editor"

interface Row {
  key: number
  name: string
  from: string | null
  status: string | null
  project_status: string | null
  requires_document: string | null
  pending_action: string | null
  owner: string | null
  requires_mark_image: boolean
  advances_on_event_types: string[]
  optionsChanged: boolean
}

const STATUS_WORD: Record<string, string> = { Completed: "Done", "In Progress": "Current", Pending: "Not started" }

interface Props {
  projectId: number
  onClose: () => void
  /** Called after a save or an undo, with this case's new stage names. */
  onChanged: (stageNames: string[]) => void
}

/**
 * "Add or change stages": the case's stage list as a plain numbered list. Type a name, move it, remove it. Saving asks one
 * question: only this case, or every open case of the same office and service.
 */
export function StageListEditor({ projectId, onClose, onChanged }: Props) {
  const qc = useQueryClient()
  const refreshEverywhere = () => { qc.invalidateQueries({ queryKey: ["rules-editor"] }); qc.invalidateQueries({ queryKey: ["stage-list"] }) }
  const info = useQuery<StageListInfo>({ queryKey: ["stage-list", projectId], queryFn: () => api.getStageList(projectId), staleTime: 0, gcTime: 0 })
  const [rows, setRows] = useState<Row[] | null>(null)
  const [step, setStep] = useState<"edit" | "scope">("edit")
  const [saving, setSaving] = useState(false)
  const [open, setOpen] = useState<number | null>(null)
  const nextKey = useMemo(() => ({ n: 1000 }), [])

  useEffect(() => {
    if (info.data && !rows) {
      setRows(info.data.stages.map((s, i) => ({ key: i, name: s.name, from: s.name, status: s.status, project_status: s.project_status, requires_document: s.requires_document, pending_action: s.pending_action, owner: s.owner, requires_mark_image: !!s.requires_mark_image, advances_on_event_types: s.advances_on_event_types, optionsChanged: false })))
    }
  }, [info.data, rows])

  const data = info.data
  const label = data ? `${data.office ?? ""} · ${data.service ?? ""}` : ""
  const list = rows ?? []
  const names = list.map((r) => r.name.trim())
  const dupIndex = names.findIndex((n, i) => n !== "" && names.findIndex((m) => m.toLowerCase() === n.toLowerCase()) !== i)
  const duplicate = dupIndex >= 0
  const empty = names.some((n) => n === "")
  const changed = !!data && (list.length !== data.stages.length || list.some((r, i) => r.from === null || r.name.trim() !== data.stages[i]?.name || r.from !== data.stages[i]?.name || r.optionsChanged))
  const problem = list.length === 0 ? "Add at least one stage." : empty ? "Every stage needs a name." : duplicate ? `Stage ${dupIndex + 1} has the same name as an earlier stage.` : !changed ? "Nothing changed yet." : ""

  const update = (key: number, patch: Partial<Row>) => setRows((cur) => (cur ?? []).map((r) => (r.key === key ? { ...r, ...patch } : r)))
  const move = (i: number, d: number) => setRows((cur) => {
    const s = [...(cur ?? [])]
    const j = i + d
    if (j < 0 || j >= s.length) return s
    ;[s[i], s[j]] = [s[j], s[i]]
    return s
  })
  const insertAt = (i: number) => {
    const key = nextKey.n++
    setRows((cur) => { const s = [...(cur ?? [])]; s.splice(i, 0, { key, name: "", from: null, status: null, project_status: null, requires_document: null, pending_action: null, owner: null, requires_mark_image: false, advances_on_event_types: [], optionsChanged: false }); return s })
    setOpen(null)
    setTimeout(() => document.getElementById(`stage-input-${key}`)?.focus(), 30)
  }
  const remove = (r: Row) => {
    const n = r.from ? data?.on_stage[r.from] ?? 0 : 0
    if (n > 0 && !window.confirm(`${n} case${n === 1 ? " is" : "s are"} on “${r.from}” right now. If you remove it, ${n === 1 ? "that case moves" : "they move"} to the next stage. Remove it?`)) return
    setRows((cur) => (cur ?? []).filter((x) => x.key !== r.key))
  }

  const save = async (scope: "case" | "all") => {
    setSaving(true)
    try {
      const payload: StageListRow[] = list.map((r) => ({
        name: r.name.trim(), from: r.from,
        ...(r.optionsChanged ? { project_status: r.project_status, requires_document: r.requires_document, pending_action: r.pending_action, owner: r.owner, requires_mark_image: r.requires_mark_image, advances_on_event_types: r.advances_on_event_types } : {}),
      }))
      const res = await api.saveStageList(projectId, scope, payload)
      onChanged(res.stage_names)
      refreshEverywhere()
      toast.success(scope === "all" ? `Stages updated for ${res.cases} cases.` : "Stages updated for this case.", {
        duration: 15000,
        action: { label: "Undo", onClick: async () => { try { await api.undoStageList(projectId, res.version); toast.success("Put back as it was."); const fresh = await api.getStageList(projectId); onChanged(fresh.stages.map((s) => s.name)); refreshEverywhere() } catch (e) { toast.error((e as Error).message) } } },
      })
      onClose()
    } catch (e) {
      toast.error((e as Error).message)
      setSaving(false)
    }
  }

  return (
    <Dialog open onOpenChange={(o) => !o && !saving && onClose()}>
      <DialogContent className="max-h-[90vh] max-w-xl overflow-y-auto">
        <DialogHeader><DialogTitle>Stages for {label}</DialogTitle></DialogHeader>
        {info.isLoading || !rows || !data ? <div className="flex justify-center py-10"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div> : step === "scope" ? (
          <div className="space-y-4">
            <p className="text-sm font-medium">Who gets this change?</p>
            <button type="button" disabled={saving} onClick={() => save("case")} className="w-full rounded-lg border border-border p-4 text-left hover:border-gold hover:bg-gold/5">
              <div className="font-medium">Only this case</div>
              <div className="text-xs text-muted-foreground">Other {label} cases keep their stages.</div>
            </button>
            <button type="button" disabled={saving} onClick={() => save("all")} className="w-full rounded-lg border border-border p-4 text-left hover:border-gold hover:bg-gold/5">
              <div className="font-medium">All {data.cases} open case{data.cases === 1 ? "" : "s"} of {label}</div>
              <div className="text-xs text-muted-foreground">Also the standard list for new {label} cases. Cases keep their progress; a new stage in front of a case's current stage shows as done for it.</div>
            </button>
            <p className="text-xs text-muted-foreground">Every change is saved in the audit log and can be undone right after saving.</p>
            <Button variant="ghost" size="sm" disabled={saving} onClick={() => setStep("edit")}>← Back to the list</Button>
            {saving && <div className="flex items-center gap-2 text-xs text-muted-foreground"><Loader2 className="h-4 w-4 animate-spin" />Saving…</div>}
          </div>
        ) : (
          <div className="space-y-2">
            <p className="text-xs text-muted-foreground">These are the steps this kind of case goes through. Click a name to rename it, use the arrows to move it, ✕ to remove it, or “+ Add a stage” to put a new one in. Nothing is saved until you press Save.</p>
            <p className="text-[11px] text-muted-foreground"><b>Done</b> = finished on this case, <b>Current</b> = the case is on this stage now, <b>Not started</b> = still to come. The number of open cases on a stage is shown on its row.</p>
            <AddRow onClick={() => insertAt(0)} />
            {list.map((r, i) => (
              <div key={r.key}>
                <div className="flex items-center gap-2 rounded-md border border-border bg-background px-2 py-1.5">
                  <span className="w-5 shrink-0 text-right text-xs text-muted-foreground">{i + 1}</span>
                  <Input id={`stage-input-${r.key}`} className="h-8 border-0 shadow-none focus-visible:ring-1" placeholder="e.g. Drawings prepared" value={r.name}
                    onChange={(e) => update(r.key, { name: e.target.value })} onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); insertAt(i + 1) } }} />
                  {r.status && <span className="shrink-0 rounded bg-muted px-1.5 py-0.5 text-[10px] text-muted-foreground">{STATUS_WORD[r.status] ?? r.status}</span>}
                  {r.from && (data.on_stage[r.from] ?? 0) > 0 && <span className="shrink-0 rounded bg-blue-500/10 px-1.5 py-0.5 text-[10px] text-blue-600">{data.on_stage[r.from]} case{data.on_stage[r.from] === 1 ? "" : "s"} here</span>}
                  {!r.from && <span className="shrink-0 rounded bg-emerald-500/15 px-1.5 py-0.5 text-[10px] text-emerald-600">New</span>}
                  <Button variant="ghost" size="icon" className="h-7 w-7" title="Move up" disabled={i === 0} onClick={() => move(i, -1)}><ArrowUp className="h-3.5 w-3.5" /></Button>
                  <Button variant="ghost" size="icon" className="h-7 w-7" title="Move down" disabled={i === list.length - 1} onClick={() => move(i, 1)}><ArrowDown className="h-3.5 w-3.5" /></Button>
                  <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive" title="Remove this stage" onClick={() => remove(r)}><X className="h-3.5 w-3.5" /></Button>
                </div>
                <button type="button" className="ml-7 mt-0.5 inline-flex items-center gap-1 text-[11px] text-muted-foreground hover:text-foreground" onClick={() => setOpen(open === r.key ? null : r.key)}>
                  {open === r.key ? <ChevronDown className="h-3 w-3" /> : <ChevronRight className="h-3 w-3" />}Case status and automatic completion (optional)
                </button>
                {open === r.key && (
                  <div className="ml-7 mt-1 space-y-2 rounded-md bg-muted/30 p-2 text-xs">
                    <label className="block">
                      <span className="font-medium">Case status while it is on this stage</span>
                      <span className="block text-muted-foreground">The case's status (Open, In Progress, On Hold …) changes by itself when it reaches this stage. Leave empty to change nothing.</span>
                      <select className="mt-1 h-8 w-full rounded-md border border-input bg-background px-2" value={r.project_status ?? ""} onChange={(e) => update(r.key, { project_status: e.target.value || null, optionsChanged: true })}>
                        <option value="">Don't change the status</option>{data.statuses.map((s) => <option key={s}>{s}</option>)}
                      </select>
                    </label>
                    <label className="block">
                      <span className="font-medium">What is pending while a case is on this stage</span>
                      <span className="block text-muted-foreground">A short phrase shown in the client portal and the action lists, for example “Awaiting client approval of drawings”. Leave empty to use the standard wording.</span>
                      <Input className="mt-1 h-8" maxLength={120} value={r.pending_action ?? ""} onChange={(e) => update(r.key, { pending_action: e.target.value || null, optionsChanged: true })} />
                    </label>
                    <label className="block">
                      <span className="font-medium">Who has to act on this stage</span>
                      <select className="mt-1 h-8 w-full rounded-md border border-input bg-background px-2" value={r.owner ?? ""} onChange={(e) => update(r.key, { owner: e.target.value || null, optionsChanged: true })}>
                        <option value="">Decide by the stage name (standard)</option>
                        <option value="client">The client</option>
                        <option value="internal">Our team</option>
                      </select>
                    </label>
                    <label className="flex items-start gap-2">
                      <input type="checkbox" className="mt-0.5" checked={r.requires_mark_image} onChange={(e) => update(r.key, { requires_mark_image: e.target.checked, optionsChanged: true })} />
                      <span><span className="font-medium">Trademark: the mark image must be uploaded before this stage</span><span className="block text-muted-foreground">For device, composite, shape and colour marks. A case cannot move to this stage or later until the image is on file. Ignored for patent cases.</span></span>
                    </label>
                    <label className="block">
                      <span className="font-medium">Document needed when a case reaches this stage</span>
                      <span className="block text-muted-foreground">The person moving the case is asked to upload this kind of document (they can skip it and it becomes a reminder task).</span>
                      <select className="mt-1 h-8 w-full rounded-md border border-input bg-background px-2" value={r.requires_document ?? ""} onChange={(e) => update(r.key, { requires_document: e.target.value || null, optionsChanged: true })}>
                        <option value="">Decide by the stage name (standard)</option>
                        <option value="none">No document</option>
                        <option value="Draft Document">A draft document (specification, claims, arguments)</option>
                        <option value="Forms">Filing forms</option>
                      </select>
                    </label>
                    <label className="block">
                      <span className="font-medium">Done automatically when this is recorded</span>
                      <span className="block text-muted-foreground">Pick an event; when it is recorded on the case, this stage is marked done.</span>
                      <select className="mt-1 h-8 w-full rounded-md border border-input bg-background px-2" value="" onChange={(e) => e.target.value && update(r.key, { advances_on_event_types: [...r.advances_on_event_types, e.target.value], optionsChanged: true })}>
                        <option value="">+ Add an event…</option>
                        {Object.entries(data.event_types).filter(([k]) => !r.advances_on_event_types.includes(k)).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                      </select>
                      <span className="mt-1 flex flex-wrap gap-1">{r.advances_on_event_types.map((ev) => (
                        <span key={ev} className="inline-flex items-center gap-1 rounded bg-background px-1.5 py-0.5">{data.event_types[ev] ?? ev}
                          <button type="button" onClick={() => update(r.key, { advances_on_event_types: r.advances_on_event_types.filter((x) => x !== ev), optionsChanged: true })}><X className="h-3 w-3" /></button></span>
                      ))}</span>
                    </label>
                  </div>
                )}
                <AddRow onClick={() => insertAt(i + 1)} />
              </div>
            ))}
            <div className="sticky bottom-0 -mx-1 flex items-center gap-3 border-t border-border bg-background px-1 pt-3">
              <span className="text-xs text-amber-600">{problem}</span>
              <Button variant="outline" className="ml-auto" onClick={onClose}>Cancel</Button>
              <Button disabled={!!problem} onClick={() => setStep("scope")}>Save</Button>
            </div>
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}

function AddRow({ onClick }: { onClick: () => void }) {
  return (
    <button type="button" onClick={onClick} className="group flex w-full items-center gap-2 py-0.5 text-[11px] text-muted-foreground/60 hover:text-gold">
      <span className="h-px flex-1 bg-border group-hover:bg-gold/40" /><span className="inline-flex items-center gap-1"><Plus className="h-3 w-3" />Add a stage here</span><span className="h-px flex-1 bg-border group-hover:bg-gold/40" />
    </button>
  )
}
