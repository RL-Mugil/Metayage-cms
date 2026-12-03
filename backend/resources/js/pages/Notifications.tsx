import { Head, router } from "@inertiajs/react";
import { useCallback, useEffect, useState } from "react";
import { AlertTriangle, Bell, Check, CheckSquare, ClipboardCheck, Loader2, MessageSquare, Settings, Wallet, X } from "lucide-react";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { MiniPager } from "@/components/mini-pager";
import { api } from "@/lib/api-client";

type Category = "payments" | "deadlines" | "tasks" | "messages" | "approvals" | "system";
type Filter = "all" | "unread" | Category;

interface Notif {
  id: number;
  type: string;
  category: Category;
  title: string;
  description: string;
  meta?: Record<string, any>;
  action_url?: string | null;
  read: boolean;
  created_at: string;
}

interface Page { data: Notif[]; total: number; counts: Record<string, number>; last_page: number }

const CATEGORY: Record<Category, { label: string; icon: React.ComponentType<{ className?: string }>; color: string; ring: string }> = {
  payments:  { label: "Payments",  icon: Wallet,         color: "text-emerald-500", ring: "bg-emerald-500/10" },
  deadlines: { label: "Deadlines", icon: AlertTriangle,  color: "text-red-500",     ring: "bg-red-500/10" },
  tasks:     { label: "Tasks",     icon: CheckSquare,    color: "text-blue-500",    ring: "bg-blue-500/10" },
  messages:  { label: "Messages",  icon: MessageSquare,  color: "text-violet-500",  ring: "bg-violet-500/10" },
  approvals: { label: "Approvals", icon: ClipboardCheck, color: "text-amber-500",   ring: "bg-amber-500/10" },
  system:    { label: "System",    icon: Settings,       color: "text-muted-foreground", ring: "bg-muted" },
};

const TABS: { value: Filter; label: string }[] = [
  { value: "all", label: "All" }, { value: "unread", label: "Unread" },
  { value: "payments", label: "Payments" }, { value: "deadlines", label: "Deadlines" }, { value: "tasks", label: "Tasks" },
  { value: "messages", label: "Messages" }, { value: "approvals", label: "Approvals" }, { value: "system", label: "System" },
];

function timeAgo(ts: string): string {
  const mins = Math.floor((Date.now() - new Date(ts).getTime()) / 60000);
  if (mins < 1) return "Just now";
  if (mins < 60) return `${mins} min ago`;
  const hrs = Math.floor(mins / 60);
  if (hrs < 24) return `${hrs} hour${hrs > 1 ? "s" : ""} ago`;
  const days = Math.floor(hrs / 24);
  return `${days} day${days > 1 ? "s" : ""} ago`;
}

