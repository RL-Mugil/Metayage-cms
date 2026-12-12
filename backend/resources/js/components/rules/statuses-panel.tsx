import { useEffect, useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { Loader2, Plus, X } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { api } from "@/lib/api-client"
import type { CustomStatus, StatusesData } from "@/types/rules-editor"

const KEY = ["rules-editor", "statuses"]
const COLOUR_WORD: Record<string, string> = { blue: "Blue", amber: "Yellow", orange: "Orange", green: "Green", red: "Red", slate: "Grey", purple: "Purple" }

/** Settings → Rules & Workflows → Statuses: the firm's own case statuses, beside the built-in ones. */
export function StatusesPanel() {
  const qc = useQueryClient()
  const q = useQuery<StatusesData>({ queryKey: KEY, queryFn: () => api.getCaseStatuses() })
  const [rows, setRows] = useState<CustomStatus[] | null>(null)
  useEffect(() => { if (q.data && !rows) setRows(q.data.statuses.filter((s) => s.custom).map((s) => ({ name: s.name, finished: s.finished, colour: s.colour }))) }, [q.data, rows])

  const save = useMutation({
    mutationFn: (list: CustomStatus[]) => api.saveCaseStatuses(list),
    onSuccess: () => { toast.success("Saved. The statuses are available everywhere now."); qc.invalidateQueries({ queryKey: KEY }); qc.invalidateQueries({ queryKey: ["vocabulary"] }); qc.invalidateQueries({ queryKey: ["rules-editor"] }) },
    onError: (e: Error) => toast.error(e.message),
  })
  if (!rows || !q.data) return <Loader2 className="mx-auto h-5 w-5 animate-spin text-gold" />
  const set = (i: number, patch: Partial<CustomStatus>) => setRows(rows.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  const builtIn = q.data.statuses.filter((s) => !s.custom)
  const empty = rows.some((r) => r.name.trim().length < 2)

  return (
    <div className="space-y-3">
      <p className="text-xs text-muted-foreground">Built-in statuses: {builtIn.map((s) => s.name).join(", ")}. Add your own below, for example “Awaiting client” or “Under appeal”. A status marked “ends the case” works like Closed: the case leaves the active lists and its workflow stops.</p>
      {rows.length === 0 && <div className="rounded-md border border-dashed border-border p-4 text-center text-xs text-muted-foreground">No statuses of your own yet. Click “Add a status”.</div>}
      {rows.map((r, i) => (
        <div key={i} className="flex flex-wrap items-center gap-3 rounded-md border border-border p-2">
          <Input className="w-64" maxLength={40} placeholder="e.g. Awaiting client" value={r.name} onChange={(e) => set(i, { name: e.target.value })} />
          <select className="h-9 rounded-md border border-input bg-background px-2 text-sm" value={r.colour} onChange={(e) => set(i, { colour: e.target.value })}>
            {q.data.colours.map((c) => <option key={c} value={c}>{COLOUR_WORD[c] ?? c}</option>)}
          </select>
          <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={r.finished} onChange={(e) => set(i, { finished: e.target.checked })} />Ends the case</label>
          <Button variant="ghost" size="icon" className="ml-auto h-7 w-7 text-destructive" title="Remove this status" onClick={() => setRows(rows.filter((_, j) => j !== i))}><X className="h-3.5 w-3.5" /></Button>
        </div>
      ))}
      <div className="flex items-center gap-3">
        <Button variant="outline" size="sm" onClick={() => setRows([...rows, { name: "", finished: false, colour: "slate" }])}><Plus className="mr-1 h-4 w-4" />Add a status</Button>
        <span className="text-xs text-amber-600">{empty ? "Every status needs a name of at least 2 letters." : ""}</span>
        <Button className="ml-auto" size="sm" disabled={save.isPending || empty} onClick={() => save.mutate(rows)}>{save.isPending && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Save</Button>
      </div>
    </div>
  )
}
