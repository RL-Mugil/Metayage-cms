import { Head } from "@inertiajs/react";
import { Fragment, useCallback, useEffect, useState } from "react";
import { Bug, CheckCircle2, ChevronDown, ChevronLeft, ChevronRight, ChevronUp, Loader2, RefreshCw, Search } from "lucide-react";
import { toast } from "sonner";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { api } from "@/lib/api-client";
import type { OpsIncidentRow, OpsIncidentSummary } from "@/lib/api-client";
import { fmtDateTime } from "@/lib/date-utils";

const SOURCE_LABEL: Record<string, string> = { app: "Server", frontend: "Browser", monitor: "Monitor" };
const SOURCE_COLOR: Record<string, string> = {
  app: "bg-red-500/10 text-red-400",
  frontend: "bg-amber-500/10 text-amber-500",
  monitor: "bg-blue-500/10 text-blue-400",
};
const inputCls = "h-9 rounded-md border border-border bg-background px-3 text-sm focus:outline-none focus:ring-1 focus:ring-gold";

function Stat({ label, value, tone }: { label: string; value: number; tone?: string }) {
  return (
    <Card className="border-border">
      <CardContent className="p-4">
        <div className="text-xs uppercase tracking-wider text-muted-foreground">{label}</div>
        <div className={`mt-1 font-display text-2xl ${tone ?? ""}`}>{value.toLocaleString()}</div>
      </CardContent>
    </Card>
  );
}

