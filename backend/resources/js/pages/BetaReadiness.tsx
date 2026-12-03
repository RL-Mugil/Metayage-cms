import { Head, usePage } from "@inertiajs/react";
import { useCallback, useEffect, useState, type ReactNode } from "react";
import { Activity, CheckCircle2, Database, HardDrive, RefreshCw, ScanSearch, Server, ShieldCheck, XCircle } from "lucide-react";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { api } from "@/lib/api-client";

interface LiveCheck { name: string; ok: boolean; detail: string; meaning: string; impact: string; action: string }
interface ChecklistItem { key: string; label: string; complete: boolean }
interface ReadinessData {
  as_of: string;
  health: { ok: boolean; checks: LiveCheck[]; open_incidents: number; failed_jobs_24h: number };
  server: { load_average: number[]; attention: Attention[]; swap_policy: { current: number | null; recommended: number; auto_clear: boolean; explanation: string }; swap_processes: { pid: number; name: string; command: string; swap_mb: number }[]; memory: { total_mb: number | null; available_mb: number | null; used_percent: number | null; swap_total_mb: number | null; swap_free_mb: number | null; swap_used_percent: number | null }; disk_used_percent: number | null };
  history: HistoryPoint[];
  backup: { available: boolean; age_hours: number | null; size_mb: number | null; modified_at: string | null };
  daily_report: { last_sent_on: string | null; scheduled_time: string };
  data: { active_users: number; active_clients: number; cases: number; audit_entries_7d: number };
  checklist: ChecklistItem[]; checklist_updated_at: string | null; checklist_updated_by: string | null;
}
interface Attention { severity: string; code: string; title: string; detail: string; action: string }
interface HistoryPoint { captured_at: string | null; memory_used_percent: number | null; swap_used_percent: number | null; disk_used_percent: number | null; load_1: number | null; health_ok: boolean }
interface StoragePreview { scanned_at: string; note: string; areas: { path: string; size_mb: number | null; status: string; reason: string }[]; candidates: { path: string; size_mb: number; status: string; reason: string }[] }

function tone(ok: boolean): string { return ok ? "text-emerald-600" : "text-red-600" }

