import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { Loader2, Plus, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { api } from "@/lib/api-client"
import type { CodeItem } from "@/lib/service-codes"
import type { OfficeHoliday } from "@/types/rules-editor"
import { FormField, NativeSelect } from "./form-bits"

const KEY = ["rules-editor", "holidays"]

/** Settings → Rules & Workflows → Holidays: non-working days of an office, used by rules that move a date to a business day. */
export function HolidaysPanel({ countries }: { countries: CodeItem[] }) {
  const qc = useQueryClient()
  const [office, setOffice] = useState("")
  const [form, setForm] = useState({ holiday_date: "", name: "" })
  const list = useQuery<OfficeHoliday[]>({ queryKey: [...KEY, office], queryFn: () => api.listHolidays(office || undefined), enabled: true })
  const refresh = () => qc.invalidateQueries({ queryKey: KEY })
  const add = useMutation({
    mutationFn: () => api.addHoliday({ office, ...form }),
    onSuccess: () => { setForm({ holiday_date: "", name: "" }); refresh() }, onError: (e: Error) => toast.error(e.message),
  })
  const del = useMutation({ mutationFn: (id: number) => api.deleteHoliday(id), onSuccess: refresh, onError: (e: Error) => toast.error(e.message) })

  return (
    <div className="space-y-4">
      <p className="text-xs text-muted-foreground">Weekends are always non-working. List the other days an office is closed; a rule set to “next business day” or “previous business day” skips them.</p>
      <div className="flex flex-wrap items-end gap-3">
        <FormField label="Office" className="w-32"><NativeSelect value={office} onChange={(e) => setOffice(e.target.value)}><option value="">All</option>{countries.map((c) => <option key={c.code}>{c.code}</option>)}</NativeSelect></FormField>
        <FormField label="Date" className="w-44"><Input type="date" value={form.holiday_date} onChange={(e) => setForm({ ...form, holiday_date: e.target.value })} /></FormField>
        <FormField label="Name" className="w-56"><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="e.g. Republic Day" /></FormField>
        <Button size="sm" disabled={!office || !form.holiday_date || !form.name || add.isPending} onClick={() => add.mutate()}><Plus className="mr-1 h-4 w-4" />Add</Button>
      </div>
      {list.isLoading ? <Loader2 className="mx-auto h-5 w-5 animate-spin text-gold" /> : (
        <ul className="divide-y divide-border rounded-md border border-border text-xs">
          {(list.data ?? []).length === 0 && <li className="p-4 text-center text-muted-foreground">No holidays listed.</li>}
          {(list.data ?? []).map((h) => (
            <li key={h.id} className="flex items-center gap-3 px-3 py-1.5"><span className="w-10 font-mono">{h.office}</span><span className="w-28 font-mono">{h.holiday_date.slice(0, 10)}</span><span>{h.name}</span>
              <Button variant="ghost" size="icon" className="ml-auto h-7 w-7 text-destructive" onClick={() => del.mutate(h.id)}><Trash2 className="h-3.5 w-3.5" /></Button></li>
          ))}
        </ul>
      )}
    </div>
  )
}
