import { Head, usePage } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { Plus, Loader2, Search, X, Trash2, Download, Pencil, Paperclip } from "lucide-react";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ProjectCombobox } from "@/components/project-combobox";
import { DocumentPicker, type PickedDocument } from "@/components/document-picker";
import { api, downloadCSV } from "@/lib/api-client";
import { statusColor } from "@/lib/utils";
import { fmtDate } from "@/lib/date-utils";
import { ClientTaskPanel, TaskOwnerBadge, type ClientTask } from "@/components/client/client-task-panel";
import { DataTable3D, type Column, type TableQuery } from "@/components/modern/data-table-3d";
import { ServiceLine } from "@/components/service-line";

const PRIORITIES = ["Low", "Normal", "High", "Critical"];
const STATUSES_EDIT = ["Pending", "In Progress", "Review", "Completed"];
const blankForm = { project_id: "", title: "", description: "", assignee_id: "", priority: "Normal", due_date: "", status: "Pending", owner: "firm" };

export default function Tasks() {
  const { props: pageProps } = usePage() as any;
  const currentUserRole = pageProps.auth?.user?.role ?? "";
  // Client logins (any designation) and inventors get the client view: every task on their cases, actions only on their own.
  const isClientUser = ["client", "client_admin", "client_finance"].includes(currentUserRole) || Array.isArray(pageProps.auth?.user?.client_access);
  const [clientTask, setClientTask] = useState<ClientTask | null>(null);

  const [tasks, setTasks]     = useState<any[]>([]);   // the current page only
  const [total, setTotal]     = useState(0);
  const [query, setQuery]     = useState<TableQuery>({ page: 1, perPage: 25, sortBy: "due_date", sortDir: "asc", search: "" });
  const [tick, setTick]       = useState(0);
  const reload = () => setTick((t) => t + 1);
  const [projects, setProjects] = useState<any[]>([]);
  const [users, setUsers]     = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [filterStatus, setFilterStatus] = useState("All");

  // Modal state — shared for create & edit
  const [showModal, setShowModal] = useState(false);
  const [editTask, setEditTask]   = useState<any>(null);   // null = create mode
  const [form, setForm]           = useState(blankForm);
  const [docs, setDocs]           = useState<PickedDocument[]>([]);
  const [saving, setSaving]       = useState(false);
  const [saveError, setSaveError] = useState("");

  // Delete confirm
  const [delTarget, setDelTarget] = useState<any>(null);
  const [deleting, setDeleting]   = useState(false);

  const params = (extra: Record<string, string> = {}) => {
    const q = new URLSearchParams({ page: String(query.page), per_page: String(query.perPage), sort_dir: query.sortDir, ...extra });
    if (query.sortBy) q.set("sort_by", query.sortBy);
    if (query.search.trim()) q.set("search", query.search.trim());
    if (filterStatus !== "All") q.set("status", filterStatus);
    return q;
  };

  // The projects (for the case picker) and the people, once; then a deep link ?open=<id> fetches that task by id,
  // so it opens even when it is not on the first page.
  useEffect(() => {
    const userCall = isClientUser ? Promise.resolve([] as any[]) : api.getUsers();
    Promise.all([api.getProjects(), userCall]).then(([p, u]) => { setProjects(p); setUsers(u as any[]); }).catch(() => {});
    const qs = new URLSearchParams(window.location.search);
    const openId = qs.get("open");
    if (openId && /^\d+$/.test(openId)) {
      api.request<any>(`/tasks/${openId}`).then((task) => openEdit(task)).catch(() => {});
      qs.delete("open");
      window.history.replaceState({}, "", window.location.pathname + (qs.toString() ? "?" + qs.toString() : ""));
    }
  }, []);

  useEffect(() => {
    let live = true;
    setLoading(true);
    api.getTasksPaged(params())
      .then((res) => { if (live) { setTasks((res.data ?? []) as any[]); setTotal(res.total ?? 0); } })
      .catch(() => { if (live) { setTasks([]); setTotal(0); } })
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [query, filterStatus, tick]);

  function openCreate() {
    setEditTask(null);
    setForm(blankForm);
    setDocs([]);
    setSaveError("");
    setShowModal(true);
  }

  function openEdit(t: any) {
    // A client never gets the staff edit dialog: their own tasks have actions, ours can only be asked about.
    if (isClientUser) { setClientTask(t); return; }
    setEditTask(t);
    setForm({
      project_id:  t.project_id  ? String(t.project_id)  : "",
      title:       t.title       ?? "",
      description: t.description ?? "",
      assignee_id: t.assignee_id ? String(t.assignee_id) : "",
      priority:    t.priority    ?? "Normal",
      due_date:    t.due_date    ? t.due_date.split("T")[0] : "",
      status:      t.status      ?? "Pending",
      owner:       t.owner       ?? "firm",
    });
    setDocs((t.documents ?? []).map((d: any) => ({ id: d.id, name: d.file_name })));
    setSaveError("");
    setShowModal(true);
  }

  async function handleSave() {
    if (!form.title.trim() || !form.project_id) { setSaveError("Title and project are required."); return; }
    setSaving(true); setSaveError("");
    try {
      const payload = {
        ...form,
        project_id:   parseInt(form.project_id),
        assignee_id:  form.assignee_id ? parseInt(form.assignee_id) : undefined,
        document_ids: docs.map(d => d.id),
      };
      if (editTask) await api.updateTask(editTask.id, payload as any);
      else await api.createTask({ ...payload, status: "Pending" } as any);
      reload();
      setShowModal(false);
    } catch (e: any) { setSaveError(e.message || "Failed to save task."); }
    finally { setSaving(false); }
  }

  async function handleDelete() {
    if (!delTarget) return;
    setDeleting(true);
    try {
      await api.deleteTask(delTarget.id);
      reload();
      setDelTarget(null);
    } catch (e: any) { alert(e.message || "Delete failed."); }
    finally { setDeleting(false); }
  }

  async function handleExport() {
    const res = await api.getTasksPaged(params({ page: "1", per_page: "2000" }));
    const rows = ((res.data ?? []) as any[]).map(t => ({
      Title: t.title, Case: t.project?.docket_number ?? t.project?.project_code, Assignee: t.assignee?.name,
      Priority: t.priority, Status: t.status, Due: fmtDate(t.due_date),
    }));
    downloadCSV(`tasks-${new Date().toISOString().slice(0,10)}.csv`, rows);
  }

  const statuses = ["All", "Pending", "In Progress", "Review", "Completed"];

  const taskColumns: Column<any>[] = [
    { key: "title", header: "Task", sortKey: "title", render: (t) => (
      <div className="min-w-0 max-w-[420px]">
        <div className="flex items-center gap-1.5 font-medium"><span className="truncate">{t.title}</span>
          {t.documents?.length > 0 && <span className="flex shrink-0 items-center gap-0.5 text-muted-foreground" title={t.documents.map((d: any) => d.file_name).join(", ")}><Paperclip className="h-3 w-3" /><span className="text-[10px]">{t.documents.length}</span></span>}
        </div>
        {t.description && <div className="truncate text-xs text-muted-foreground">{t.description}</div>}
      </div>) },
    { key: "project", header: "Case", sortKey: "project", className: "text-xs text-muted-foreground", render: (t) =>
      isClientUser ? <ServiceLine docket={t.project?.docket_number} service={t.service} /> : <span className="font-mono">{t.project?.docket_number ?? t.project?.project_code ?? "—"}</span> },
    isClientUser
      ? { key: "owner", header: "With", sortKey: "owner", render: (t) => <TaskOwnerBadge task={t} /> }
      : { key: "assignee", header: "Assignee", sortKey: "assignee", hideBelow: "md", className: "text-muted-foreground", render: (t) => t.assignee?.name || "Unassigned" },
    { key: "priority", header: "Priority", sortKey: "priority", hideBelow: "sm", render: (t) => <Badge variant={t.priority === "High" || t.priority === "Critical" ? "destructive" : "outline"}>{t.priority}</Badge> },
    { key: "status", header: "Status", sortKey: "status", render: (t) => <Badge variant={statusColor(t.status)}>{t.status}</Badge> },
    { key: "due_date", header: "Due", sortKey: "due_date", className: "font-mono text-xs text-muted-foreground", render: (t) => fmtDate(t.due_date) },
    { key: "actions", header: "Actions", render: (t) => isClientUser ? (
      t.owner === "client" && t.status !== "Completed"
        ? <Button size="sm" className="h-7 bg-gold px-2 text-[11px] text-black hover:bg-gold/90" onClick={(e) => { e.stopPropagation(); setClientTask(t); }}>Do this</Button>
        : <Button size="sm" variant="outline" className="h-7 px-2 text-[11px]" onClick={(e) => { e.stopPropagation(); setClientTask(t); }}>{t.owner === "client" ? "View" : "Ask us"}</Button>
    ) : (
      <div className="flex gap-1">
        <Button size="sm" variant="outline" className="h-7 w-7 p-0" title="Edit" onClick={(e) => { e.stopPropagation(); openEdit(t); }}><Pencil className="h-3 w-3" /></Button>
        <Button size="sm" variant="outline" title="Delete" className="h-7 w-7 p-0 text-destructive border-destructive/30 hover:bg-destructive/10" onClick={(e) => { e.stopPropagation(); setDelTarget(t); }}><Trash2 className="h-3 w-3" /></Button>
      </div>) },
  ];

  // Compact, dense field style for the wide Add/Edit Task modal — same pattern
  // as the Indian Patent Invoice/Quotation form in Financial.tsx.
  const fInp = "w-full h-8 rounded border border-border bg-background px-2 text-xs focus:outline-none focus:ring-1 focus:ring-gold";
  const fTa = "w-full rounded border border-border bg-background px-2 py-1.5 text-xs focus:outline-none focus:ring-1 focus:ring-gold resize-none";
  const FLbl = ({ children, req }: { children: React.ReactNode; req?: boolean }) => (
    <div className="text-[10px] text-muted-foreground mb-0.5">{children}{req && <span className="text-destructive ml-0.5">*</span>}</div>
  );
  const FSectionHeading = ({ n, children }: { n: number; children: React.ReactNode }) => (
    <h3 className="text-[10px] font-semibold uppercase tracking-widest text-muted-foreground mb-2 flex items-center gap-1.5">
      <span className="w-4 h-4 rounded-full bg-gold text-black flex items-center justify-center text-[9px] font-bold">{n}</span>
      {children}
    </h3>
  );

  return (
    <AppLayout>
      <Head title="Tasks" />
      <PageHeader
        eyebrow="Work"
        title="Tasks"
        description={`${total.toLocaleString("en-IN")} tasks`}
        actions={
          <>
            <Button variant="outline" onClick={handleExport}><Download className="h-4 w-4 mr-2" />Export CSV</Button>
            {!isClientUser && <Button onClick={openCreate}><Plus className="h-4 w-4 mr-2" />New Task</Button>}
          </>
        }
      />

      {/* ── Create / Edit Modal ────────────────────────────────────────────── */}
      {showModal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm p-4">
          <div className="bg-background/95 border border-[var(--glass-border)] rounded-2xl shadow-3d-lg backdrop-blur-xl w-full max-w-3xl max-h-[92vh] flex flex-col">
            <div className="flex items-center justify-between px-6 py-4 border-b border-border flex-shrink-0">
              <h2 className="font-display text-lg font-semibold">
                {editTask ? "Edit Task" : "New Task"}
              </h2>
              <button onClick={() => setShowModal(false)}><X className="h-5 w-5 text-muted-foreground" /></button>
            </div>

            <div className="flex-1 overflow-y-auto px-6 py-4 space-y-5">
              {saveError && (
                <div className="rounded-md bg-destructive/15 border border-destructive/30 p-3 text-xs text-destructive">{saveError}</div>
              )}

              <section>
                <FSectionHeading n={1}>Task Details</FSectionHeading>
                <div className="grid grid-cols-4 gap-2">
                  <div className="col-span-4">
                    <FLbl req>Task Title</FLbl>
                    <input value={form.title} onChange={e => setForm(p => ({ ...p, title: e.target.value }))}
                      placeholder="e.g. Draft patent claims" className={fInp} />
                  </div>
                  <div className="col-span-2">
                    <FLbl req>Case / Project</FLbl>
                    <ProjectCombobox
                      value={form.project_id}
                      projects={projects}
                      onSelect={(id) => setForm(p => ({ ...p, project_id: id }))}
                    />
                  </div>
                  <div className="col-span-2">
                    <FLbl>Assignee</FLbl>
                    <select value={form.assignee_id} onChange={e => setForm(p => ({ ...p, assignee_id: e.target.value }))} className={fInp}>
                      <option value="">Assign to (me)</option>
                      {users.map(u => <option key={u.id} value={u.id}>{u.name} ({u.role})</option>)}
                    </select>
                  </div>
                  <div>
                    <FLbl>Priority</FLbl>
                    <select value={form.priority} onChange={e => setForm(p => ({ ...p, priority: e.target.value }))} className={fInp}>
                      {PRIORITIES.map(p => <option key={p}>{p}</option>)}
                    </select>
                  </div>
                  <div>
                    <FLbl>Due Date</FLbl>
                    <input type="date" value={form.due_date} onChange={e => setForm(p => ({ ...p, due_date: e.target.value }))} className={fInp} />
                  </div>
                  <div className="col-span-2">
                    <label className="flex items-start gap-2 text-sm">
                      <input type="checkbox" checked={form.owner === "client"} onChange={e => setForm(p => ({ ...p, owner: e.target.checked ? "client" : "firm" }))} className="mt-0.5" />
                      <span><span className="font-medium">Needs client action</span><span className="block text-xs text-muted-foreground">The client sees an action button (upload / mark done). Leave off for our own work: they can only ask about it.</span></span>
                    </label>
                  </div>
                  {editTask && (
                    <div>
                      <FLbl>Status</FLbl>
                      <select value={form.status} onChange={e => setForm(p => ({ ...p, status: e.target.value }))} className={fInp}>
                        {STATUSES_EDIT.map(s => <option key={s}>{s}</option>)}
                      </select>
                    </div>
                  )}
                </div>
              </section>

              <section>
                <FSectionHeading n={2}>Description &amp; Documents</FSectionHeading>
                <div className="space-y-3">
                  <div>
                    <FLbl>Description</FLbl>
                    <textarea value={form.description} onChange={e => setForm(p => ({ ...p, description: e.target.value }))}
                      rows={2} placeholder="Optional details…"
                      className={fTa} />
                  </div>

                  {/* Documents — upload new, or pick from what's already on this case */}
                  <DocumentPicker
                    projectId={form.project_id ? parseInt(form.project_id) : null}
                    selected={docs}
                    onChange={setDocs}
                  />
                </div>
              </section>
            </div>

            <div className="flex gap-2 px-6 py-4 border-t border-border flex-shrink-0 justify-end">
              <Button variant="outline" onClick={() => setShowModal(false)}>Cancel</Button>
              <Button className="bg-gold hover:bg-gold/90 text-black min-w-[120px]" onClick={handleSave} disabled={saving}>
                {saving ? <Loader2 className="h-4 w-4 animate-spin mr-2" /> : null}
                {editTask ? "Save Changes" : "Create Task"}
              </Button>
            </div>
          </div>
        </div>
      )}

      {/* ── Delete Confirm ─────────────────────────────────────────────────── */}
      {clientTask && <ClientTaskPanel task={clientTask} onClose={() => setClientTask(null)}
        onChanged={() => reload()} />}
      {delTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm">
          <div className="bg-background/95 border border-[var(--glass-border)] rounded-2xl shadow-3d-lg backdrop-blur-xl w-full max-w-sm p-6 m-4">
            <div className="flex items-center gap-3 mb-4">
              <div className="h-10 w-10 rounded-full bg-destructive/10 flex items-center justify-center flex-shrink-0">
                <Trash2 className="h-5 w-5 text-destructive" />
              </div>
              <div>
                <h3 className="font-semibold">Delete Task</h3>
                <p className="text-sm text-muted-foreground mt-0.5">
                  Delete <strong>"{delTarget.title}"</strong>? This cannot be undone.
                </p>
              </div>
            </div>
            <div className="flex gap-2 justify-end">
              <Button variant="outline" onClick={() => setDelTarget(null)}>Cancel</Button>
              <Button variant="destructive" onClick={handleDelete} disabled={deleting}>
                {deleting ? <Loader2 className="h-4 w-4 animate-spin" /> : "Delete"}
              </Button>
            </div>
          </div>
        </div>
      )}

      {/* ── Table ─────────────────────────────────────────────────────────── */}
      <div className="flex h-[calc(100dvh-13rem)] min-h-[440px] flex-col px-4 py-4 sm:px-8 sm:py-5">
        <DataTable3D<any> mode="server" className="min-h-0 flex-1" rows={tasks} total={total} query={query} loading={loading}
          onQuery={(next) => setQuery((q) => ({ ...q, ...next }))} densityKey="tasks"
          rowKey={(t) => t.id} onRowClick={(t) => openEdit(t)}
          searchPlaceholder="Search tasks, docket, code…"
          toolbar={<div className="flex items-center gap-1.5">{statuses.map((st) => (
            <button key={st} onClick={() => { setFilterStatus(st); setQuery((q) => ({ ...q, page: 1 })); }}
              className={`shrink-0 rounded border px-3 py-1 text-xs font-medium transition-colors ${filterStatus === st ? "border-gold bg-gold text-black" : "border-border text-muted-foreground hover:text-foreground"}`}>{st}</button>
          ))}</div>}
          empty={total === 0 && !query.search && filterStatus === "All" ? "No tasks yet." : "No tasks match your filter."}
          columns={taskColumns} />
      </div>
    </AppLayout>
  );
}
