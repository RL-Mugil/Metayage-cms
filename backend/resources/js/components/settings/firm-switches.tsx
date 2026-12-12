import { useEffect, useState } from "react"
import { toast } from "sonner"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { Button } from "@/components/ui/button"
import { AiIcon } from "@/components/ai/ai-icon"
import { api } from "@/lib/api-client"

const SWITCHES: { key: string; label: string; desc: string }[] = [
  { key: "weekly_digest_enabled", label: "Weekly digest email", desc: "Every Monday 9:00 IST to partners, directors, managers and super admins: overdue deadlines, overdue payments, renewals in 30 days, last week's collections. Each person can still opt out above." },
  { key: "leaderboard_enabled", label: "Team leaderboard", desc: "Shows stages completed and deadlines met per person this month on the dashboard's Team tab." },
]

/** Firm-wide switches (super admin only); both are off until turned on here. */
export function FirmSwitches() {
  const [values, setValues] = useState<Record<string, boolean> | null>(null)

  useEffect(() => { api.getSwitches().then(setValues).catch(() => setValues({})) }, [])

  const flip = async (key: string, value: boolean) => {
    const before = values
    setValues((v) => ({ ...(v ?? {}), [key]: value }))
    try {
      setValues(await api.updateSwitches({ [key]: value }))
      toast.success(value ? "Turned on" : "Turned off")
    } catch (e) {
      setValues(before)
      toast.error((e as Error).message)
    }
  }

  return (
    <Card className="mt-6 border-border">
      <CardHeader><CardTitle className="font-display">Firm-wide (super admin)</CardTitle></CardHeader>
      <CardContent className="divide-y divide-border">
        {SWITCHES.map((s) => (
          <label key={s.key} className="flex cursor-pointer items-center justify-between gap-4 py-4 first:pt-0 last:pb-0">
            <div>
              <div className="text-sm font-medium">{s.label}</div>
              <div className="mt-0.5 text-xs text-muted-foreground">{s.desc}</div>
            </div>
            <input type="checkbox" className="h-4 w-4 accent-[hsl(45_93%_47%)]" disabled={!values}
              checked={!!values?.[s.key]} onChange={(e) => flip(s.key, e.target.checked)} />
          </label>
        ))}
      </CardContent>
    </Card>
  )
}

/**
 * Idle sign-out (super admin only): minutes without activity before a browser session is signed out. 0 = never.
 * The server enforces it; open tabs pick up a new value on their next page load.
 */