export default function BetaReadiness() {
  const { props } = usePage<{ auth?: { user?: { role?: string } } }>();
  const [data, setData] = useState<ReadinessData | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [storage, setStorage] = useState<StoragePreview | null>(null);
  const [scanning, setScanning] = useState(false);
  const isSuperAdmin = props.auth?.user?.role === "super_admin";

  const load = useCallback(async () => {
    setLoading(true);
    try { setData(await api.request<ReadinessData>("/beta-readiness")); }
    finally { setLoading(false); }
  }, []);

  useEffect(() => { if (!isSuperAdmin) return; void load(); const timer = window.setInterval(() => void load(), 15000); return () => window.clearInterval(timer); }, [isSuperAdmin, load]);

  async function scanStorage() {
    setScanning(true);
    try { setStorage(await api.request<StoragePreview>("/beta-readiness/storage-preview")); }
    finally { setScanning(false); }
  }

  async function saveChecklist(items: ChecklistItem[]) {
    setData((current) => current ? { ...current, checklist: items } : current);
    setSaving(true);
    try { await api.request<{ ok: boolean }>("/beta-readiness/checklist", { method: "PUT", body: JSON.stringify({ checklist: Object.fromEntries(items.map((item) => [item.key, item.complete])) }) }); await load(); }
    finally { setSaving(false); }
  }

  if (!isSuperAdmin) return <AppLayout><Head title="Beta Readiness" /><div className="flex min-h-[60vh] items-center justify-center text-muted-foreground">This dashboard is restricted to System Admin.</div></AppLayout>;

  return <AppLayout>
    <Head title="Beta Readiness — MyIPStrategy" />
    <PageHeader eyebrow="System Admin" title="Beta Readiness" description="Daily production health, beta test evidence, backup status, and release safeguards" actions={<button onClick={() => void load()} className="inline-flex h-9 items-center gap-2 rounded-md border border-border px-3 text-sm hover:bg-muted/40"><RefreshCw className="h-4 w-4" />Refresh</button>} />
    <div className="space-y-5 px-8 py-6">
      {loading && !data ? <div className="py-20 text-center text-muted-foreground">Loading readiness data…</div> : data && <>
        <div className="grid gap-4 md:grid-cols-4">
          <Metric icon={<Activity className="h-5 w-5" />} label="Overall health" value={data.health.ok ? "Healthy" : "Needs attention"} ok={data.health.ok} />
          <Metric icon={<Server className="h-5 w-5" />} label="Memory used" value={data.server.memory.used_percent === null ? "Unknown" : `${data.server.memory.used_percent}%`} ok={data.server.memory.used_percent === null || data.server.memory.used_percent < 85} />
          <Metric icon={<HardDrive className="h-5 w-5" />} label="Disk used" value={data.server.disk_used_percent === null ? "Unknown" : `${data.server.disk_used_percent}%`} ok={data.server.disk_used_percent === null || data.server.disk_used_percent < 90} />
          <Metric icon={<Database className="h-5 w-5" />} label="Latest backup" value={!data.backup.available ? "Missing" : `${data.backup.age_hours}h ago`} ok={data.backup.available && (data.backup.age_hours ?? 999) < 24} />
        </div>

        {data.server.attention.length > 0 && <Card className="border-amber-300 bg-amber-50/40"><CardHeader><CardTitle className="text-amber-900">What needs attention</CardTitle><p className="text-xs text-amber-800">These are explanations and recommended next actions. No server action is run automatically.</p></CardHeader><CardContent className="space-y-3">{data.server.attention.map((item) => <div key={item.code} className="rounded-lg border border-amber-200 bg-white p-3"><p className="text-sm font-semibold text-amber-900">{item.title}</p><p className="mt-1 text-sm text-foreground">{item.detail}</p><p className="mt-1 text-xs text-muted-foreground"><span className="font-semibold">Recommended:</span> {item.action}</p></div>)}</CardContent></Card>}

        <div className="grid gap-5 lg:grid-cols-2">
          <Card><CardHeader><CardTitle className="flex items-center gap-2"><Activity className="h-4 w-4 text-gold" />Live checks</CardTitle></CardHeader><CardContent className="space-y-2">{data.health.checks.map((check) => <div key={check.name} className="flex items-start justify-between gap-3 rounded-lg border border-border/60 p-3"><div><p className="text-sm font-medium">{check.name}</p><p className="text-xs text-muted-foreground">{check.detail}</p></div>{check.ok ? <CheckCircle2 className="mt-0.5 h-4 w-4 text-emerald-600" /> : <XCircle className="mt-0.5 h-4 w-4 text-red-600" />}</div>)}<p className="pt-2 text-xs text-muted-foreground">Open incidents: {data.health.open_incidents} · Failed jobs in 24h: {data.health.failed_jobs_24h}</p></CardContent></Card>
          <Card><CardHeader><CardTitle className="flex items-center gap-2"><Server className="h-4 w-4 text-gold" />Server and daily report</CardTitle></CardHeader><CardContent className="grid gap-3 text-sm sm:grid-cols-2"><Info label="Load average" value={data.server.load_average.map((v) => v.toFixed(2)).join(" / ") || "Unavailable"} /><Info label="RAM" value={`${data.server.memory.available_mb ?? "?"} MB available of ${data.server.memory.total_mb ?? "?"} MB`} /><Info label="Swap" value={`${data.server.memory.swap_used_percent ?? "?"}% used`} /><Info label="Daily report" value={data.daily_report.last_sent_on ?? "Not recorded"} /><Info label="Schedule" value={data.daily_report.scheduled_time} /><Info label="Backup size" value={data.backup.size_mb === null ? "Unavailable" : `${data.backup.size_mb} MB`} /></CardContent></Card>
        </div>

        <Card><CardHeader><CardTitle className="flex items-center gap-2"><Server className="h-4 w-4 text-gold" />Swap management</CardTitle><p className="text-xs text-muted-foreground">Current swappiness: {data.server.swap_policy.current ?? "unknown"}. Recommended policy: {data.server.swap_policy.recommended}. Automatic swap clearing is disabled.</p></CardHeader><CardContent><p className="rounded-lg border border-amber-200 bg-amber-50/50 p-3 text-sm text-amber-900">{data.server.swap_policy.explanation}</p><div className="mt-4 space-y-2">{data.server.swap_processes.length === 0 ? <p className="text-sm text-muted-foreground">No process-level swap usage was visible.</p> : data.server.swap_processes.map((process) => <div key={process.pid} className="flex items-start justify-between gap-3 rounded-lg border border-border/60 p-3"><div className="min-w-0"><p className="text-sm font-medium">{process.name} <span className="font-mono text-xs text-muted-foreground">PID {process.pid}</span></p><p className="truncate font-mono text-xs text-muted-foreground">{process.command || "command unavailable"}</p></div><span className="shrink-0 text-sm font-semibold">{process.swap_mb} MB</span></div>)}</div></CardContent></Card>

        <Card><CardHeader><CardTitle className="flex items-center justify-between gap-3"><span className="flex items-center gap-2"><Activity className="h-4 w-4 text-gold" />24-hour trend</span><span className="text-xs font-normal text-muted-foreground">Snapshots are collected every minute</span></CardTitle></CardHeader><CardContent><Trend label="RAM used" points={data.history.map((point) => point.memory_used_percent)} /><Trend label="Swap used" points={data.history.map((point) => point.swap_used_percent)} /><Trend label="Disk used" points={data.history.map((point) => point.disk_used_percent)} /></CardContent></Card>

        <Card><CardHeader><CardTitle className="flex items-center justify-between gap-3"><span className="flex items-center gap-2"><HardDrive className="h-4 w-4 text-gold" />Storage investigation</span><button onClick={() => void scanStorage()} disabled={scanning} className="inline-flex items-center gap-2 rounded-md border border-border px-3 py-2 text-sm hover:bg-muted/40 disabled:opacity-60"><ScanSearch className="h-4 w-4" />{scanning ? "Scanning…" : "Scan storage"}</button></CardTitle><p className="text-xs text-muted-foreground">Preview only. Nothing is deleted. Protected areas are reported but cannot be removed here.</p></CardHeader><CardContent>{storage ? <><div className="grid gap-2 md:grid-cols-3">{storage.areas.map((area) => <div key={area.path} className="rounded-lg border border-border/60 p-3"><p className="font-mono text-xs">{area.path}</p><p className="mt-1 text-lg font-semibold">{area.size_mb === null ? "Unavailable" : `${area.size_mb.toLocaleString("en-IN")} MB`}</p><p className="mt-1 text-xs text-muted-foreground">{area.reason}</p></div>)}</div><div className="mt-4 space-y-2">{storage.candidates.length === 0 ? <p className="text-sm text-muted-foreground">No safe preview candidates found.</p> : storage.candidates.map((candidate) => <div key={candidate.path} className="rounded-lg border border-border/60 p-3"><div className="flex items-center justify-between gap-3"><p className="break-all font-mono text-xs">{candidate.path}</p><span className="shrink-0 text-sm font-semibold">{candidate.size_mb} MB</span></div><p className="mt-1 text-xs text-muted-foreground">{candidate.reason} Deletion is disabled in this release.</p></div>)}</div></> : <p className="text-sm text-muted-foreground">Run a scan to see what occupies the main storage areas and which old files are safe candidates for later review.</p>}</CardContent></Card>

        <Card><CardHeader><CardTitle className="flex items-center gap-2"><ShieldCheck className="h-4 w-4 text-gold" />Beta release checklist</CardTitle><p className="text-xs text-muted-foreground">Check each item only after it has been tested or verified. Updates are recorded in the audit log.</p></CardHeader><CardContent className="grid gap-2 md:grid-cols-2">{data.checklist.map((item) => <label key={item.key} className="flex cursor-pointer items-center gap-3 rounded-lg border border-border/60 p-3 text-sm"><input type="checkbox" checked={item.complete} disabled={saving} onChange={(event) => void saveChecklist(data.checklist.map((current) => current.key === item.key ? { ...current, complete: event.target.checked } : current))} className="h-4 w-4 accent-[hsl(var(--gold))]" /><span className={item.complete ? "text-emerald-700" : "text-foreground"}>{item.label}</span></label>)}<p className="col-span-full pt-2 text-xs text-muted-foreground">Last updated: {data.checklist_updated_at ? new Date(data.checklist_updated_at).toLocaleString("en-IN") : "Never"}{data.checklist_updated_by ? ` by ${data.checklist_updated_by}` : ""}</p></CardContent></Card>

        <Card><CardHeader><CardTitle className="flex items-center gap-2"><Database className="h-4 w-4 text-gold" />Current portal data</CardTitle></CardHeader><CardContent className="grid gap-3 sm:grid-cols-4"><Info label="Active users" value={data.data.active_users.toLocaleString("en-IN")} /><Info label="Active clients" value={data.data.active_clients.toLocaleString("en-IN")} /><Info label="Cases" value={data.data.cases.toLocaleString("en-IN")} /><Info label="Audit entries / 7d" value={data.data.audit_entries_7d.toLocaleString("en-IN")} /></CardContent></Card>
      </>}
    </div>
  </AppLayout>;
}

