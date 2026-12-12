import { useEffect, useRef, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Loader2 } from "lucide-react"
import { api } from "@/lib/api-client"
import { Input } from "@/components/ui/input"

export const selectCls = "h-9 w-full rounded-md border border-input bg-background px-2 text-sm text-foreground"

export interface ClientPick { id: number; code: string; name: string }

/** Pick a client by code or name: searches every client on the server, so the one you want is never "not on this page". */
export function ClientCombobox({ value, onPick, disabled }: { value: ClientPick | null; onPick: (c: ClientPick) => void; disabled?: boolean }) {
  const wrap = useRef<HTMLDivElement>(null)
  const [text, setText] = useState("")
  const [term, setTerm] = useState("")
  const [open, setOpen] = useState(false)

  useEffect(() => { const t = setTimeout(() => setTerm(text.trim()), 250); return () => clearTimeout(t) }, [text])
  useEffect(() => {
    const close = (e: MouseEvent) => { if (!wrap.current?.contains(e.target as Node)) setOpen(false) }
    document.addEventListener("mousedown", close)
    return () => document.removeEventListener("mousedown", close)
  }, [])

  const { data = [], isFetching } = useQuery({
    queryKey: ["document-client-search", term],
    enabled: open,
    staleTime: 30_000,
    queryFn: async (): Promise<ClientPick[]> => {
      const p = new URLSearchParams({ per_page: "15", page: "1", ...(term ? { search: term } : {}) })
      const r = await api.getClients(p)
      return (r.data ?? []).filter((c: any) => c.client_code).map((c: any) => ({ id: c.id, code: c.client_code, name: c.legal_name ?? c.company_name ?? "" }))
    },
  })

  return (
    <div ref={wrap} className="relative">
      <Input disabled={disabled} className="h-9 text-sm" placeholder="Type a client code or name" value={open ? text : value ? `${value.code} · ${value.name}` : ""}
        onFocus={() => { setOpen(true); setText("") }} onChange={(e) => { setText(e.target.value); setOpen(true) }} />
      {open && (
        <div className="absolute z-50 mt-1 max-h-60 w-full overflow-y-auto rounded-md border border-border bg-background shadow-lg">
          {isFetching && <p className="flex items-center gap-2 px-3 py-2 text-xs text-muted-foreground"><Loader2 className="h-3 w-3 animate-spin" />Searching…</p>}
          {!isFetching && data.length === 0 && <p className="px-3 py-2 text-xs text-muted-foreground">No client found.</p>}
          {data.map((c) => (
            <button key={c.id} type="button" className="flex w-full items-baseline gap-2 px-3 py-2 text-left text-sm hover:bg-muted/40"
              onMouseDown={(e) => { e.preventDefault(); onPick(c); setOpen(false) }}>
              <span className="font-mono text-xs">{c.code}</span><span>{c.name}</span>
            </button>
          ))}
        </div>
      )}
    </div>
  )
}

/** A text box with a drop-down of suggestions (a combobox): pick one, or type something that is not listed. */
export function ComboInput({ value, onChange, options, placeholder, disabled }: {
  value: string; onChange: (v: string) => void; options: { value: string; hint?: string }[]; placeholder?: string; disabled?: boolean
}) {
  const wrap = useRef<HTMLDivElement>(null)
  const [open, setOpen] = useState(false)
  useEffect(() => {
    const close = (e: MouseEvent) => { if (!wrap.current?.contains(e.target as Node)) setOpen(false) }
    document.addEventListener("mousedown", close)
    return () => document.removeEventListener("mousedown", close)
  }, [])
  const q = value.trim().toLowerCase()
  const shown = options.filter((o) => !q || o.value.toLowerCase().includes(q) || (o.hint ?? "").toLowerCase().includes(q)).slice(0, 30)
  return (
    <div ref={wrap} className="relative">
      <Input disabled={disabled} className="h-9 text-sm" placeholder={placeholder} value={value} onFocus={() => setOpen(true)} onChange={(e) => { onChange(e.target.value); setOpen(true) }} />
      {open && shown.length > 0 && (
        <div className="absolute z-50 mt-1 max-h-56 w-full overflow-y-auto rounded-md border border-border bg-background shadow-lg">
          {shown.map((o) => (
            <button key={o.value} type="button" className="flex w-full items-baseline gap-2 px-3 py-2 text-left text-sm hover:bg-muted/40"
              onMouseDown={(e) => { e.preventDefault(); onChange(o.value); setOpen(false) }}>
              <span>{o.value}</span>{o.hint && <span className="text-xs text-muted-foreground">{o.hint}</span>}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
