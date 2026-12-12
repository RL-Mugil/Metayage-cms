import { Head, usePage } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { Loader2, X, FileText, ExternalLink, MapPin, RefreshCw, Globe, Flag } from "lucide-react";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { api } from "@/lib/api-client";
import { useVocabulary } from "@/lib/vocabulary";
import { AnalystRoleFilter, useAnalystRoleFilter } from "@/components/analyst-role-filter";
import { IndianPatentLifecycle } from "@/components/IndianPatentLifecycle";
import { UsPatentLifecycle } from "@/components/UsPatentLifecycle";
import { DataTable3D, type Column } from "@/components/modern/data-table-3d";

type LifecycleTab = "india" | "us" | "abroad";

/** Patent office whose cases each tab counts. */
const TAB_OFFICE: Partial<Record<LifecycleTab, string>> = { india: "IN", us: "US" };

const TABS: { id: LifecycleTab; label: string; icon: React.ReactNode; description: string }[] = [
  {
    id: "india",
    label: "Indian Lifecycle",
    icon: <Flag className="h-3.5 w-3.5" />,
    description: "Indian Patent Office (IPO) prosecution flowchart",
  },
  {
    id: "us",
    label: "US Lifecycle",
    icon: <Flag className="h-3.5 w-3.5" />,
    description: "USPTO prosecution flowchart",
  },
  {
    id: "abroad",
    label: "Abroad",
    icon: <Globe className="h-3.5 w-3.5" />,
    description: "International & foreign jurisdiction lifecycle",
  },
];

import React from "react";