export default function Notifications() {
  const [page, setPage] = useState<Page>({ data: [], total: 0, counts: {}, last_page: 1 });
  const [loading, setLoading] = useState(true);
  const [filter, setFilter] = useState<Filter>("all");
  const [pageNo, setPageNo] = useState(1);
  const [perPage, setPerPage] = useState(10);
  const [tick, setTick] = useState(0);

  const load = useCallback(() => {
    setLoading(true);
    const q = new URLSearchParams({ page: String(pageNo), per_page: String(perPage) });
    if (filter === "unread") q.set("unread", "1");
    else if (filter !== "all") q.set("category", filter);
    api.request<any>(`/notifications?${q.toString()}`)
      .then((res) => setPage({
        total: res.total ?? 0, counts: res.counts ?? {}, last_page: res.last_page ?? 1,
        data: (res.data ?? []).map((n: any): Notif => ({
          id: n.id, type: n.type ?? "system", category: (n.category ?? "system") as Category, title: n.title,
          description: n.description ?? n.message ?? "", meta: n.meta, action_url: n.action_url ?? null, read: !!n.read, created_at: n.created_at,
        })),
      }))
      .catch(() => {})
      .finally(() => setLoading(false));
  }, [filter, pageNo, perPage]);

  useEffect(() => { load(); }, [load, tick]);

  const unread = page.counts.unread ?? 0;

  async function markAllRead() {
    await api.markAllNotificationsRead().catch(() => {});
    setTick((t) => t + 1);
  }
  async function openNotif(n: Notif) {
    if (!n.read) { await api.markNotificationRead(n.id).catch(() => {}); setPage((p) => ({ ...p, data: p.data.map((x) => x.id === n.id ? { ...x, read: true } : x) })); }
    if (n.action_url) router.visit(n.action_url);
  }
  async function dismiss(id: number) {
    await api.dismissNotification(id).catch(() => {});
    setTick((t) => t + 1);
  }

  return (
    <AppLayout>
      <Head title="Notifications" />
      <PageHeader
        eyebrow="Engagement"
        title="Notifications"
        description="Payments, deadlines, tasks, messages and approvals in one place"
        actions={unread > 0 ? <Button variant="outline" size="sm" onClick={markAllRead}><Check className="h-4 w-4 mr-2" /> Mark all read</Button> : undefined}
      />

      <div className="space-y-4 px-4 py-4 sm:px-8 sm:py-5">
        {/* Filter tabs: one scrolling row, badge = how many in that group */}
        <div className="no-scrollbar flex flex-nowrap items-center gap-2 overflow-x-auto pb-1">
          {TABS.map((t) => {
            const n = t.value === "all" ? page.counts.all : page.counts[t.value];
            const active = filter === t.value;
            return (
              <button key={t.value} onClick={() => { setFilter(t.value); setPageNo(1); }}
                className={`flex shrink-0 items-center gap-1.5 rounded-full border px-4 py-1.5 text-sm font-medium transition-colors ${active ? "border-gold bg-gold text-black shadow-3d" : "border-border text-muted-foreground hover:text-foreground"}`}>
                {t.label}
                {!!n && <span className={`rounded-full px-1.5 text-[10px] font-semibold ${t.value === "unread" && !active ? "bg-destructive text-destructive-foreground" : active ? "bg-black/15" : "bg-muted"}`}>{n}</span>}
              </button>
            );
          })}
        </div>

        <div className="glass overflow-hidden rounded-2xl">
          {loading && page.data.length === 0 ? (
            <div className="flex items-center justify-center py-20"><Loader2 className="h-7 w-7 animate-spin text-gold" /></div>
          ) : page.data.length === 0 ? (
            <div className="flex flex-col items-center gap-2 py-16 text-sm text-muted-foreground"><Bell className="h-8 w-8 opacity-30" />{filter === "unread" ? "All caught up. No unread notifications." : "Nothing in this group."}</div>
          ) : (
            <div className={`divide-y divide-border/60 ${loading ? "opacity-60" : ""}`}>
              {page.data.map((n) => {
                const cfg = CATEGORY[n.category] ?? CATEGORY.system;
                const Icon = cfg.icon;
                return (
                  <div key={n.id} onClick={() => openNotif(n)}
                    className={`group flex cursor-pointer items-start gap-4 px-4 py-3.5 transition-colors hover:bg-muted/40 ${!n.read ? "bg-gold/5" : ""}`}>
                    <div className={`mt-0.5 grid h-9 w-9 flex-shrink-0 place-items-center rounded-xl shadow-3d ${cfg.ring} ${cfg.color}`}><Icon className="h-4.5 w-4.5" /></div>
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className={`text-sm ${!n.read ? "font-semibold text-foreground" : "font-medium text-foreground/80"}`}>{n.title}</span>
                        {!n.read && <span className="h-2 w-2 flex-shrink-0 rounded-full bg-gold" />}
                        <Badge variant="outline" className="text-[10px]">{cfg.label}</Badge>
                        {n.meta?.role && <span className="rounded border border-border px-1.5 py-0.5 font-mono text-[10px] text-muted-foreground">{n.meta.role}</span>}
                      </div>
                      <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">{n.description}</p>
                      {(n.meta?.days_remaining ?? 0) > 0 && (
                        <div className="mt-1 flex items-center gap-3 text-[11px]">
                          {n.meta?.docket_number && <span className="font-mono text-muted-foreground">{n.meta.docket_number}</span>}
                          <span className={(n.meta?.days_remaining ?? 0) <= 3 ? "font-medium text-destructive" : "text-amber-500"}>{n.meta?.days_remaining} day{n.meta?.days_remaining !== 1 ? "s" : ""} left</span>
                        </div>
                      )}
                      {(n.meta?.days_overdue ?? 0) > 0 && <div className="mt-1 text-[11px] font-medium text-destructive">{n.meta?.days_overdue} day{n.meta?.days_overdue !== 1 ? "s" : ""} overdue</div>}
                      <span className="mt-1 block text-[11px] text-muted-foreground/60">{timeAgo(n.created_at)}</span>
                    </div>
                    <button onClick={(e) => { e.stopPropagation(); dismiss(n.id); }} aria-label="Dismiss"
                      className="mt-0.5 flex-shrink-0 rounded p-1 text-muted-foreground opacity-60 hover:bg-muted hover:text-foreground group-hover:opacity-100"><X className="h-3.5 w-3.5" /></button>
                  </div>
                );
              })}
            </div>
          )}
          <MiniPager page={pageNo} totalPages={Math.max(1, page.last_page)} pageSize={perPage} total={page.total}
            onPageChange={setPageNo} onPageSizeChange={(n) => { setPerPage(n); setPageNo(1); }} sizeOptions={[10, 25, 50]} />
        </div>
      </div>
    </AppLayout>
  );
}