function Metric({ icon, label, value, ok }: { icon: ReactNode; label: string; value: string; ok: boolean }) { return <Card><CardContent className="flex items-center gap-3 p-5"><div className={ok ? "rounded-lg bg-emerald-500/10 p-2 text-emerald-600" : "rounded-lg bg-red-500/10 p-2 text-red-600"}>{icon}</div><div><p className="text-xs uppercase tracking-wider text-muted-foreground">{label}</p><p className={`font-display text-xl font-semibold ${tone(ok)}`}>{value}</p></div></CardContent></Card> }
function Info({ label, value }: { label: string; value: string }) { return <div className="rounded-lg border border-border/60 p-3"><p className="text-xs text-muted-foreground">{label}</p><p className="mt-1 font-mono text-sm">{value}</p></div> }
function Trend({ label, points }: { label: string; points: Array<number | null> }) { const valid = points.filter((point): point is number => point !== null); const latest = valid.at(-1); const max = Math.max(100, ...valid); return <div className="mb-3"><div className="mb-1 flex justify-between text-xs text-muted-foreground"><span>{label}</span><span>{latest === undefined ? "No data" : `${latest}% now`}</span></div><div className="flex h-8 items-end gap-px overflow-hidden rounded bg-muted/50 px-1">{valid.slice(-120).map((point, index) => <span key={`${label}-${index}`} className="min-w-[2px] flex-1 rounded-t bg-blue-500/70" style={{ height: `${Math.max(3, (point / max) * 100)}%` }} />)}</div></div> }
