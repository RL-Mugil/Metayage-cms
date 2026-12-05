import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { Loader2, Plus, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { api } from "@/lib/api-client"
import type { CodeItem } from "@/lib/service-codes"
import type { ServiceTransition, TransitionInput, TransitionsData } from "@/types/rules-editor"
import { FormField, NativeSelect } from "./form-bits"

const KEY = ["rules-editor", "transitions"]
const blank = (office: string): TransitionInput => ({ jurisdiction: office, from_service_code: "", to_service_code: "", required_event_type: null, required_application_status: null, description: "" })

/** Settings → Rules & Workflows → Next services: which service a case can move on to, per office. Effective at once and logged. */
export function NextServicesPanel({ countries, services }: { countries: CodeItem[]; services: CodeItem[] }) {
  const qc = useQueryClient()
  const [office, setOffice] = useState("")
  const [editing, setEditing] = useState<TransitionInput | null>(null)
  const q = useQuery<TransitionsData>({ queryKey: [...KEY, office], queryFn: () => api.listTransitions(office) })
  const refresh = () => qc.invalidateQueries({ queryKey: KEY })
  const save = useMutation({
    mutationFn: (v: TransitionInput) => api.createTransition(v),
    onSuccess: () => { toast.success("Saved. It applies to cases straight away."); setEditing(null); refresh() },
    onError: (e: Error) => toast.error(e.message),
  })
  const remove = useMutation({ mutationFn: (id: number) => api.deleteTransition(id), onSuccess: () => { toast.success("Removed."); refresh() }, onError: (e: Error) => toast.error(e.message) })
  const toggle = useMutation({
    mutationFn: (r: ServiceTransition) => api.updateTransition(r.id, { jurisdiction: r.jurisdiction, from_service_code: r.from_service_code, to_service_code: r.to_service_code, required_event_type: r.required_event_type, required_application_status: r.required_application_status, description: r.description, is_active: !r.is_active }),
    onSuccess: refresh, onError: (e: Error) => toast.error(e.message),
  })
  const label = (code: string) => services.find((s) => s.code === code)?.label ?? code
  const problem = !editing ? "" : !editing.jurisdiction ? "Choose the office." : !editing.from_service_code ? "Choose the service the case is on." : !editing.to_service_code ? "Choose the next service." : editing.from_service_code === editing.to_service_code ? "The next service must be a different service." : ""

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <FormField label="Office" className="w-56">
          <NativeSelect value={office} onChange={(e) => setOffice(e.target.value)}><option value="">All offices</option>{countries.map((c) => <option key={c.code} value={c.code}>{c.code} – {c.label}</option>)}</NativeSelect>
        </FormField>
        <Button className="ml-auto" size="sm" onClick={() => setEditing(blank(office))}><Plus className="mr-1 h-4 w-4" />Add a next service</Button>
      </div>
      <p className="text-xs text-muted-foreground">On a case's page, “New branch” offers only the services listed here for that office. An office with nothing listed has no restriction. A condition can be added, for example “only after the grant is recorded”.</p>
      {q.isLoading ? <Loader2 className="mx-auto h-5 w-5 animate-spin text-gold" /> : (
        <div className="overflow-x-auto rounded-md border border-border">
          <table className="w-full text-xs">
            <thead className="bg-muted/30 text-left text-muted-foreground"><tr><th className="px-3 py-2">Office</th><th>After this service</th><th>The case may move on to</th><th>Only when</th><th>In use</th><th /></tr></thead>
            <tbody className="divide-y divide-border">
              {(q.data?.rules ?? []).length === 0 && <tr><td colSpan={6} className="px-3 py-6 text-center text-muted-foreground">Nothing listed{office ? ` for ${office}` : ""}, so any service can follow. Click “Add a next service” to restrict it.</td></tr>}
              {(q.data?.rules ?? []).map((r) => (
                <tr key={r.id}>
                  <td className="px-3 py-2 font-mono font-medium">{r.jurisdiction}</td>
                  <td>{r.from_service_code} <span className="text-muted-foreground">{label(r.from_service_code)}</span></td>
                  <td>{r.to_service_code} <span className="text-muted-foreground">{label(r.to_service_code)}</span></td>
                  <td>{[r.required_event_type && (q.data?.event_types[r.required_event_type] ?? r.required_event_type), r.required_application_status && `application ${r.required_application_status}`].filter(Boolean).join(" and ") || "always"}</td>
                  <td><input type="checkbox" checked={r.is_active} onChange={() => toggle.mutate(r)} title="Untick to stop offering this without deleting it" /></td>
                  <td className="px-2 text-right"><Button variant="ghost" size="icon" className="h-7 w-7 text-destructive" title="Remove" onClick={() => window.confirm(`Remove “${r.from_service_code} → ${r.to_service_code}” at ${r.jurisdiction}?`) && remove.mutate(r.id)}><Trash2 className="h-3.5 w-3.5" /></Button></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {editing && q.data && (
        <Dialog open onOpenChange={(o) => !o && setEditing(null)}>
          <DialogContent className="max-w-xl">
            <DialogHeader><DialogTitle>Add a next service</DialogTitle></DialogHeader>
            <div className="space-y-3 rounded-lg border border-border bg-muted/20 p-3 text-sm">
              <div className="flex flex-wrap items-center gap-2">
                <span>At</span>
                <NativeSelect className="w-52" value={editing.jurisdiction} onChange={(e) => setEditing({ ...editing, jurisdiction: e.target.value })}><option value="">Office…</option>{countries.map((c) => <option key={c.code} value={c.code}>{c.code} – {c.label}</option>)}</NativeSelect>
                <span>, a case on</span>
                <NativeSelect className="w-52" value={editing.from_service_code} onChange={(e) => setEditing({ ...editing, from_service_code: e.target.value })}><option value="">Service…</option>{services.map((s) => <option key={s.code} value={s.code}>{s.code} – {s.label}</option>)}</NativeSelect>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <span>may move on to</span>
                <NativeSelect className="w-52" value={editing.to_service_code} onChange={(e) => setEditing({ ...editing, to_service_code: e.target.value })}><option value="">Service…</option>{services.map((s) => <option key={s.code} value={s.code}>{s.code} – {s.label}</option>)}</NativeSelect>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <span>Only after this is recorded (optional):</span>
                <NativeSelect className="w-60" value={editing.required_event_type ?? ""} onChange={(e) => setEditing({ ...editing, required_event_type: e.target.value || null })}><option value="">No condition</option>{Object.entries(q.data.event_types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</NativeSelect>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <span>and the application is (optional):</span>
                <NativeSelect className="w-44" value={editing.required_application_status ?? ""} onChange={(e) => setEditing({ ...editing, required_application_status: e.target.value || null })}><option value="">Any status</option>{q.data.application_statuses.map((s) => <option key={s}>{s}</option>)}</NativeSelect>
              </div>
            </div>
            <FormField label="Note shown to the team (optional)"><input className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm" maxLength={240} value={editing.description ?? ""} onChange={(e) => setEditing({ ...editing, description: e.target.value })} placeholder="e.g. Examination can only start once the filing is confirmed" /></FormField>
            <DialogFooter className="items-center">
              <span className="mr-auto text-xs text-amber-600">{problem}</span>
              <Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button>
              <Button disabled={save.isPending || !!problem} onClick={() => save.mutate(editing)}>Save</Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </div>
  )
}
