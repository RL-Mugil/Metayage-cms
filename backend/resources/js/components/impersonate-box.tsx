import { useEffect, useState } from "react"
import { router } from "@inertiajs/react"
import { UserCog } from "lucide-react"
import { api } from "@/lib/api-client"

type Hit = { id: number; name: string; email: string; role: string }

/** Sign in as the chosen login (super admin only). The page reloads as that user; a banner offers the way back. */
export function startImpersonation(id: number, returnTo?: string) {
  router.post(`/impersonate/${id}`, returnTo ? { return_to: returnTo } : {})
}

/** Top-bar search: type two letters of a name or email, pick the person. */
export function ImpersonateBox() {
  const [open, setOpen] = useState(false)
  const [q, setQ] = useState("")
  const [hits, setHits] = useState<Hit[]>([])
  useEffect(() => {
    if (q.trim().length < 2) { setHits([]); return }
    const t = setTimeout(() => { api.searchImpersonationUsers(q.trim()).then(setHits).catch(() => setHits([])) }, 250)
    return () => clearTimeout(t)
  }, [q])
  return (
    <div className="relative">
      <button type="button" title="Sign in as another user" onClick={() => setOpen((o) => !o)}
        className="flex h-9 items-center gap-1 rounded-md border border-border px-2 text-xs text-muted-foreground hover:text-foreground">
        <UserCog className="h-4 w-4" /><span className="hidden lg:inline">Log in as…</span>
      </button>
      {open && (
        <div className="absolute left-0 top-10 z-50 w-72 rounded-lg border border-border bg-popover p-2 shadow-lg">
          <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Name or email"
            className="h-8 w-full rounded border border-border bg-background px-2 text-sm" />
          <div className="mt-1 max-h-64 overflow-y-auto">
            {hits.map((h) => (
              <button key={h.id} type="button" className="block w-full rounded px-2 py-1.5 text-left text-sm hover:bg-muted"
                onClick={() => { if (window.confirm(`Sign in as ${h.name}? Your actions will be recorded under your name.`)) startImpersonation(h.id, window.location.pathname) }}>
                <span className="font-medium">{h.name}</span> <span className="text-xs text-muted-foreground">{h.role}</span>
                <span className="block text-xs text-muted-foreground">{h.email}</span>
              </button>
            ))}
            {q.trim().length >= 2 && hits.length === 0 && <p className="px-2 py-2 text-xs text-muted-foreground">No active user found.</p>}
          </div>
        </div>
      )}
    </div>
  )
}
