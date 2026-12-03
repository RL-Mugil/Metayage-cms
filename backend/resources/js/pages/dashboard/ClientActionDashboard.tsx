import { Head, Link, router, usePage } from "@inertiajs/react"
import { useEffect, useMemo, useState } from "react"
import { motion, useReducedMotion } from "framer-motion"
import { AlertTriangle, ArrowUpRight, Briefcase, CheckSquare, Clock, Download, FileText, Inbox, Loader2, Wallet } from "lucide-react"
import AppLayout from "@/layouts/AppLayout"
import { KpiTile } from "@/components/modern/kpi-tile"
import { GlassCard, staggerParent } from "@/components/modern/glass-card"
import { Ring3D } from "@/components/modern/ring-3d"
import { SegmentTabs } from "@/components/modern/segment-tabs"
import { AnimatedNumber } from "@/components/modern/animated-number"
import { ActionItemRow, type ActionItem, RenewalApproveModal } from "@/components/action-item-row"
import { AskDialog, type Ask } from "@/components/client/client-hub"
import { ServiceLine } from "@/components/service-line"
import { DeadlineDrillModal, type DeadlineBucket } from "@/components/dashboard/deadline-drill"
import { ReportDownloadDialog, type ReportDownloadTarget } from "@/components/reports/report-download-dialog"
import { ClientTaskPanel, TaskOwnerBadge, taskIsOpen, type ClientTask } from "@/components/client/client-task-panel"
import { AttentionHeader } from "@/components/dashboard/attention-header"
import { MiniPager, useMiniPager } from "@/components/mini-pager"
import { useServiceExplainer } from "@/lib/service-explainer"
import { useClientBilling } from "@/components/client/client-billing-panel"
import { api } from "@/lib/api-client"
import { fmtDate } from "@/lib/date-utils"
import { ClientDashTabBody, timeGreeting, useClientDashTabs } from "@/components/client/client-dashboard-tabs"

type Focus = "you" | "us" | "cases" | "tasks"
type CaseRow = { id: number; status?: string; project_name?: string; docket_number?: string; hard_deadline?: string; stages?: { status?: string; stage_name?: string }[] }

const colors = ["#10b981", "#f59e0b", "#3b82f6", "#8b5cf6", "#64748b", "#ef4444"]

const CLIENT_DASHBOARD_REPORT: ReportDownloadTarget = {
  id: "dashboard-summary", name: "Your dashboard report", icon: FileText, clientFilter: false, noDates: true, clientSigner: true,
  description: "Your billing, deadlines (yours and ours), what is waiting on you, your portfolio and tasks, as at today. PDF, Excel with charts, or CSV.",
}

function TaskRow({ task, onOpen }: { task: ClientTask; onOpen: (t: ClientTask) => void }) {
  return <button onClick={() => onOpen(task)} className="flex w-full items-start gap-2 rounded-lg border border-border/50 bg-background/50 p-2.5 text-left hover:border-gold/40">
    <span className="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-gold" />
    <span className="min-w-0 flex-1">
      <span className="flex flex-wrap items-center gap-1.5"><span className="truncate text-[13px] font-medium">{task.title}</span><TaskOwnerBadge task={task} /></span>
      <span className="block truncate text-[11px] text-muted-foreground"><ServiceLine docket={task.project?.docket_number} service={task.service} />{task.due_date ? ` · due ${fmtDate(task.due_date)}` : ""}</span>
    </span>
    <span className="shrink-0 rounded-md border border-border px-2 py-1 text-[11px]">{task.owner === "client" && taskIsOpen(task) ? "Do this" : task.owner === "client" ? "View" : "Ask us"}</span>
  </button>
}

function ClientTicker({ items, cases }: { items: ActionItem[]; cases: CaseRow[] }) {
  const reduce = useReducedMotion()
  const explain = useServiceExplainer()
  const entries = [
    ...items.slice(0, 8).map((item) => `${item.service_label ?? item.docket_number}${item.project_name ? ` — ${item.project_name}` : ""} · ${item.waiting_on === "you" ? "waiting on you" : "with us"}: ${item.pending_action}`),
    ...cases.slice(0, 8).map((item) => `${explain(item.docket_number)?.label ?? item.docket_number ?? "Case"}${item.project_name ? ` — ${item.project_name}` : ""} · ${item.status ?? "In progress"}`),
  ]
  if (!entries.length) return null
  const stream = [...entries, ...entries]
  return <div className="glass flex shrink-0 items-center gap-3 overflow-hidden rounded-2xl px-3 py-2 text-[11px]">
    <span className="flex shrink-0 items-center gap-1.5 font-semibold uppercase tracking-wider text-gold"><Clock className="h-3.5 w-3.5" />This week</span>
    <div className="group min-w-0 overflow-hidden"><div className={`flex w-max gap-5 whitespace-nowrap ${reduce ? "" : "animate-[ticker_60s_linear_infinite] group-hover:[animation-play-state:paused]"}`}>
      {stream.map((entry, index) => <span key={`${entry}-${index}`} className="inline-flex items-center gap-2 text-muted-foreground"><span className="h-1.5 w-1.5 rounded-full bg-blue-500" />{entry}</span>)}
    </div></div>
  </div>
}