export default function PatentLifecycle() {
  const { props } = usePage() as any;
  const role = props.auth?.user?.role;
  const isAdmin = role === "super_admin";
  const isAnalyst = ['associate', 'galvanizer', 'partner', 'director'].includes(role);
  const [roleFilter, setRoleFilter] = useAnalystRoleFilter();

  const [activeTab, setActiveTab] = useState<LifecycleTab>("india");
  const vocab = useVocabulary();
  const abroadOffices = vocab.offices.filter((o) => o.code !== "IN" && o.code !== "US");
  const [abroadOffice, setAbroadOffice] = useState<string>("");
  const serviceLabel = (code: string) => (vocab.services.find((x) => x.code === code)?.label ?? "").replace(/^[A-Z0-9]{2,5}s*[–-]s*/, "");
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [loading, setLoading] = useState(true);

  const [openNode, setOpenNode] = useState<{ label: string; serviceCodes: string[] } | null>(null);
  const [projects, setProjects] = useState<any[]>([]);
  const [projLoading, setProjLoading] = useState(false);
  const [projTotal, setProjTotal] = useState(0);

  const load = (rf?: string, tab: LifecycleTab = activeTab) => {
    const office = tab === "abroad" ? (abroadOffice || undefined) : TAB_OFFICE[tab];
    if (!office) { setCounts({}); setLoading(false); return; }
    setLoading(true);
    const effectiveRf = isAnalyst ? (rf ?? roleFilter) : undefined;
    api.getLifecycleServiceStats(effectiveRf, office)
      .then(setCounts)
      .catch(() => {})
      .finally(() => setLoading(false));
  };

  // Each tab counts its own office's cases (an Indian FER and a US office action are different nodes).
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => { load(roleFilter, activeTab); }, [roleFilter, activeTab, abroadOffice]);

  async function handleNodeClick(nodeId: string, label: string, serviceCodes: string[]) {
    if (!serviceCodes.length) return;
    setOpenNode({ label, serviceCodes });
    setProjLoading(true);
    setProjects([]);
    setProjTotal(0);
    try {
      const params = new URLSearchParams({
        service_code: serviceCodes.join(","),
        per_page: "2000",
      });
      const office = activeTab === "abroad" ? (abroadOffice || undefined) : TAB_OFFICE[activeTab];
      if (office) params.set("patent_office_code", office);
      if (isAnalyst && roleFilter !== "all") params.set("role_filter", roleFilter);
      const res = await api.getProjectsPaged(params) as any;
      const data = Array.isArray(res) ? res : res?.data ?? [];
      setProjects(data);
      setProjTotal(Array.isArray(res) ? data.length : res?.total ?? data.length);
    } catch { /* empty */ }
    finally { setProjLoading(false); }
  }

  const totalActive = Object.values(counts).reduce((a, b) => a + b, 0);

  const caseColumns: Column<any>[] = [
    { key: "docket", header: "Docket / UIN", sortValue: (p) => p.docket_number ?? p.project_code, render: (p) => (
      <a href={`/projects/${p.id}`} onClick={(e) => e.stopPropagation()} className="group flex items-center gap-1.5 font-mono font-medium text-foreground hover:text-gold transition-colors">
        {p.docket_number ?? p.project_code}<ExternalLink className="h-3 w-3 opacity-0 transition-opacity group-hover:opacity-100" />
      </a>) },
    { key: "name", header: "Case Name", sortValue: (p) => p.project_name, className: "max-w-[260px]", render: (p) => <span className="block truncate" title={p.project_name}>{p.project_name}</span> },
    { key: "client", header: "Client", hideBelow: "md", sortValue: (p) => p.client?.company_name ?? p.client?.legal_name, className: "text-xs text-muted-foreground", render: (p) => p.client?.company_name ?? p.client?.legal_name ?? "—" },
    { key: "service", header: "Service", sortValue: (p) => `${p.patent_office_code ?? ""} ${p.service_code ?? ""}`, render: (p) => (
      <span className="flex items-center gap-1 font-mono text-xs text-muted-foreground"><MapPin className="h-3 w-3" />{p.patent_office_code ?? "—"} · {p.service_code ?? "—"}</span>) },
    { key: "status", header: "Status", sortValue: (p) => p.status, render: (p) => <Badge variant="outline" className="text-[10px]">{p.status}</Badge> },
    { key: "deadline", header: "Hard Deadline", sortValue: (p) => p.hard_deadline ?? "9999", className: "font-mono text-xs text-muted-foreground",
      render: (p) => (p.hard_deadline ? new Date(p.hard_deadline).toLocaleDateString("en-IN", { day: "numeric", month: "short", year: "numeric" }) : "—") },
  ];

  return (
    <AppLayout>
      <Head title="Patent Process Lifecycle" />
      <PageHeader
        eyebrow="Practice"
        title="Patent Process Lifecycle"
        description={`${totalActive} active ${activeTab === "us" ? "US" : activeTab === "india" ? "Indian" : ""} cases. Click any node to drill in.`}
        actions={
          <div className="flex items-center gap-2">
            <AnalystRoleFilter value={roleFilter} onChange={(v) => { setRoleFilter(v); }} />
            <button
              onClick={() => load(roleFilter)}
              className="flex items-center gap-1.5 rounded-md border border-border px-3 py-1.5 text-sm text-muted-foreground hover:text-foreground transition-colors"
            >
              <RefreshCw className="h-3.5 w-3.5" /> Refresh
            </button>
          </div>
        }
      />

      {/* Browser-style tab bar */}
      <div className="px-8 pt-2">
        <div className="flex items-end gap-0.5 border-b border-border">
          {TABS.map((tab) => {
            const isActive = activeTab === tab.id;
            return (
              <button
                key={tab.id}
                onClick={() => setActiveTab(tab.id)}
                className={`
                  group flex items-center gap-2 px-5 py-2.5 rounded-t-lg border border-b-0 text-sm font-medium
                  transition-all relative -mb-px
                  ${isActive
                    ? "bg-background border-border text-foreground shadow-sm z-10"
                    : "bg-muted/40 border-transparent text-muted-foreground hover:bg-muted/60 hover:text-foreground"
                  }
                `}
              >
                {tab.icon}
                {tab.label}
                {isActive && (
                  <span className="absolute bottom-0 left-0 right-0 h-px bg-background" />
                )}
              </button>
            );
          })}
        </div>
      </div>

      {/* Tab content */}
      <div className="px-4 py-4 sm:px-8 sm:py-5">
        {/* Indian Lifecycle tab */}
        {activeTab === "india" && (
          loading ? (
            <div className="flex items-center justify-center py-24">
              <Loader2 className="h-8 w-8 animate-spin text-gold" />
            </div>
          ) : (
            <IndianPatentLifecycle
              isAdmin={isAdmin}
              counts={counts}
              onNodeClick={handleNodeClick}
            />
          )
        )}

        {/* US Lifecycle tab */}
        {activeTab === "us" && (
          loading ? (
            <div className="flex items-center justify-center py-24">
              <Loader2 className="h-8 w-8 animate-spin text-gold" />
            </div>
          ) : (
            <UsPatentLifecycle counts={counts} onNodeClick={handleNodeClick} />
          )
        )}

        {/* Abroad tab */}
        {activeTab === "abroad" && (
          <div className="space-y-4 p-1">
            <div className="flex flex-wrap items-center gap-3">
              <label className="text-sm font-medium">Office</label>
              <select className="h-9 w-72 rounded-md border border-input bg-background px-2 text-sm" value={abroadOffice} onChange={(e) => setAbroadOffice(e.target.value)}>
                <option value="">Choose an office…</option>
                {abroadOffices.map((o) => <option key={o.code} value={o.code}>{o.code} – {o.label.replace(/^[A-Z0-9]{2,4}s*[–-]s*/, "")}</option>)}
              </select>
              <span className="text-xs text-muted-foreground">Offices come from Settings → Codes. Each box is a service; click it to see the cases.</span>
            </div>
            {!abroadOffice ? (
              <div className="flex flex-col items-center gap-3 py-24 text-center">
                <Globe className="h-14 w-14 text-muted-foreground/30" />
                <p className="max-w-sm text-sm text-muted-foreground">Choose an office to see how many open cases it has in each service.</p>
              </div>
            ) : loading ? (
              <div className="flex justify-center py-16"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div>
            ) : Object.keys(counts).length === 0 ? (
              <p className="py-16 text-center text-sm text-muted-foreground">No open cases at {abroadOffice}.</p>
            ) : (
              <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {Object.entries(counts).sort((x, y) => y[1] - x[1]).map(([code, n]) => (
                  <button key={code} type="button" onClick={() => handleNodeClick(code, `${code} ${serviceLabel(code)}`.trim(), [code])}
                    className="rounded-xl border border-border bg-card p-4 text-left transition hover:border-gold">
                    <div className="font-mono text-xs text-muted-foreground">{code}</div>
                    <div className="text-sm font-medium">{serviceLabel(code) || code}</div>
                    <div className="mt-2 text-2xl font-semibold">{n}<span className="ml-1 text-xs font-normal text-muted-foreground">open case{n === 1 ? "" : "s"}</span></div>
                  </button>
                ))}
              </div>
            )}
          </div>
        )}
      </div>

      {/* Node drill-down modal */}
      {openNode && (
        <div className="fixed inset-0 z-50 bg-black/60 backdrop-blur-sm p-4 md:p-8">
          <div className="bg-background border border-border rounded-2xl shadow-2xl w-full h-full flex flex-col overflow-hidden">
            <div className="flex items-center justify-between px-6 py-4 border-b border-border flex-shrink-0">
              <div>
                <h2 className="font-display text-xl font-semibold">{openNode.label}</h2>
                <p className="text-xs text-muted-foreground mt-0.5">
                  Service code{openNode.serviceCodes.length > 1 ? "s" : ""}:{" "}
                  <span className="font-mono">{openNode.serviceCodes.join(", ")}</span>
                  {" · "}
                  {projLoading ? "Loading…" : `${projTotal} case${projTotal !== 1 ? "s" : ""}`}
                </p>
              </div>
              <button onClick={() => setOpenNode(null)} className="p-2 rounded-md hover:bg-muted transition-colors">
                <X className="h-5 w-5 text-muted-foreground" />
              </button>
            </div>
            <div className="flex-1 overflow-auto">
              {projLoading ? (
                <div className="flex items-center justify-center h-full">
                  <Loader2 className="h-8 w-8 animate-spin text-gold" />
                </div>
              ) : projects.length === 0 ? (
                <div className="flex flex-col items-center justify-center h-full gap-2 text-muted-foreground">
                  <FileText className="h-10 w-10 opacity-30" />
                  <p className="text-sm">No cases for {openNode.serviceCodes.join(" / ")} right now.</p>
                </div>
              ) : (
                <DataTable3D<any> mode="client" className="h-full rounded-none border-0" rows={projects} densityKey="lifecycle-cases" rowKey={(p) => p.id}
                  initialPerPage={25} searchPlaceholder="Search docket, case, client…"
                  searchText={(p) => [p.docket_number, p.project_code, p.project_name, p.client?.company_name, p.client?.legal_name, p.status, p.service_code].filter(Boolean).join(" ")}
                  onRowClick={(p) => { window.location.href = `/projects/${p.id}`; }} columns={caseColumns} />
              )}
            </div>
          </div>
        </div>
      )}
    </AppLayout>
  );
}