export function IdleSignoutCard() {
  const [minutes, setMinutes] = useState<number | null>(null)
  const [draft, setDraft] = useState("")
  const [saving, setSaving] = useState(false)

  useEffect(() => { api.getSwitches().then((v) => { const m = v.idle_timeout_minutes ?? 5; setMinutes(m); setDraft(String(m)) }).catch(() => undefined) }, [])

  const save = async () => {
    const value = Math.floor(Number(draft))
    if (!Number.isFinite(value) || value < 0 || value > 480) { toast.error("Enter 0 to 480 minutes"); return }
    setSaving(true)
    try {
      const next = await api.updateSwitches({ idle_timeout_minutes: value })
      setMinutes(next.idle_timeout_minutes ?? value)
      toast.success(value === 0 ? "Idle sign-out turned off" : `Idle sign-out set to ${value} minutes`)
    } catch (e) {
      toast.error((e as Error).message)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card className="mt-6 border-border">
      <CardHeader><CardTitle className="font-display text-base">Idle sign-out (super admin)</CardTitle></CardHeader>
      <CardContent className="space-y-3">
        <div className="flex items-center gap-2 text-sm font-medium">
          <span className={`h-2 w-2 rounded-full ${minutes === 0 ? "bg-red-500" : "bg-emerald-500"}`} />
          {minutes === null ? "Checking…" : minutes === 0 ? "Off: people stay signed in until they sign out" : `On: signed out after ${minutes} minutes without activity`}
        </div>
        <p className="max-w-xl text-xs text-muted-foreground">
          Applies to everyone using the portal in a browser. Keep it on (5 minutes recommended) for security; turn it off only for a short, supervised task such as capturing screenshots. 0 turns it off, the maximum is 480.
        </p>
        <div className="flex items-center gap-2">
          <input type="number" min={0} max={480} value={draft} onChange={(e) => setDraft(e.target.value)} aria-label="Idle minutes"
            className="h-9 w-24 rounded-md border border-border bg-background px-3 text-sm" />
          <span className="text-xs text-muted-foreground">minutes</span>
          <Button size="sm" onClick={save} disabled={saving || minutes === null || draft === String(minutes)}>Save</Button>
        </div>
      </CardContent>
    </Card>
  )
}

/**
 * Stop / resume reading from Zoho Books (super admin only). While stopped, nothing is pulled from Zoho
 * (scheduled and manual sync, polling, deleted-in-Zoho checks); a quote created in the portal still goes
 * to Zoho Quotes as a draft, and CSV imports still work.
 */
export function ZohoSyncCard() {
  const [paused, setPaused] = useState<boolean | null>(null)
  const [busy, setBusy] = useState(false)

  useEffect(() => { api.getSwitches().then((v) => setPaused(!!v.zoho_sync_paused)).catch(() => setPaused(false)) }, [])

  const set = async (value: boolean) => {
    setBusy(true)
    try {
      const next = await api.updateSwitches({ zoho_sync_paused: value })
      setPaused(!!next.zoho_sync_paused)
      toast.success(value ? "Zoho sync stopped" : "Zoho sync resumed")
    } catch (e) {
      toast.error((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card className="mt-6 border-border">
      <CardHeader><CardTitle className="font-display">Zoho Books sync</CardTitle></CardHeader>
      <CardContent className="space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <div className="flex items-center gap-2 text-sm font-medium">
              <span className={`h-2 w-2 rounded-full ${paused ? "bg-red-500" : "bg-emerald-500"}`} />
              {paused === null ? "Checking…" : paused ? "Stopped: nothing is read from Zoho" : "Running: the portal reads changes from Zoho"}
            </div>
            <p className="mt-1 max-w-xl text-xs text-muted-foreground">
              Stopping pauses the nightly and 5-minute sync, the deleted-in-Zoho and payment checks, and the manual sync buttons.
              Quotes created in the portal still go to Zoho Quotes as a draft, and CSV imports still work. Resuming picks up where it left off.
            </p>
          </div>
          <Button size="sm" variant={paused ? "default" : "destructive"} disabled={busy || paused === null} onClick={() => set(!paused)}>
            {paused ? "Resume Zoho sync" : "Stop Zoho sync"}
          </Button>
        </div>
      </CardContent>
    </Card>
  )
}

/** Name and tagline of the floating AI chat (super admin only). */
export function AiBrandingCard() {
  const [brand, setBrand] = useState<{ name: string; tagline: string; icon_url?: string | null }>({ name: "", tagline: "" })
  const [saving, setSaving] = useState(false)
  useEffect(() => { api.getAIBranding().then(setBrand).catch(() => {}) }, [])
  const pickIcon = async (file?: File) => {
    if (!file) return
    try { setBrand(await api.uploadAIIcon(file)); toast.success("Icon updated") } catch (e) { toast.error((e as Error).message) }
  }
  const resetIcon = async () => { try { setBrand(await api.resetAIIcon()); toast.success("Default icon restored") } catch (e) { toast.error((e as Error).message) } }
  const saveBrand = async () => {
    setSaving(true)
    try { setBrand(await api.updateAIBranding(brand)); toast.success("Saved. The chat shows it after the next page load.") }
    catch (e) { toast.error((e as Error).message) }
    finally { setSaving(false) }
  }

  return (
    <Card className="mt-6 border-border">
      <CardHeader><CardTitle className="font-display">AI Assistant chat</CardTitle></CardHeader>
      <CardContent>
        <div className="space-y-3">
          <div className="flex items-center gap-3">
            <span className="grid h-12 w-12 place-items-center rounded-full bg-[#0b1f3a] ring-1 ring-cyan-400/40"><AiIcon size={36} url={brand.icon_url} /></span>
            <div className="flex flex-wrap items-center gap-2">
              <label className="cursor-pointer rounded-md border border-border px-3 py-1.5 text-xs font-medium hover:bg-muted">
                Change icon<input type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => { pickIcon(e.target.files?.[0]); e.target.value = "" }} />
              </label>
              {brand.icon_url && <button type="button" onClick={resetIcon} className="text-xs text-muted-foreground underline">Use the default robot</button>}
              <span className="text-[11px] text-muted-foreground">PNG, JPG or WebP, up to 100 KB, square works best.</span>
            </div>
          </div>
          <div>
            <div className="text-sm font-medium">AI chat name and tagline</div>
            <div className="mt-0.5 text-xs text-muted-foreground">Shown in the header of the floating chat. Leave the tagline empty to hide it.</div>
          </div>
          <div className="grid gap-2 sm:grid-cols-2">
            <input value={brand.name} maxLength={40} onChange={(e) => setBrand({ ...brand, name: e.target.value })} placeholder="AI Assistant" aria-label="Chat name" className="rounded-md border border-border bg-background px-3 py-2 text-sm" />
            <input value={brand.tagline} maxLength={80} onChange={(e) => setBrand({ ...brand, tagline: e.target.value })} placeholder="Intellectual Property for You" aria-label="Chat tagline" className="rounded-md border border-border bg-background px-3 py-2 text-sm" />
          </div>
          <Button size="sm" onClick={saveBrand} disabled={saving || !brand.name.trim()}>Save</Button>
        </div>
      </CardContent>
    </Card>
  )
}