export function ClientActionDashboard() {
  const { props } = usePage() as any
  const [metrics, setMetrics] = useState<Record<string, any> | null>(null)
  const [cases, setCases] = useState<CaseRow[]>([])
  const [tasks, setTasks] = useState<ClientTask[]>([])
  const [approvalsWaiting, setApprovalsWaiting] = useState(0)
  const [focus, setFocus] = useState<Focus>("you")
  const [asking, setAsking] = useState<Ask | null>(null)
  const [openTask, setOpenTask] = useState<ClientTask | null>(null)
  const [drill, setDrill] = useState<DeadlineBucket | null>(null)
  const [exporting, setExporting] = useState(false)
  const canExport = (props.auth?.user?.client_access ?? []).includes("reports")
  const { tab, tabBar, showRenewals } = useClientDashTabs()
  const [renewalItem, setRenewalItem] = useState<ActionItem | null>(null)
  const { data: billing } = useClientBilling()
  const feeRates = props.systemSettings?.renewal_fee_rates ?? { government_fee: 0, professional_fee: 0, currency: "INR" }
  const canApprove = (props.auth?.user?.client_access ?? []).includes("renewals")

  const load = () => api.getDashboardMetrics().then((m: any) => setMetrics(m?.metrics ?? {})).catch(() => setMetrics({}))
  useEffect(() => {
    load()
    api.request<any>("/projects?per_page=500").then((r) => setCases(Array.isArray(r) ? r : r?.data ?? [])).catch(() => setCases([]))
    api.getTasks().then((r: any) => setTasks(Array.isArray(r) ? r : r?.data ?? [])).catch(() => setTasks([]))
    api.request<any>("/approvals?per_page=200").then((r) => setApprovalsWaiting((r?.data ?? []).filter((a: any) => a.status === "pending").length)).catch(() => {})
  }, [])

  const items: ActionItem[] = metrics?.action_items ?? []
  // Split by who has to act: what is waiting on the client, and what is with us (status only, with a way to ask).
  const mine = items.filter((item) => item.owner === "client")
  const ours = items.filter((item) => item.owner !== "client")
  const myTasks = tasks.filter((t) => t.owner === "client" && taskIsOpen(t))
  const ourTasks = tasks.filter((t) => t.owner !== "client" && taskIsOpen(t))
  const renewals = mine.filter((item) => item.is_renewal)
  const [query, setQuery] = useState("")
  const needle = query.trim().toLowerCase()
  const has = (...v: unknown[]) => !needle || v.some((x) => String(x ?? "").toLowerCase().includes(needle))
  type AttentionRow = { kind: "action"; item: ActionItem } | { kind: "task"; task: ClientTask } | { kind: "case"; item: CaseRow }
  const actionRow = (item: ActionItem): AttentionRow => ({ kind: "action", item })
  const taskRow = (task: ClientTask): AttentionRow => ({ kind: "task", task })
  const matchesAction = (i: ActionItem) => has(i.docket_number, i.project_name, i.pending_action, i.service_label, i.plain_status)
  const matchesTask = (t: ClientTask) => has(t.title, t.project?.docket_number, t.project?.project_name, t.service?.label, t.status)
  const rows: AttentionRow[] = focus === "you" ? [...mine.filter(matchesAction).map(actionRow), ...myTasks.filter(matchesTask).map(taskRow)]
    : focus === "us" ? [...ours.filter(matchesAction).map(actionRow), ...ourTasks.filter(matchesTask).map(taskRow)]
    : focus === "cases" ? cases.filter((c) => has(c.docket_number, c.project_name, c.status)).map((item): AttentionRow => ({ kind: "case", item }))
    : tasks.filter(matchesTask).map(taskRow)
  const pager = useMiniPager<AttentionRow>(rows, 5)
  useEffect(() => { pager.setPage(1) }, [focus, needle])
  const active = cases.filter((item) => !["Closed", "Abandoned", "Granted", "Completed"].includes(item.status ?? "")).length
  const statusMix = useMemo(() => {
    const map = new Map<string, number>()
    cases.forEach((item) => map.set(item.status || "Other", (map.get(item.status || "Other") ?? 0) + 1))
    return [...map.entries()].map(([name, value], index) => ({ code: name, name, value, color: colors[index % colors.length] }))
  }, [cases])
  const net = Number(billing?.summary.total_receivable ?? 0)
  const received = Number(billing?.summary.received ?? 0)

  if (!metrics) return <AppLayout><Head title="Dashboard" /><div className="flex h-[60vh] items-center justify-center"><Loader2 className="h-8 w-8 animate-spin text-gold" /></div></AppLayout>

  return <AppLayout><Head title="Dashboard" />
    {asking && <AskDialog ask={asking} onClose={() => setAsking(null)} />}
    {drill && <DeadlineDrillModal bucket={drill} client onClose={() => setDrill(null)} />}
    {exporting && <ReportDownloadDialog report={CLIENT_DASHBOARD_REPORT} onClose={() => setExporting(false)} />}
    {openTask && <ClientTaskPanel task={openTask} onClose={() => setOpenTask(null)} onChanged={(u) => setTasks((prev) => prev.map((x) => x.id === u.id ? { ...x, ...u } : x))} />}
    {renewalItem && <RenewalApproveModal item={renewalItem} feeRates={feeRates} canApprove={canApprove} onClose={() => setRenewalItem(null)} onApproved={load} />}
    <div className="surface-mesh flex min-h-[calc(100dvh-3.5rem)] flex-col fit:h-[calc(100dvh-3.5rem)] fit:overflow-hidden">
      <header className="flex shrink-0 flex-wrap items-center gap-x-4 gap-y-2 px-4 pt-4 pb-3 sm:px-6">
        <div className="mr-auto min-w-0"><p className="text-[10px] font-semibold uppercase tracking-[0.18em] text-gold">Your account</p><h1 className="truncate font-display text-xl font-semibold sm:text-2xl">{timeGreeting()}, <span className="text-gold">{props.auth?.user?.name ?? "there"}</span></h1><p className="truncate text-xs text-muted-foreground">{cases.length} cases in your portfolio · {net > 0 ? `₹${(net / 100000).toFixed(2)} L outstanding` : "No balance outstanding"}</p></div>
        {tabBar}
        <button onClick={() => router.visit("/financial")} className="inline-flex items-center gap-2 rounded-xl border border-border bg-background/70 px-3 py-2 text-xs font-semibold shadow-sm hover:border-gold/60"><FileText className="h-4 w-4" />Statement</button>
        {canExport && <button onClick={() => setExporting(true)} title="Export this dashboard as PDF, Excel or CSV, signed or as a draft" className="inline-flex items-center gap-2 rounded-xl border border-border bg-background/70 px-3 py-2 text-xs font-semibold shadow-sm hover:border-gold/60"><Download className="h-4 w-4" />Export</button>}
      </header>
      <main className="min-h-0 flex-1 px-4 pb-4 sm:px-6 fit:overflow-hidden">
        {tab !== "overview" ? <ClientDashTabBody tab={tab} showRenewals={showRenewals} /> :
        <motion.div variants={staggerParent} initial="hidden" animate="show" className="flex flex-col gap-3 fit:grid fit:h-full fit:grid-rows-[auto_minmax(0,1fr)_auto]">
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
            <KpiTile label="Active cases" value={active} icon={Briefcase} accent="blue" subtitle={`${cases.length} cases in all`} onClick={() => router.visit("/projects")} />
            <KpiTile label="Waiting on you" value={mine.length + myTasks.length} icon={Inbox} accent={mine.length + myTasks.length ? "gold" : "slate"} subtitle={ours.length + ourTasks.length ? `${ours.length + ourTasks.length} more with us` : "Approvals, decisions and questions"} onClick={() => setFocus("you")} />
            <KpiTile label="Approvals" value={approvalsWaiting} icon={CheckSquare} accent="violet" subtitle="Requests to review" onClick={() => router.visit("/approvals")} />
            <KpiTile label="Renewals due" value={renewals.length} icon={AlertTriangle} accent={renewals.length ? "rose" : "slate"} subtitle="Review upcoming fees" />
            <KpiTile label="Total payable" value={Math.abs(net)} format="inr" icon={Wallet} accent={net > 0.009 ? "rose" : "emerald"} subtitle={billing ? `Paid ₹${(received / 100000).toFixed(2)} L` : null} onClick={() => router.visit("/financial")} />
          </div>
          <div className="grid min-h-0 gap-3 lg:grid-cols-12">
            <div className="flex min-h-0 flex-col gap-3 lg:col-span-3">
              <GlassCard title="Statutory deadline risk" icon={<AlertTriangle className="h-4 w-4 text-gold" />} subtitle="Only deadlines on your cases, split between you and us" className="shrink-0">
                <div className="grid grid-cols-2 gap-2 px-3 pb-2">
                  {([["overdue", "Overdue", "rose"], ["next_7_days", "Next 7 days", "blue"], ["unreviewed", "Being verified", "slate"], ["critical", "Critical", "rose"]] as const).map(([key, label, tone]) => {
                    const total = Number(metrics.deadline_risk?.[key] ?? 0)
                    const split = metrics.deadline_risk?.by_owner?.[key] as { us: number; client: number } | undefined
                    const hot = tone === "rose" && total > 0
                    return <button key={key} disabled={!total} onClick={() => setDrill(key)} title={total ? "Show these deadlines" : undefined}
                      className={`rounded-xl border p-2.5 text-left transition-colors ${hot ? "border-rose-500/25 bg-rose-500/10" : tone === "blue" ? "border-blue-500/25 bg-blue-500/10" : "border-border/60 bg-background/60"} ${total ? "hover:border-gold/50" : "cursor-default opacity-80"}`}>
                      <p className={`font-display text-2xl font-semibold leading-none ${hot ? "text-rose-600" : tone === "blue" ? "text-blue-600" : ""}`}>{total}</p>
                      <p className="mt-1 text-[10px] uppercase tracking-wider text-muted-foreground">{label}</p>
                      {split && total > 0 && <p className="mt-0.5 text-[10px] text-muted-foreground">You {split.client} · Us {split.us}</p>}
                    </button>
                  })}
                </div>
                <div className="space-y-1 px-3 pb-3 text-[11px] text-muted-foreground">
                  {metrics.deadline_risk?.next_due && <p>Next deadline <span className="font-mono text-foreground">{fmtDate(metrics.deadline_risk.next_due)}</span> · {Number(metrics.deadline_risk.due_30_days ?? 0)} due within 30 days</p>}
                  {Number(metrics.deadline_risk?.unreviewed_detail?.count ?? 0) > 0 && <p><span className="font-medium text-foreground">Being verified:</span> {metrics.deadline_risk.unreviewed_detail.count} date{metrics.deadline_risk.unreviewed_detail.count === 1 ? "" : "s"} our attorneys are still confirming{metrics.deadline_risk.unreviewed_detail.earliest_due ? `, earliest ${fmtDate(metrics.deadline_risk.unreviewed_detail.earliest_due)}` : ""}. They are tracked now and will be final once confirmed.</p>}
                  {Number(metrics.deadline_risk?.renewals?.overdue ?? 0) + Number(metrics.deadline_risk?.renewals?.next_7_days ?? 0) > 0 && <p>Includes {Number(metrics.deadline_risk.renewals.overdue) + Number(metrics.deadline_risk.renewals.next_7_days)} renewal fee(s) waiting on you.</p>}
                </div>
              </GlassCard>
              <GlassCard title="Billing overview" subtitle="Your invoices, payments and balance" className="min-h-[190px] fit:min-h-0 flex-1"><div className="flex h-full flex-col justify-center gap-2 px-3 pb-3"><div className="flex items-center justify-center"><Ring3D data={[{ code: "outstanding", name: "Outstanding", value: Math.max(0, net), color: "#2563eb" }, { code: "received", name: "Received", value: Math.max(0, received), color: "#10b981" }]} total={Math.max(0, net + received)} label="Outstanding + Received" format="inr" size={130} thickness={18} /></div><div className="grid grid-cols-3 gap-1.5 text-[11px]"><Link href="/financial" className="rounded-lg bg-blue-500/10 p-1.5 hover:bg-blue-500/15"><span className="block truncate text-muted-foreground">Unpaid invoices</span><strong>₹{(Number(billing?.summary.unpaid_invoices ?? 0) / 100000).toFixed(2)} L</strong></Link><Link href="/financial" className="rounded-lg bg-violet-500/10 p-1.5 hover:bg-violet-500/15"><span className="block truncate text-muted-foreground">Proformas</span><strong>₹{(Number(billing?.summary.quoted ?? 0) / 100000).toFixed(2)} L</strong></Link><Link href="/pending-payments" className="rounded-lg bg-rose-500/10 p-1.5 hover:bg-rose-500/15"><span className="block truncate text-muted-foreground">Overdue</span><strong>{Number(billing?.summary.overdue ?? 0).toLocaleString("en-IN")}</strong></Link></div></div></GlassCard>
            </div>
            <GlassCard title="Case mix" subtitle="Your cases by current status" className="min-h-[300px] fit:min-h-0 lg:col-span-5"><div className="flex h-full items-center justify-center px-4 pb-4"><Ring3D data={statusMix} total={cases.length} label="cases" size={210} thickness={26} /></div></GlassCard>
            <GlassCard className="min-h-[300px] fit:min-h-0 lg:col-span-4" bodyClassName="flex flex-col">
              <AttentionHeader value={focus} onChange={setFocus} query={query} onQuery={setQuery} placeholder="Search UIN, title, action…"
                options={[{ value: "you", label: "On you", badge: mine.length + myTasks.length }, { value: "us", label: "With us", badge: ours.length + ourTasks.length }, { value: "cases", label: "Cases", badge: cases.length }, { value: "tasks", label: "Tasks", badge: tasks.length }]} />
              <div className="thin-scrollbar min-h-0 flex-1 overflow-y-auto px-3 pb-2">
                <div className="space-y-2">
                  {pager.pageItems.map((row) => {
                    if (row.kind === "task") return <TaskRow key={`t${row.task.id}`} task={row.task} onOpen={setOpenTask} />
                    if (row.kind === "case") {
                      const item = row.item
                      return <button key={`c${item.id}`} onClick={() => router.visit(`/projects/${item.id}`)} className="flex w-full items-center justify-between gap-2 rounded-lg px-1.5 py-2 text-left hover:bg-muted/50"><div className="min-w-0"><p className="truncate text-[13px] font-medium">{item.project_name ?? "Case"}</p><p className="truncate text-[11px] text-muted-foreground"><ServiceLine docket={item.docket_number} /> · {item.status ?? "In progress"}</p></div><span className="shrink-0 font-mono text-[11px] text-muted-foreground">{item.hard_deadline ? fmtDate(item.hard_deadline) : ""}</span></button>
                    }
                    const item = row.item
                    return <ActionItemRow key={`a${item.id}`} item={item} onRenewClick={setRenewalItem}
                      expandedExtra={item.owner !== "client" ? (
                        <span className="flex flex-wrap gap-1.5 pt-1">
                          <button onClick={() => setAsking({ kind: "update", ref: item.service_label ?? item.docket_number, projectId: item.id, heading: `Ask for an update: ${item.service_label ?? item.docket_number}`, preset: `Could you share an update on ${item.service_label ?? "this matter"} (${item.docket_number})?` })} className="rounded-md border border-border px-2 py-1 text-[11px] text-foreground hover:bg-muted">Ask for update</button>
                          <button onClick={() => setAsking({ kind: "deadline_request", ref: item.docket_number, projectId: item.id, heading: `Request a date: ${item.service_label ?? item.docket_number}`, preset: `Could we agree a target date for ${item.service_label ?? "this matter"} (${item.docket_number})? I would like it by: ` })} className="rounded-md border border-border px-2 py-1 text-[11px] text-foreground hover:bg-muted">Request a date</button>
                        </span>
                      ) : item.finance_relevant ? <Link href="/pending-payments?doc=invoices" className="inline-flex items-center gap-1 pt-1 text-[11px] font-medium text-gold hover:underline">Pay / upload proof <ArrowUpRight className="h-3 w-3" /></Link> : undefined} />
                  })}
                  {pager.total === 0 && <p className="py-10 text-center text-sm text-muted-foreground">{needle ? "Nothing matches your search." : focus === "you" ? "Nothing is waiting on you right now." : focus === "us" ? "Nothing is pending with us." : focus === "cases" ? "No cases yet." : "No tasks."}</p>}
                </div>
              </div>
              <MiniPager page={pager.page} totalPages={pager.totalPages} pageSize={pager.pageSize} total={pager.total} onPageChange={pager.setPage} onPageSizeChange={pager.setPageSize} sizeOptions={[5, 10, 20]} />
            </GlassCard>
          </div>
          <ClientTicker items={items} cases={cases} />
        </motion.div>}
      </main>
    </div>
  </AppLayout>
}