export default function ErrorLog() {
  const [rows, setRows] = useState<OpsIncidentRow[]>([]);
  const [summary, setSummary] = useState<OpsIncidentSummary | null>(null);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [status, setStatus] = useState<"open" | "resolved" | "all">("open");
  const [source, setSource] = useState("all");
  const [search, setSearch] = useState("");
  const [openId, setOpenId] = useState<number | null>(null);
  const [resolving, setResolving] = useState<number | null>(null);

  const load = useCallback(async (pg: number) => {
    setLoading(true);
    try {
      const params = new URLSearchParams({ page: String(pg), status, source });
      if (search.trim()) params.set("search", search.trim());
      const res = await api.getOpsIncidents(params);
      setRows(res.data ?? []);
      setTotal(res.total ?? 0);
      setLastPage(res.last_page ?? 1);
      setPage(pg);
      setSummary(res.summary ?? null);
    } catch {
      toast.error("Could not load the error log.");
    } finally {
      setLoading(false);
    }
  }, [status, source, search]);

  useEffect(() => { void load(1); }, [status, source]); // eslint-disable-line react-hooks/exhaustive-deps

  const resolve = async (id: number) => {
    setResolving(id);
    try {
      await api.resolveOpsIncident(id);
      toast.success("Marked as resolved.");
      await load(page);
    } catch {
      toast.error("Could not resolve it.");
    } finally {
      setResolving(null);
    }
  };

  return (
    <AppLayout>
      <Head title="Error Log — MyIPStrategy" />
      <PageHeader
        eyebrow="Admin"
        title="Error Log"
        description="Problems collected from the server and from people's browsers. Repeats are counted, not listed again."
      />

      <div className="px-8 py-6 space-y-5">
        {summary && (
          <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
            <Stat label="Open problems" value={summary.open} tone={summary.open > 0 ? "text-red-400" : "text-green-400"} />
            <Stat label="Open in browsers" value={summary.open_frontend} />
            <Stat label="Seen in last 24h" value={summary.seen_last_24h} />
            <Stat label="Occurrences 24h" value={summary.occurrences_last_24h} />
            <Stat label="Resolved in 7 days" value={summary.resolved_last_7d} />
          </div>
        )}

        <div className="flex flex-wrap items-end gap-3">
          <div className="relative">
            <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <input className={`${inputCls} w-64 pl-9`} placeholder="Search title or technical line…" value={search}
              onChange={(e) => setSearch(e.target.value)} onKeyDown={(e) => e.key === "Enter" && void load(1)} />
          </div>
          <select className={inputCls} value={status} onChange={(e) => setStatus(e.target.value as typeof status)}>
            <option value="open">Open</option>
            <option value="resolved">Resolved</option>
            <option value="all">All</option>
          </select>
          <select className={inputCls} value={source} onChange={(e) => setSource(e.target.value)}>
            <option value="all">All sources</option>
            <option value="app">Server</option>
            <option value="frontend">Browser</option>
            <option value="monitor">Monitor</option>
          </select>
          <button onClick={() => void load(1)} className="h-9 rounded-md bg-gold px-4 text-sm font-medium text-black hover:bg-gold/90">Search</button>
          <button onClick={() => void load(page)} className="flex h-9 items-center gap-2 rounded-md border border-border px-3 text-sm text-muted-foreground hover:text-foreground">
            <RefreshCw className="h-4 w-4" />Refresh
          </button>
          <span className="ml-auto text-xs text-muted-foreground">{total.toLocaleString()} problems · kept for 7 days after last seen</span>
        </div>

        {loading ? (
          <div className="flex items-center justify-center py-20"><Loader2 className="h-8 w-8 animate-spin text-gold" /></div>
        ) : (
          <Card className="border-border">
            <CardHeader>
              <CardTitle className="font-display flex items-center gap-2"><Bug className="h-4 w-4 text-gold" />Problems</CardTitle>
            </CardHeader>
            <CardContent className="p-0">
              <table className="w-full text-sm">
                <thead className="bg-muted/40 text-xs uppercase tracking-wider text-muted-foreground">
                  <tr>
                    <th className="px-4 py-3 text-left">Problem</th>
                    <th className="w-24 px-4 py-3 text-left">Source</th>
                    <th className="w-20 px-4 py-3 text-right">Count</th>
                    <th className="w-40 px-4 py-3 text-left">Last seen</th>
                    <th className="w-40 px-4 py-3 text-left">First seen</th>
                    <th className="w-28 px-4 py-3 text-left">Status</th>
                    <th className="w-24 px-4 py-3" />
                  </tr>
                </thead>
                <tbody>
                  {rows.length === 0 && (
                    <tr><td colSpan={7} className="px-4 py-12 text-center text-muted-foreground">
                      <CheckCircle2 className="mx-auto mb-2 h-6 w-6 text-green-400" />Nothing here. No problems match.
                    </td></tr>
                  )}
                  {rows.map((r) => (
                    <Fragment key={r.id}>
                      <tr className="cursor-pointer border-t border-border hover:bg-muted/20" onClick={() => setOpenId(openId === r.id ? null : r.id)}>
                        <td className="px-4 py-2.5">
                          <div className="flex items-center gap-2">
                            {openId === r.id ? <ChevronUp className="h-3.5 w-3.5 shrink-0" /> : <ChevronDown className="h-3.5 w-3.5 shrink-0" />}
                            <span className="line-clamp-2">{r.title}</span>
                          </div>
                        </td>
                        <td className="px-4 py-2.5">
                          <span className={`rounded px-2 py-0.5 text-xs ${SOURCE_COLOR[r.source] ?? "bg-muted/60 text-muted-foreground"}`}>{SOURCE_LABEL[r.source] ?? r.source}</span>
                        </td>
                        <td className="px-4 py-2.5 text-right font-mono">{r.occurrences.toLocaleString()}</td>
                        <td className="whitespace-nowrap px-4 py-2.5 font-mono text-xs text-muted-foreground">{fmtDateTime(r.last_seen_at)}</td>
                        <td className="whitespace-nowrap px-4 py-2.5 font-mono text-xs text-muted-foreground">{fmtDateTime(r.first_seen_at)}</td>
                        <td className="px-4 py-2.5">
                          <span className={`rounded px-2 py-0.5 text-xs ${r.status === "open" ? "bg-red-500/10 text-red-400" : "bg-green-500/10 text-green-400"}`}>{r.status === "open" ? "Open" : "Resolved"}</span>
                        </td>
                        <td className="px-4 py-2.5 text-right">
                          {r.status === "open" && (
                            <button disabled={resolving === r.id} onClick={(e) => { e.stopPropagation(); void resolve(r.id); }}
                              className="rounded-md border border-border px-2.5 py-1 text-xs hover:bg-muted/40 disabled:opacity-50">
                              {resolving === r.id ? "…" : "Resolve"}
                            </button>
                          )}
                        </td>
                      </tr>
                      {openId === r.id && (
                        <tr className="bg-muted/10">
                          <td colSpan={7} className="space-y-2 px-10 py-4 text-sm">
                            <p><span className="text-muted-foreground">What happened: </span>{r.meaning}</p>
                            <p><span className="text-muted-foreground">Effect: </span>{r.impact}</p>
                            <p><span className="text-muted-foreground">What to do: </span>{r.action}</p>
                            {r.technical && <pre className="whitespace-pre-wrap break-words rounded-md border border-border bg-background p-3 font-mono text-xs">{r.technical}</pre>}
                            {r.resolved_at && <p className="text-xs text-muted-foreground">Resolved {fmtDateTime(r.resolved_at)}</p>}
                          </td>
                        </tr>
                      )}
                    </Fragment>
                  ))}
                </tbody>
              </table>
            </CardContent>
          </Card>
        )}

        {lastPage > 1 && (
          <div className="flex items-center justify-center gap-3 text-sm">
            <button disabled={page <= 1} onClick={() => void load(page - 1)} className="rounded-md border border-border p-1.5 disabled:opacity-40"><ChevronLeft className="h-4 w-4" /></button>
            <span className="text-muted-foreground">Page {page} of {lastPage}</span>
            <button disabled={page >= lastPage} onClick={() => void load(page + 1)} className="rounded-md border border-border p-1.5 disabled:opacity-40"><ChevronRight className="h-4 w-4" /></button>
          </div>
        )}
      </div>
    </AppLayout>
  );
}
