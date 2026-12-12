import { useCallback, useEffect, useState } from "react"
import { CheckCircle, Loader2, X } from "lucide-react"
import { Button } from "@/components/ui/button"
import { api, type EpoProposal, type EpoSyncStatus } from "@/lib/api-client"

const fmt = (d: string | null) => (d ? new Date(d + "T00:00:00").toLocaleDateString("en-IN", { day: "numeric", month: "short", year: "numeric" }) : "none")
const LABELS: Record<EpoProposal["kind"], (r: EpoProposal) => string> = {
  event: (r) => `${r.event} ${r.reference}`,
  legal_status: (r) => `EPO status: ${r.event}`,
  renewal_paid: () => "EPO shows a renewal fee as paid",
  needs_match: () => "needs a manual match",
}
const input = "w-full h-8 rounded border border-border bg-background px-3 text-xs focus:outline-none focus:ring-1 focus:ring-gold"

/** EPO Open Patent Services card body: the consumer key and secret, and the changes the EPO found that wait for a staff decision. */
export function EpoPanel({ hasKey, onSaved, onError }: { hasKey: boolean; onSaved: () => void; onError: (m: string) => void }) {
  const [key, setKey] = useState("")
  const [secret, setSecret] = useState("")
  const [saving, setSaving] = useState(false)
  const [rows, setRows] = useState<EpoProposal[]>([])
  const [busy, setBusy] = useState<number | null>(null)
  const [appNo, setAppNo] = useState("")
  const [sync, setSync] = useState<EpoSyncStatus>({ running: false, last: null })

  const load = useCallback(() => {
    api.getEpoProposals().then(setRows).catch(() => setRows([]))
  }, [])
  useEffect(load, [load])
  const poll = useCallback(() => api.getEpoSyncStatus().then(setSync).catch(() => undefined), [])
  useEffect(() => { poll() }, [poll])
  // While a sync runs, check every 3 s; when it ends, refresh the list.
  useEffect(() => {
    if (!sync.running) return
    const t = setInterval(() => { api.getEpoSyncStatus().then((s) => { setSync(s); if (!s.running) load() }).catch(() => undefined) }, 3000)
    return () => clearInterval(t)
  }, [sync.running, load])
  const startSync = () => {
    setSync((p) => ({ ...p, running: true }))
    api.startEpoSync(appNo.trim() || undefined).catch((e) => { setSync((p) => ({ ...p, running: false })); onError(e instanceof Error ? e.message : "Could not start the sync.") })
  }

  const save = () => {
    setSaving(true)
    api.saveEpoConfig({ consumer_key: key.trim(), consumer_secret: secret.trim() })
      .then(() => { setKey(""); setSecret(""); onSaved() })
      .catch((e) => onError(e instanceof Error ? e.message : "Could not save the EPO credentials."))
      .finally(() => setSaving(false))
  }
  const decide = (id: number, action: "approve" | "reject") => {
    setBusy(id)
    api.decideEpoProposal(id, action).then(load).catch((e) => onError(e instanceof Error ? e.message : "Could not record the decision.")).finally(() => setBusy(null))
  }
  const pending = rows.filter((r) => r.status === "pending")

  return (
    <div className="space-y-3">
      <div className="space-y-2">
        <label className="text-xs font-medium text-muted-foreground">EPO consumer key and secret {hasKey && <span className="text-green-600">(saved)</span>}</label>
        <p className="text-[11px] text-muted-foreground">From developers.epo.org. The secret is stored encrypted. Save, press Test, then switch the card on; the sync runs every day at 08:00 and 16:00 IST and only proposes changes; they also appear in Approvals for System Admins, Partners and the case's client manager.</p>
        <input className={input} placeholder="Consumer key" value={key} onChange={(e) => setKey(e.target.value)} autoComplete="off" />
        <div className="flex items-center gap-2">
          <input className={"flex-1 " + input} type="password" placeholder="Consumer secret" value={secret} onChange={(e) => setSecret(e.target.value)} autoComplete="new-password" />
          <Button size="sm" variant="outline" className="h-8 text-xs" disabled={saving || !key.trim() || !secret.trim()} onClick={save}>
            {saving ? <Loader2 className="h-3 w-3 animate-spin" /> : "Save"}
          </Button>
        </div>
      </div>

      <div className="space-y-1.5">
        <p className="text-xs font-medium text-muted-foreground">Check the EPO now</p>
        <div className="flex items-center gap-2">
          <input className={"flex-1 " + input} placeholder="EP application no. (blank = all EP cases)" value={appNo} onChange={(e) => setAppNo(e.target.value)} />
          <Button size="sm" variant="outline" className="h-8 text-xs" disabled={sync.running} onClick={startSync}>
            {sync.running ? <Loader2 className="h-3 w-3 animate-spin" /> : "Sync now"}
          </Button>
        </div>
        {sync.running && <p className="text-[11px] text-muted-foreground">Checking the EPO (about a minute for all cases)…</p>}
        {!sync.running && sync.last && (
          <p className="text-[11px] text-muted-foreground">
            {sync.last.error ? "Last sync failed: " + sync.last.error : `Last sync: ${sync.last.checked} checked, ${sync.last.proposed} new proposal(s)${sync.last.stopped ? " — stopped: " + sync.last.stopped : ""}`}
          </p>
        )}
      </div>

      <div className="space-y-1.5">
        <div className="flex items-center justify-between"><p className="text-xs font-medium text-muted-foreground">Changes found at the EPO ({pending.length} waiting)</p><a href="/approvals" className="text-[11px] font-medium text-primary underline">Open in Approvals</a></div>
        {pending.length === 0 && <p className="text-[11px] text-muted-foreground">Nothing waiting.</p>}
        {pending.map((r) => (
          <div key={r.id} className="flex items-center justify-between gap-2 rounded border border-border px-2 py-1.5 text-[11px]">
            <div className="min-w-0">
              <div className="truncate font-medium">{r.docket ?? "Case"} · {LABELS[r.kind](r)}</div>
              <div className="text-muted-foreground">{r.kind === "needs_match" ? r.note : `${r.note ? r.note + " · " : ""}${fmt(r.current_date)} → ${fmt(r.proposed_date)}`}</div>
            </div>
            {r.kind !== "needs_match" && (
              <div className="flex shrink-0 gap-1">
                <Button size="icon" variant="ghost" className="h-7 w-7" disabled={busy === r.id} onClick={() => decide(r.id, "approve")} aria-label="Approve"><CheckCircle className="h-4 w-4 text-green-600" /></Button>
                <Button size="icon" variant="ghost" className="h-7 w-7" disabled={busy === r.id} onClick={() => decide(r.id, "reject")} aria-label="Reject"><X className="h-4 w-4 text-destructive" /></Button>
              </div>
            )}
          </div>
        ))}
      </div>
    </div>
  )
}
