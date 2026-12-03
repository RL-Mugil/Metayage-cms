import { Head, usePage } from "@inertiajs/react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { motion } from "framer-motion";
import { ArrowLeft, ChevronDown, Loader2, MessageSquare, MessagesSquare, Pencil, Plus, Search, Send, Trash2, Users, X } from "lucide-react";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { ChatRoom, ChatAvatar, type ChatEndpoints } from "@/components/chat-room";
import { api } from "@/lib/api-client";
import echo from "@/lib/echo";

type Tag = "General" | "Project" | "HR" | "Finance";
type Filter = "all" | "unread" | "groups" | "direct";

/** One row of the merged conversation list (a direct message or a group discussion). */
interface Conversation {
  id: number;
  kind: "dm" | "group";
  title: string;
  tag: Tag | null;
  client_id?: number | null;
  client_name?: string | null;
  author_id?: number | null;
  user: { id: number; name: string; role?: string | null; avatar_url?: string | null } | null;
  last: { text: string; author: string; mine: boolean; at: string | null } | null;
  unread: number;
  updated_at: string | null;
}
interface Contact { id: number; name: string; role?: string | null; avatar_url?: string | null }

const TAG_COLORS: Record<Tag, string> = {
  General: "bg-blue-500/10 text-blue-600 border-blue-500/30",
  Project: "bg-purple-500/10 text-purple-600 border-purple-500/30",
  HR:      "bg-green-500/10 text-green-600 border-green-500/30",
  Finance: "bg-amber-500/10 text-amber-600 border-amber-500/30",
};
const FILTERS: { value: Filter; label: string }[] = [{ value: "all", label: "All" }, { value: "unread", label: "Unread" }, { value: "groups", label: "Groups" }, { value: "direct", label: "Direct" }];

/** 14:32 today, "Yesterday", or 12 Nov. */
function listTime(iso: string | null): string {
  if (!iso) return "";
  const d = new Date(iso);
  const now = new Date();
  const yest = new Date(); yest.setDate(now.getDate() - 1);
  if (d.toDateString() === now.toDateString()) return new Intl.DateTimeFormat("en-GB", { hour: "2-digit", minute: "2-digit" }).format(d);
  if (d.toDateString() === yest.toDateString()) return "Yesterday";
  return new Intl.DateTimeFormat("en-GB", { day: "2-digit", month: "short" }).format(d);
}

/** A round avatar for a group discussion: its first letters on a tag colour. */
function GroupAvatar({ title, id, size = 40 }: { title: string; id: number; size?: number }) {
  const hues = ["from-blue-500 to-blue-600", "from-violet-500 to-violet-600", "from-emerald-500 to-emerald-600", "from-amber-500 to-amber-600", "from-rose-500 to-rose-600", "from-cyan-500 to-cyan-600"];
  return <span style={{ width: size, height: size, fontSize: size * 0.36 }} className={`grid shrink-0 place-items-center rounded-full bg-gradient-to-br font-semibold text-white shadow-3d ${hues[id % hues.length]}`}>
    {title.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]?.toUpperCase()).join("") || <MessagesSquare className="h-4 w-4" />}
  </span>;
}

