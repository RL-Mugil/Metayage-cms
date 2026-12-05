import { useEffect, useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { Loader2, Plus, X } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { api } from "@/lib/api-client"
import type { CodeItem } from "@/lib/service-codes"
import type { CustomEventType } from "@/types/rules-editor"

const KEY = ["rules-editor", "event-types"]

/** Settings → Rules & Workflows → Events: add the firm's own events ("Client instructions received") for any office. */
export function EventTypesPanel({ countries }: { countries: CodeItem[] }) {
  const qc = useQueryClient()
  const q = useQuery<{ custom: CustomEventType[]; built_in_count: number }>({ queryKey: KEY, queryFn: () => api.getEventTypes() })
  const [rows, setRows] = useState<CustomEventType[] | null>(null)
  useEffect(() => { if (q.data && !rows) setRows(q.data.custom) }, [q.data, rows])

  const save = useMutation({
    mutationFn: (list: CustomEventType[]) => api.saveEventTypes(list),
    onSuccess: (r) => { setRows(r.custom); toast.success("Saved. The events are available now when recording an event, in deadline rules and in stage settings."); qc.invalidateQueries({ queryKey: ["rules-editor"] }); qc.invalidateQueries({ queryKey: ["vocabulary"] }) },
    onError: (e: Error) => toast.error(e.message),
  })

  if (!rows) return <Loader2 className="mx-auto h-5 w-5 animate-spin text-gold" />
  const set = (i: number, patch: Partial<CustomEventType>) => setRows(rows.map((r, j) => (j === i ? { ...r, ...patch } : r)))
  const empty = rows.some((r) => !r.label.trim())

  return (
    <div className="space-y-3">
      <p className="text-xs text-muted-foreground">The portal already knows {q.data?.built_in_count ?? 0} events (filing, grant, examination report, hearing …). Add your own here, for example “Client instructions received”. An event you add can be recorded on a case, can start a deadline rule, and can mark a workflow stage as done. Leave “Offices” empty to offer it everywhere.</p>
      {rows.length === 0 && <div className="rounded-md border border-dashed border-border p-4 text-center text-xs text-muted-foreground">No events of your own yet. Click “Add an event”.</div>}
      {rows.map((r, i) => (
        <div key={r.key ?? `new-${i}`} className="flex flex-wrap items-center gap-2 rounded-md border border-border p-2">
          <Input className="w-72" placeholder="e.g. Client instructions received" value={r.label} onChange={(e) => set(i, { label: e.target.value })} />
          <span className="text-xs text-muted-foreground">Only at:</span>
          <select className="h-9 rounded-md border border-input bg-background px-2 text-sm" value="" onChange={(e) => e.target.value && set(i, { offices: [...r.offices, e.target.value] })}>
            <option value="">{r.offices.length === 0 ? "All offices" : "+ add office"}</option>
            {countries.filter((c) => !r.offices.includes(c.code)).map((c) => <option key={c.code} value={c.code}>{c.code} – {c.label}</option>)}
          </select>
          {r.offices.map((o) => <span key={o} className="inline-flex items-center gap-1 rounded bg-muted px-1.5 py-0.5 text-xs">{o}<button type="button" onClick={() => set(i, { offices: r.offices.filter((x) => x !== o) })}><X className="h-3 w-3" /></button></span>)}
          <Button variant="ghost" size="icon" className="ml-auto h-7 w-7 text-destructive" title="Remove this event" onClick={() => setRows(rows.filter((_, j) => j !== i))}><X className="h-3.5 w-3.5" /></Button>
        </div>
      ))}
      <div className="flex items-center gap-3">
        <Button variant="outline" size="sm" onClick={() => setRows([...rows, { label: "", offices: [] }])}><Plus className="mr-1 h-4 w-4" />Add an event</Button>
        <span className="text-xs text-amber-600">{empty ? "Every event needs a name." : ""}</span>
        <Button className="ml-auto" size="sm" disabled={save.isPending || empty} onClick={() => save.mutate(rows)}>{save.isPending && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Save</Button>
      </div>
    </div>
  )
}