/** Searchable client picker — matches by client code and by name. */
function ClientCombobox({ clients, value, onChange }: { clients: any[]; value: string; onChange: (id: string) => void }) {
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState("");
  const selected = clients.find((c) => String(c.id) === value);
  const label = value ? (selected?.company_name ?? selected?.legal_name ?? "Selected client") : "Internal only";
  const filtered = (q
    ? clients.filter((c) => {
        const s = q.toLowerCase();
        return (c.company_name ?? "").toLowerCase().includes(s)
          || (c.legal_name ?? "").toLowerCase().includes(s)
          || (c.client_code ?? "").toLowerCase().includes(s);
      })
    : clients).slice(0, 100);

  return (
    <div className="relative">
      <button type="button" onClick={() => setOpen((v) => !v)}
        aria-haspopup="listbox" aria-expanded={open} aria-label="Select client to share with"
        className="flex min-w-[240px] items-center justify-between gap-2 rounded-md border border-border bg-background px-3 py-2 text-sm text-muted-foreground focus:outline-none focus:ring-1 focus:ring-gold">
        <span className="truncate">{value ? `Share with: ${label}` : "Internal only"}</span>
        <ChevronDown className="h-4 w-4 flex-shrink-0" />
      </button>
      {open && (
        <>
          <div className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
          <div className="absolute z-50 mt-1 w-72 rounded-md border border-border bg-popover shadow-lg" role="listbox" aria-label="Clients">
            <div className="flex items-center gap-2 border-b border-border px-2.5 py-2">
              <Search className="h-3.5 w-3.5 text-muted-foreground" />
              <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search name or client code…"
                aria-label="Search clients by name or code"
                onKeyDown={(e) => { if (e.key === "Escape") setOpen(false); }}
                className="w-full bg-transparent text-sm focus:outline-none" />
            </div>
            <div className="max-h-64 overflow-y-auto py-1">
              <button type="button" role="option" aria-selected={!value} onClick={() => { onChange(""); setOpen(false); setQ(""); }}
                className="block w-full px-3 py-1.5 text-left text-sm hover:bg-muted">Internal only</button>
              {filtered.map((c) => (
                <button key={c.id} type="button" role="option" aria-selected={String(c.id) === value} onClick={() => { onChange(String(c.id)); setOpen(false); setQ(""); }}
                  className="flex w-full items-center gap-2 px-3 py-1.5 text-left text-sm hover:bg-muted">
                  <span className="font-mono text-[10px] text-gold">{c.client_code}</span>
                  <span className="truncate">{c.company_name ?? c.legal_name}</span>
                </button>
              ))}
              {filtered.length === 0 && <p className="px-3 py-3 text-center text-xs text-muted-foreground">No clients found.</p>}
            </div>
          </div>
        </>
      )}
    </div>
  );
}

export default function Discussions() {
  const { props } = usePage() as any;
  const meId: number = props.auth?.user?.id ?? 0;
  const role: string = props.auth?.user?.role ?? "";
  const isClientUser = ["client", "client_admin", "client_finance"].includes(role);
  const isAdminRole = ["super_admin", "partner"].includes(role);
  const tagOptions: Tag[] = isClientUser ? ["General", "Project"] : ["General", "Project", "HR", "Finance"];

  const [rows, setRows] = useState<Conversation[]>([]);
  const [total, setTotal] = useState(0);
  const [unreadTotal, setUnreadTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [filter, setFilter] = useState<Filter>("all");
  const [query, setQuery] = useState("");
  const [debounced, setDebounced] = useState("");
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState("");
  const [selected, setSelected] = useState<Conversation | null>(null);

  const [clients, setClients] = useState<any[]>([]);
  const [contacts, setContacts] = useState<Contact[]>([]);
  const [showContacts, setShowContacts] = useState(false);
  const [contactQuery, setContactQuery] = useState("");
  const [showNew, setShowNew] = useState(false);
  const [newTitle, setNewTitle] = useState("");
  const [newTag, setNewTag] = useState<Tag>("General");
  const [newMessage, setNewMessage] = useState("");
  const [newClientId, setNewClientId] = useState("");
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Conversation | null>(null);
  const [editTitle, setEditTitle] = useState("");
  const [editTag, setEditTag] = useState<Tag>("General");
  const [saving, setSaving] = useState(false);
  const [deleting, setDeleting] = useState<Conversation | null>(null);
  const [busyDelete, setBusyDelete] = useState(false);

  useEffect(() => { const t = setTimeout(() => setDebounced(query.trim()), 300); return () => clearTimeout(t); }, [query]);

  const fetchList = useCallback(async (pageNo: number, append: boolean) => {
    const q = new URLSearchParams({ page: String(pageNo), per_page: "40", filter });
    if (debounced) q.set("q", debounced);
    try {
      const res = await api.request<{ data: Conversation[]; total: number; unread_total: number }>(`/conversations?${q.toString()}`);
      setRows((prev) => (append ? [...prev, ...res.data.filter((r) => !prev.some((p) => p.id === r.id))] : res.data));
      setTotal(res.total ?? 0);
      setUnreadTotal(res.unread_total ?? 0);
      setError("");
    } catch (e: any) { setError(e.message || "Failed to load conversations."); }
  }, [filter, debounced]);

  // First page whenever the filter or search changes.
  useEffect(() => { setLoading(true); setPage(1); fetchList(1, false).finally(() => setLoading(false)); }, [fetchList]);
  const refresh = useCallback(() => { fetchList(1, false); setPage(1); }, [fetchList]);
  const refreshRef = useRef(refresh); refreshRef.current = refresh;

  // New messages from other people refresh the list (unread badges, order, last message) as they arrive.
  useEffect(() => {
    if (!meId) return;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let channel: ReturnType<typeof echo.private> | null = null;
    try {
      channel = echo.private(`user.${meId}`);
      channel.listen(".chat.unread", () => { clearTimeout(timer); timer = setTimeout(() => refreshRef.current(), 400); });
    } catch { /* realtime unavailable: the list still refreshes on every action */ }
    return () => { clearTimeout(timer); try { channel?.stopListening(".chat.unread"); } catch { /* noop */ } };
  }, [meId]);

  useEffect(() => {
    if (!isClientUser) api.getClients(new URLSearchParams({ per_page: "2000" })).then((res: any) => setClients(Array.isArray(res) ? res : res?.data ?? [])).catch(() => {});
    api.getDmContacts().then((res) => setContacts(res.data as Contact[])).catch(() => {});
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const loadMore = async () => { setLoadingMore(true); const next = page + 1; await fetchList(next, true); setPage(next); setLoadingMore(false); };

  const endpoints = useMemo<ChatEndpoints | null>(() => {
    if (!selected) return null;
    const id = selected.id;
    return {
      load: () => api.getThreadChat(id),
      loadHistory: (before) => api.getThreadChatHistory(id, before),
      send: async (p) => { const msg = await api.sendThreadChat(id, p); refreshRef.current(); return msg; },
      edit: (mid, c) => api.editThreadChatMessage(id, mid, c),
      remove: (mid) => api.deleteThreadChatMessage(id, mid).then(() => undefined),
      markRead: async (mid) => { await api.markThreadChatRead(id, mid); setRows((prev) => prev.map((r) => (r.id === id ? { ...r, unread: 0 } : r))); },
      downloadAttachment: (path, name) => api.downloadThreadAttachment(id, path, name),
      supportsReply: true,
      inlineImageUrl: (path) => `/api/threads/${id}/chat/attachment?path=${encodeURIComponent(path)}&inline=1`,
    };
  }, [selected?.id]);

  async function openDm(userId: number) {
    setShowContacts(false);
    try {
      const state = await api.openDirectMessage(userId);
      const peer = contacts.find((c) => c.id === userId) ?? null;
      await fetchList(1, false);
      setFilter("all"); setQuery("");
      setSelected({ id: state.thread_id, kind: "dm", title: peer?.name ?? "Direct message", tag: null, user: peer ? { id: peer.id, name: peer.name, role: peer.role, avatar_url: peer.avatar_url } : null, last: null, unread: 0, updated_at: null });
    } catch (e: any) { setError(e.message || "Could not open direct message."); }
  }

  async function createThread() {
    if (!newTitle.trim() || !newMessage.trim() || creating) return;
    setCreating(true); setError("");
    try {
      const created = await api.createDiscussion({ title: newTitle.trim(), tag: newTag, message: newMessage.trim(), client_id: !isClientUser && newClientId ? Number(newClientId) : undefined }) as any;
      setShowNew(false); setNewTitle(""); setNewTag("General"); setNewMessage(""); setNewClientId("");
      await fetchList(1, false);
      setSelected({ id: created.id, kind: "group", title: created.title, tag: (created.tag || "General") as Tag, client_id: created.client_id ?? null,
        client_name: created.client_id ? (clients.find((c: any) => c.id === created.client_id)?.company_name ?? null) : null, author_id: meId, user: null, last: null, unread: 0, updated_at: null });
    } catch (e: any) { setError(e.message || "Failed to create discussion."); }
    finally { setCreating(false); }
  }

  async function saveEdit() {
    if (!editing || !editTitle.trim()) return;
    setSaving(true);
    try {
      await api.updateDiscussion(editing.id, { title: editTitle.trim(), tag: editTag });
      setRows((prev) => prev.map((r) => (r.id === editing.id ? { ...r, title: editTitle.trim(), tag: editTag } : r)));
      setSelected((s) => (s && s.id === editing.id ? { ...s, title: editTitle.trim(), tag: editTag } : s));
      setEditing(null);
    } catch (e: any) { setError(e.message || "Failed to update discussion."); }
    finally { setSaving(false); }
  }

  async function confirmDelete() {
    if (!deleting) return;
    setBusyDelete(true);
    try {
      await api.deleteDiscussion(deleting.id);
      setRows((prev) => prev.filter((r) => r.id !== deleting.id));
      setSelected((s) => (s && s.id === deleting.id ? null : s));
      setDeleting(null);
    } catch (e: any) { setError(e.message || "Failed to delete discussion."); }
    finally { setBusyDelete(false); }
  }

  const filteredContacts = contactQuery ? contacts.filter((c) => c.name.toLowerCase().includes(contactQuery.toLowerCase())) : contacts;
  const canManage = (c: Conversation) => c.kind === "group" && (isAdminRole || (c.author_id != null && c.author_id === meId));

  return (
    <AppLayout>
      <Head title="Discussions" />
      <PageHeader
        eyebrow="Engagement"
        title="Discussions"
        description={isClientUser ? "Talk to the team working on your account." : "Team conversations and direct messages, in real time."}
        actions={<>
          <Button variant="outline" onClick={() => { setContactQuery(""); setShowContacts(true); }}><Users className="mr-2 h-4 w-4" />New message</Button>
          <Button onClick={() => setShowNew(true)}><Plus className="mr-2 h-4 w-4" />New discussion</Button>
        </>}
      />

      <div className="px-3 py-3 sm:px-8 sm:py-5">
        {error && <div className="mb-3 rounded-md border border-red-500/40 bg-red-500/10 px-4 py-2 text-sm text-red-400">{error}</div>}
        <div className="flex h-[calc(100dvh-13.5rem)] min-h-[480px] gap-3">

          {/* ── Conversation list ── */}
          <div className={`${selected ? "hidden md:flex" : "flex"} glass w-full flex-shrink-0 flex-col overflow-hidden rounded-2xl md:w-[340px]`}>
            <div className="space-y-2 border-b border-border/60 p-3">
              <div className="relative">
                <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Search conversations…" aria-label="Search conversations"
                  className="h-9 w-full rounded-full border border-border bg-background/70 pl-9 pr-8 text-sm outline-none focus:border-gold/60 focus:ring-2 focus:ring-gold/20" />
                {query && <button onClick={() => setQuery("")} aria-label="Clear search" className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"><X className="h-3.5 w-3.5" /></button>}
              </div>
              <div className="no-scrollbar flex flex-nowrap gap-1.5 overflow-x-auto">
                {FILTERS.map((f) => (
                  <button key={f.value} onClick={() => setFilter(f.value)}
                    className={`flex shrink-0 items-center gap-1 rounded-full px-3 py-1 text-xs font-medium transition-colors ${filter === f.value ? "bg-gold text-black shadow-3d" : "bg-muted text-muted-foreground hover:text-foreground"}`}>
                    {f.label}{f.value === "unread" && unreadTotal > 0 && <span className="rounded-full bg-black/15 px-1.5 text-[10px]">{unreadTotal}</span>}
                  </button>
                ))}
              </div>
            </div>

            <div className="thin-scrollbar min-h-0 flex-1 overflow-y-auto">
              {loading ? (
                <div className="flex items-center justify-center py-12"><Loader2 className="h-6 w-6 animate-spin text-gold" /></div>
              ) : rows.length === 0 ? (
                <div className="px-6 py-14 text-center text-sm text-muted-foreground">
                  <MessageSquare className="mx-auto mb-2 h-9 w-9 opacity-25" />
                  {debounced ? "Nothing matches your search." : filter === "unread" ? "No unread conversations." : "No conversations yet. Start one with New message or New discussion."}
                </div>
              ) : (
                <>
                  {rows.map((c) => {
                    const active = selected?.id === c.id;
                    return (
                      <motion.button key={c.id} layout="position" data-tour="conversation-record" data-tour-record="true" onClick={() => setSelected(c)} aria-current={active ? "true" : undefined}
                        className={`flex w-full items-center gap-3 border-b border-border/40 px-3 py-3 text-left transition-colors hover:bg-muted/40 ${active ? "bg-gold/10" : ""}`}>
                        {c.kind === "dm" && c.user ? <ChatAvatar name={c.user.name} url={c.user.avatar_url} id={c.user.id} size={42} /> : <GroupAvatar title={c.title} id={c.id} size={42} />}
                        <div className="min-w-0 flex-1">
                          <div className="flex items-baseline justify-between gap-2">
                            <span className={`truncate text-sm ${c.unread ? "font-semibold" : "font-medium"}`}>{c.title}</span>
                            <span className={`shrink-0 text-[10px] ${c.unread ? "font-semibold text-gold" : "text-muted-foreground"}`}>{listTime(c.last?.at ?? c.updated_at)}</span>
                          </div>
                          <div className="mt-0.5 flex items-center justify-between gap-2">
                            <p className={`truncate text-xs ${c.unread ? "text-foreground" : "text-muted-foreground"}`}>
                              {c.last ? <>{c.last.mine ? "You: " : c.kind === "group" ? `${c.last.author.split(" ")[0]}: ` : ""}{c.last.text}</> : <span className="italic">No messages yet</span>}
                            </p>
                            {c.unread > 0 && <span className="grid h-5 min-w-5 shrink-0 place-items-center rounded-full bg-gold px-1.5 text-[10px] font-bold text-black">{c.unread > 99 ? "99+" : c.unread}</span>}
                          </div>
                          {c.kind === "group" && (
                            <div className="mt-1 flex items-center gap-1">
                              {c.tag && <span className={`rounded border px-1.5 py-px text-[9px] font-medium ${TAG_COLORS[c.tag] ?? TAG_COLORS.General}`}>{c.tag}</span>}
                              {c.client_name && <span className="max-w-[120px] truncate rounded border border-gold/30 bg-gold/10 px-1.5 py-px text-[9px] font-medium text-gold">{c.client_name}</span>}
                            </div>
                          )}
                        </div>
                      </motion.button>
                    );
                  })}
                  {rows.length < total && (
                    <button onClick={loadMore} disabled={loadingMore} className="w-full py-3 text-xs font-medium text-gold hover:underline">
                      {loadingMore ? "Loading…" : `Show more (${total - rows.length} more)`}
                    </button>
                  )}
                </>
              )}
            </div>
          </div>

          {/* ── Chat ── */}
          <div className={`${selected ? "flex" : "hidden md:flex"} min-w-0 flex-1 flex-col`}>
            {selected && endpoints ? (
              <ChatRoom
                endpoints={endpoints}
                roomKey={selected.id}
                title={selected.title}
                subtitle={selected.kind === "dm" ? (selected.user?.role ?? "Direct message") : [selected.client_name, selected.tag].filter(Boolean).join(" · ")}
                leading={<>
                  <button onClick={() => setSelected(null)} aria-label="Back to list" className="grid h-8 w-8 place-items-center rounded-full text-muted-foreground hover:bg-muted md:hidden"><ArrowLeft className="h-4 w-4" /></button>
                  {selected.kind === "dm" && selected.user ? <ChatAvatar name={selected.user.name} url={selected.user.avatar_url} id={selected.user.id} size={36} /> : <GroupAvatar title={selected.title} id={selected.id} size={36} />}
                </>}
                actions={canManage(selected) ? (
                  <div className="flex items-center gap-1">
                    <button title="Rename" aria-label="Edit discussion" onClick={() => { setEditing(selected); setEditTitle(selected.title); setEditTag(selected.tag ?? "General"); }} className="rounded-full p-2 text-muted-foreground hover:bg-muted hover:text-foreground"><Pencil className="h-4 w-4" /></button>
                    <button title="Delete" aria-label="Delete discussion" onClick={() => setDeleting(selected)} className="rounded-full p-2 text-muted-foreground hover:bg-destructive/15 hover:text-destructive"><Trash2 className="h-4 w-4" /></button>
                  </div>
                ) : undefined}
                placeholder="Message…  (@ to mention)"
                emptyText="No messages yet. Say hello."
                forbiddenText="You do not have access to this conversation."
                heightClass="h-full"
              />
            ) : (
              <div className="glass flex h-full flex-col items-center justify-center gap-3 rounded-2xl text-muted-foreground">
                <span className="grid h-16 w-16 place-items-center rounded-full bg-gold/10 text-gold shadow-3d"><MessageSquare className="h-8 w-8" /></span>
                <p className="text-sm font-medium text-foreground">Select a conversation</p>
                <p className="max-w-xs text-center text-xs">Pick one from the list, or start a new message or discussion.</p>
              </div>
            )}
          </div>
        </div>
      </div>

      {/* New message: pick a person */}
      <Dialog open={showContacts} onOpenChange={setShowContacts}>
        <DialogContent className="max-w-sm">
          <DialogHeader><DialogTitle>New message</DialogTitle></DialogHeader>
          <input autoFocus placeholder="Search people…" value={contactQuery} onChange={(e) => setContactQuery(e.target.value)} aria-label="Search people"
            className="w-full rounded-md border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-gold" />
          <div className="max-h-72 overflow-y-auto" role="listbox" aria-label="People">
            {filteredContacts.map((c) => (
              <button key={c.id} role="option" onClick={() => openDm(c.id)} className="flex w-full items-center gap-2.5 rounded-md px-2 py-2 text-left text-sm hover:bg-muted">
                <ChatAvatar name={c.name} url={c.avatar_url} id={c.id} size={28} /><span>{c.name}</span>{c.role && <span className="text-xs text-muted-foreground">· {c.role}</span>}
              </button>
            ))}
            {filteredContacts.length === 0 && <p className="py-6 text-center text-xs text-muted-foreground">No people found.</p>}
          </div>
        </DialogContent>
      </Dialog>

      {/* New discussion */}
      <Dialog open={showNew} onOpenChange={setShowNew}>
        <DialogContent className="max-w-lg">
          <DialogHeader><DialogTitle>Start a new discussion</DialogTitle></DialogHeader>
          <div className="space-y-3">
            <input type="text" placeholder="Title…" value={newTitle} onChange={(e) => setNewTitle(e.target.value)} className="w-full rounded-md border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-gold" />
            <div className="flex flex-wrap items-center gap-3">
              <select value={newTag} onChange={(e) => setNewTag(e.target.value as Tag)} className="rounded-md border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-gold">{tagOptions.map((t) => <option key={t}>{t}</option>)}</select>
              {!isClientUser && <ClientCombobox clients={clients} value={newClientId} onChange={setNewClientId} />}
            </div>
            <textarea rows={3} placeholder="Write your first message…" value={newMessage} onChange={(e) => setNewMessage(e.target.value)} className="w-full resize-none rounded-md border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-gold" />
            <div className="flex justify-end gap-2">
              <Button variant="outline" onClick={() => setShowNew(false)}>Cancel</Button>
              <Button onClick={createThread} disabled={creating || !newTitle.trim() || !newMessage.trim()}>{creating ? <Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" /> : <Send className="mr-1.5 h-3.5 w-3.5" />}Post</Button>
            </div>
          </div>
        </DialogContent>
      </Dialog>

      {/* Rename / retag */}
      <Dialog open={!!editing} onOpenChange={(o) => !o && setEditing(null)}>
        <DialogContent className="max-w-md">
          <DialogHeader><DialogTitle>Edit discussion</DialogTitle></DialogHeader>
          <div className="space-y-3">
            <input value={editTitle} onChange={(e) => setEditTitle(e.target.value)} className="w-full rounded-md border border-border bg-background px-3 py-2 text-sm font-medium focus:outline-none focus:ring-1 focus:ring-gold" />
            <select value={editTag} onChange={(e) => setEditTag(e.target.value as Tag)} className="rounded-md border border-border bg-background px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-gold">{tagOptions.map((t) => <option key={t}>{t}</option>)}</select>
            <div className="flex justify-end gap-2"><Button variant="outline" onClick={() => setEditing(null)}>Cancel</Button><Button onClick={saveEdit} disabled={saving || !editTitle.trim()}>{saving ? <Loader2 className="h-4 w-4 animate-spin" /> : "Save"}</Button></div>
          </div>
        </DialogContent>
      </Dialog>

      {/* Delete */}
      <Dialog open={!!deleting} onOpenChange={(o) => !o && setDeleting(null)}>
        <DialogContent className="max-w-sm">
          <DialogHeader><DialogTitle>Delete this discussion?</DialogTitle></DialogHeader>
          <p className="text-sm text-muted-foreground">“{deleting?.title}” and all its messages will be deleted. This cannot be undone.</p>
          <div className="flex justify-end gap-2"><Button variant="outline" onClick={() => setDeleting(null)}>Cancel</Button><Button variant="destructive" onClick={confirmDelete} disabled={busyDelete}>{busyDelete ? <Loader2 className="h-4 w-4 animate-spin" /> : "Delete"}</Button></div>
        </DialogContent>
      </Dialog>
    </AppLayout>
  );
}
