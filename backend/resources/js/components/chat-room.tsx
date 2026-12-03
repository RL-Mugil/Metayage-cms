import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { usePage } from "@inertiajs/react";
import { motion } from "framer-motion";
import { Loader2, Paperclip, Send, X, Pencil, Trash2, Check, CheckCheck, Download, FileText, Users, Reply, Smile } from "lucide-react";
import echo from "@/lib/echo";
import { EmojiPicker } from "@/components/chat/emoji-picker";

/* ─────────────────────────── Types ─────────────────────────── */

export interface ChatAttachment { name: string; path: string; size: number; type: string }
export interface ChatMessage {
  id: number;
  thread_id: number;
  author_id: number;
  author: string;
  avatar_url?: string | null;
  role?: string | null;
  content: string;
  attachments: ChatAttachment[];
  mentions: number[];
  reply_to?: { id: number; author: string; snippet: string } | null;
  edited_at?: string | null;
  created_at: string;
}
export interface ChatParticipant { id: number; name: string; role?: string | null; avatar_url?: string | null }
export interface ChatState {
  thread_id: number;
  channel: string;
  current_user: { id: number; name: string };
  can_moderate: boolean;
  participants: ChatParticipant[];
  messages: ChatMessage[];
  has_more?: boolean;
  reads: Record<string, number>;
}

/** The data plumbing a room needs — bound to project / DM / group endpoints. */
export interface ChatEndpoints {
  load: () => Promise<ChatState>;
  loadHistory?: (before: number) => Promise<{ messages: ChatMessage[]; has_more: boolean }>;
  send: (payload: { content?: string; mentions?: number[]; attachments?: File[]; reply_to_id?: number }) => Promise<ChatMessage>;
  edit: (messageId: number, content: string) => Promise<ChatMessage>;
  remove: (messageId: number) => Promise<void>;
  markRead: (lastReadMessageId: number) => Promise<void>;
  downloadAttachment: (path: string, name: string) => Promise<void>;
  /** Replying to a message is offered only where the server supports it. */
  supportsReply?: boolean;
  /** URL that shows an image attachment in the chat itself (omit for download-only). */
  inlineImageUrl?: (path: string) => string;
}

/** Client-side attachment guardrails (mirror the server validation). */
const MAX_ATTACH_BYTES = 50 * 1024 * 1024; // 50 MB
const ALLOWED_EXT = ["pdf", "doc", "docx", "xls", "xlsx", "ppt", "pptx", "txt", "csv", "png", "jpg", "jpeg", "gif", "zip"];
const IMAGE_EXT = ["png", "jpg", "jpeg", "gif", "webp"];
function rejectReason(f: File): string | null {
  const ext = f.name.split(".").pop()?.toLowerCase() ?? "";
  if (!ALLOWED_EXT.includes(ext)) return `“${f.name}”: unsupported type (.${ext})`;
  if (f.size > MAX_ATTACH_BYTES) return `“${f.name}”: over 50 MB`;
  return null;
}
const isImage = (a: ChatAttachment) => IMAGE_EXT.includes(a.name.split(".").pop()?.toLowerCase() ?? "");

interface ChatRoomProps {
  endpoints: ChatEndpoints;
  /** Changing this re-initialises the room (switch between DMs/threads). */
  roomKey: string | number;
  title?: string;
  /** Second header line (e.g. the client and tag); the people count is appended. */
  subtitle?: string;
  /** Left of the title (an avatar, a Back button on small screens). */
  leading?: ReactNode;
  /** Right of the title (menu, edit, delete ...). */
  actions?: ReactNode;
  placeholder?: string;
  emptyText?: string;
  forbiddenText?: string;
  heightClass?: string;
  /** Sender names above other people's bubbles; default: only when more than two people are in the room. */
  showSender?: boolean;
}

/* ─────────────────────────── Helpers ─────────────────────────── */

function initials(name: string): string {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]?.toUpperCase()).join("") || "?";
}
const PALETTE = ["bg-blue-500", "bg-emerald-500", "bg-violet-500", "bg-amber-500", "bg-rose-500", "bg-cyan-600", "bg-indigo-500", "bg-teal-500"];
const NAME_TEXT = ["text-blue-600", "text-emerald-600", "text-violet-600", "text-amber-600", "text-rose-600", "text-cyan-700", "text-indigo-600", "text-teal-600"];
export function ChatAvatar({ name, url, id, size = 32 }: { name: string; url?: string | null; id: number; size?: number }) {
  const px = { width: size, height: size };
  if (url) return <img src={url} alt={name} style={px} className="rounded-full object-cover" />;
  return (
    <span style={{ ...px, fontSize: Math.max(9, size * 0.34) }} className={`flex shrink-0 items-center justify-center rounded-full font-semibold text-white ${PALETTE[id % PALETTE.length]}`}>
      {initials(name)}
    </span>
  );
}
const Avatar = ChatAvatar;
function fmtTime(iso: string): string {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? "" : new Intl.DateTimeFormat("en-GB", { hour: "2-digit", minute: "2-digit" }).format(d);
}
function fmtDay(iso: string): string {
  const d = new Date(iso);
  const today = new Date();
  const yest = new Date(); yest.setDate(today.getDate() - 1);
  if (d.toDateString() === today.toDateString()) return "Today";
  if (d.toDateString() === yest.toDateString()) return "Yesterday";
  return new Intl.DateTimeFormat("en-GB", { day: "2-digit", month: "short", year: "numeric" }).format(d);
}
function fmtSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1048576) return `${(bytes / 1024).toFixed(0)} KB`;
  return `${(bytes / 1048576).toFixed(1)} MB`;
}
/** Highlight @mentions of known participants — full name, not just first word. */
function renderContent(text: string, names: string[]): React.ReactNode {
  if (!names.length) return text;
  const escaped = names.slice().sort((a, b) => b.length - a.length)
    .map((n) => n.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"));
  const re = new RegExp(`(@(?:${escaped.join("|")}))`, "g");
  return text.split(re).map((part, i) =>
    part.startsWith("@") && names.some((n) => part === "@" + n)
      ? <span key={i} className="rounded bg-gold/20 px-1 font-medium text-gold">{part}</span>
      : <span key={i}>{part}</span>,
  );
}

/* ─────────────────────────── Component ─────────────────────────── */

export function ChatRoom({ endpoints, roomKey, title = "Discussion", subtitle, leading, actions, placeholder = "Message…  (@ to mention)", emptyText = "No messages yet.", forbiddenText = "You do not have access to this conversation.", heightClass = "h-[560px]", showSender }: ChatRoomProps) {
  const page = usePage<{ auth?: { user?: { id?: number; role?: string } } }>();
  const meId = page.props.auth?.user?.id ?? 0;

  const [state, setState] = useState<ChatState | null>(null);
  const [loading, setLoading] = useState(true);
  const [forbidden, setForbidden] = useState(false);
  const [draft, setDraft] = useState("");
  const [files, setFiles] = useState<File[]>([]);
  const [sending, setSending] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [editText, setEditText] = useState("");
  const [typingUsers, setTypingUsers] = useState<Record<number, string>>({});
  const [mentionOpen, setMentionOpen] = useState(false);
  const [mentionQuery, setMentionQuery] = useState("");
  const [showRoster, setShowRoster] = useState(false);
  const [hasMore, setHasMore] = useState(false);
  const [loadingOlder, setLoadingOlder] = useState(false);
  const [attachError, setAttachError] = useState<string | null>(null);
  const [replyTo, setReplyTo] = useState<ChatMessage | null>(null);
  const [emojiOpen, setEmojiOpen] = useState(false);
  const [freshId, setFreshId] = useState<number | null>(null);   // only a message that just arrived animates in

  const scrollRef = useRef<HTMLDivElement | null>(null);
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const draftRef = useRef<HTMLTextAreaElement | null>(null);
  const typingTimers = useRef<Record<number, ReturnType<typeof setTimeout>>>({});
  const lastWhisper = useRef(0);
  const channelRef = useRef<ReturnType<typeof echo.private> | null>(null);
  // Keep the latest endpoints without re-subscribing the socket each render.
  const epRef = useRef(endpoints);
  epRef.current = endpoints;

  const messages = state?.messages ?? [];
  const participants = state?.participants ?? [];
  const mentionNames = useMemo(
    () => [...participants.map((p) => p.name), state?.current_user.name].filter(Boolean) as string[],
    [participants, state?.current_user.name],
  );
  const senderNames = showSender ?? participants.length > 2;

  const isNearBottom = () => {
    const el = scrollRef.current;
    if (!el) return true;
    return el.scrollHeight - el.scrollTop - el.clientHeight < 120;
  };
  const scrollToBottom = useCallback((smooth = true) => {
    const el = scrollRef.current;
    if (el) el.scrollTo({ top: el.scrollHeight, behavior: smooth ? "smooth" : "auto" });
  }, []);

  /* ── Load older messages on scroll-up, preserving position ── */
  const loadOlder = useCallback(async () => {
    const el = scrollRef.current;
    const oldest = messages.length ? messages[0].id : 0;
    if (!hasMore || loadingOlder || !epRef.current.loadHistory || !oldest) return;
    setLoadingOlder(true);
    const prevHeight = el?.scrollHeight ?? 0;
    try {
      const res = await epRef.current.loadHistory(oldest);
      setState((s) => (s ? {
        ...s,
        messages: [...res.messages.filter((r) => !s.messages.some((m) => m.id === r.id)), ...s.messages],
      } : s));
      setHasMore(res.has_more);
      requestAnimationFrame(() => {
        const el2 = scrollRef.current;
        if (el2) el2.scrollTop = el2.scrollHeight - prevHeight;
      });
    } catch { /* noop */ }
    finally { setLoadingOlder(false); }
  }, [hasMore, loadingOlder, messages]);

  const onScroll = () => {
    const el = scrollRef.current;
    if (el && el.scrollTop < 60) loadOlder();
  };

  /* ── Load ── */
  useEffect(() => {
    let active = true;
    setLoading(true); setForbidden(false); setState(null); setReplyTo(null); setEmojiOpen(false);
    epRef.current.load()
      .then((data) => {
        if (!active) return;
        setState(data);
        setHasMore(!!data.has_more);
        setTimeout(() => scrollToBottom(false), 50);
        const lastId = data.messages.length ? data.messages[data.messages.length - 1].id : 0;
        if (lastId) epRef.current.markRead(lastId).catch(() => {});
      })
      .catch((e: unknown) => {
        if (!active) return;
        if (e instanceof Error && /restricted|Forbidden|403/i.test(e.message)) setForbidden(true);
        setState(null);
      })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [roomKey, scrollToBottom]);

  /* ── Subscribe ── */
  useEffect(() => {
    if (!state?.channel) return;
    let channel: ReturnType<typeof echo.private>;
    try {
      channel = echo.private(state.channel);
      channelRef.current = channel;
    } catch { return; }

    const merge = (updater: (s: ChatState) => ChatState) => setState((s) => (s ? updater(s) : s));

    channel.listen(".chat", (e: { action: string; data: any }) => {
      if (e.action === "message.sent") {
        const near = isNearBottom();
        merge((s) => s.messages.some((m) => m.id === e.data.id) ? s : { ...s, messages: [...s.messages, e.data] });
        setFreshId(e.data.id);
        setTypingUsers((t) => { const n = { ...t }; delete n[e.data.author_id]; return n; });
        if (near) setTimeout(() => scrollToBottom(), 60);
        epRef.current.markRead(e.data.id).catch(() => {});
      } else if (e.action === "message.updated") {
        merge((s) => ({ ...s, messages: s.messages.map((m) => (m.id === e.data.id ? { ...m, ...e.data } : m)) }));
      } else if (e.action === "message.deleted") {
        merge((s) => ({ ...s, messages: s.messages.filter((m) => m.id !== e.data.id) }));
      } else if (e.action === "read") {
        merge((s) => ({ ...s, reads: { ...s.reads, [e.data.user_id]: e.data.last_read_message_id } }));
      }
    });

    channel.listenForWhisper("typing", (e: { id: number; name: string }) => {
      if (e.id === meId) return;
      setTypingUsers((t) => ({ ...t, [e.id]: e.name }));
      clearTimeout(typingTimers.current[e.id]);
      typingTimers.current[e.id] = setTimeout(() => {
        setTypingUsers((t) => { const n = { ...t }; delete n[e.id]; return n; });
      }, 3500);
    });

    const chan = state.channel;
    return () => { try { echo.leave(chan); } catch { /* noop */ } channelRef.current = null; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [state?.channel, meId]);

  /* ── Typing whisper ── */
  const emitTyping = () => {
    const now = Date.now();
    if (now - lastWhisper.current < 1500) return;
    lastWhisper.current = now;
    try { channelRef.current?.whisper("typing", { id: meId, name: state?.current_user.name ?? "" }); } catch { /* noop */ }
  };

  /* ── @mention autocomplete ── */
  const mentionMatches = useMemo(() => {
    if (!mentionOpen) return [];
    const q = mentionQuery.toLowerCase();
    return participants.filter((p) => p.id !== meId && p.name.toLowerCase().includes(q)).slice(0, 6);
  }, [mentionOpen, mentionQuery, participants, meId]);

  const onDraftChange = (value: string) => {
    setDraft(value);
    emitTyping();
    const m = value.match(/@([\w.\- ]*)$/);
    if (m) { setMentionOpen(true); setMentionQuery(m[1]); }
    else setMentionOpen(false);
  };
  const pickMention = (p: ChatParticipant) => {
    setDraft((d) => d.replace(/@([\w.\- ]*)$/, `@${p.name} `));
    setMentionOpen(false);
  };
  const insertEmoji = (emoji: string) => {
    const el = draftRef.current;
    if (!el) { setDraft((d) => d + emoji); return; }
    const start = el.selectionStart ?? draft.length;
    const end = el.selectionEnd ?? draft.length;
    setDraft(draft.slice(0, start) + emoji + draft.slice(end));
    requestAnimationFrame(() => { el.focus(); el.setSelectionRange(start + emoji.length, start + emoji.length); });
  };

  /* ── Send ── */
  const resolveMentions = (text: string): number[] =>
    participants.filter((p) => text.includes(`@${p.name}`)).map((p) => p.id);

  const send = async () => {
    const content = draft.trim();
    if ((!content && files.length === 0) || sending) return;
    setSending(true);
    const mentions = resolveMentions(content);
    const attached = files;
    const quoted = replyTo;
    setDraft(""); setFiles([]); setMentionOpen(false); setAttachError(null); setReplyTo(null); setEmojiOpen(false);
    try {
      const msg = await epRef.current.send({ content, mentions, attachments: attached, reply_to_id: quoted?.id });
      setState((s) => (s && !s.messages.some((m) => m.id === msg.id) ? { ...s, messages: [...s.messages, msg] } : s));
      setFreshId(msg.id);
      setTimeout(() => scrollToBottom(), 60);
    } catch {
      setDraft(content); setFiles(attached); setReplyTo(quoted);
    } finally { setSending(false); }
  };

  const saveEdit = async (id: number) => {
    const text = editText.trim();
    if (!text) return;
    try {
      const updated = await epRef.current.edit(id, text);
      setState((s) => (s ? { ...s, messages: s.messages.map((m) => (m.id === id ? { ...m, ...updated } : m)) } : s));
    } catch { /* noop */ }
    setEditingId(null); setEditText("");
  };
  const remove = async (id: number) => {
    if (!confirm("Delete this message?")) return;
    setState((s) => (s ? { ...s, messages: s.messages.filter((m) => m.id !== id) } : s));
    try { await epRef.current.remove(id); } catch { /* noop */ }
  };
  const jumpTo = (id: number) => {
    const el = scrollRef.current?.querySelector<HTMLElement>(`[data-mid="${id}"]`);
    if (!el) return;
    el.scrollIntoView({ behavior: "smooth", block: "center" });
    el.classList.add("ring-2", "ring-gold/60");
    setTimeout(() => el.classList.remove("ring-2", "ring-gold/60"), 1200);
  };

  /* ── Ticks: ✓ sent, ✓✓ read (blue) once everyone else has read it ── */
  const others = useMemo(() => participants.filter((p) => p.id !== meId), [participants, meId]);
  const readState = (m: ChatMessage): "sent" | "some" | "all" => {
    if (!state || others.length === 0) return "sent";
    const readers = others.filter((p) => (state.reads[String(p.id)] ?? 0) >= m.id).length;
    return readers === 0 ? "sent" : readers === others.length ? "all" : "some";
  };

  /* ─────────── Render ─────────── */

  if (loading) return <div className={`flex ${heightClass} items-center justify-center`}><Loader2 className="h-6 w-6 animate-spin text-muted-foreground" /></div>;
  if (forbidden) return (
    <div className={`flex ${heightClass} flex-col items-center justify-center text-center`}>
      <Users className="h-8 w-8 text-muted-foreground" />
      <p className="mt-3 text-sm font-semibold">Restricted conversation</p>
      <p className="mt-1 max-w-md text-sm text-muted-foreground">{forbiddenText}</p>
    </div>
  );
  if (!state) return <p className="py-10 text-center text-sm text-muted-foreground">This conversation is unavailable.</p>;

  return (
    <div className={`flex ${heightClass} min-h-[420px] flex-col overflow-hidden rounded-2xl border border-border bg-background`}>
      {/* Header: one line (who, what, actions) */}
      <div className="flex items-center gap-3 border-b border-border bg-background/80 px-3 py-2.5 backdrop-blur">
        {leading ?? (
          <div className="flex -space-x-2">{participants.slice(0, 4).map((p) => <Avatar key={p.id} name={p.name} url={p.avatar_url} id={p.id} size={30} />)}</div>
        )}
        <div className="min-w-0 flex-1">
          <p className="truncate text-sm font-semibold leading-tight">{title}</p>
          <button onClick={() => setShowRoster((v) => !v)} className="block max-w-full truncate text-left text-[11px] text-muted-foreground hover:text-foreground">
            {subtitle ? `${subtitle} · ` : ""}{participants.length} {participants.length === 1 ? "person" : "people"}
            {Object.values(typingUsers).length > 0 && <span className="ml-1.5 italic text-emerald-600">· {Object.values(typingUsers).slice(0, 2).join(", ")} typing…</span>}
          </button>
        </div>
        {actions}
      </div>

      {showRoster && (
        <div className="border-b border-border bg-muted/20 px-4 py-2">
          <div className="flex flex-wrap gap-2">
            {participants.map((p) => (
              <span key={p.id} className="flex items-center gap-1.5 rounded-full border border-border bg-background px-2 py-0.5 text-xs">
                <Avatar name={p.name} url={p.avatar_url} id={p.id} size={18} />
                {p.name}{p.role ? <span className="text-muted-foreground">· {p.role}</span> : null}
              </span>
            ))}
          </div>
        </div>
      )}

      {/* Messages */}
      <div ref={scrollRef} onScroll={onScroll} role="log" aria-label="Messages" aria-live="polite"
        className="surface-mesh thin-scrollbar flex-1 space-y-1 overflow-y-auto px-3 py-3 sm:px-5">
        {hasMore && (
          <div className="flex justify-center py-2">
            {loadingOlder
              ? <Loader2 className="h-4 w-4 animate-spin text-muted-foreground" />
              : <button onClick={loadOlder} className="rounded-full bg-muted/70 px-3 py-1 text-[11px] text-muted-foreground hover:text-foreground">Load earlier messages</button>}
          </div>
        )}
        {messages.length === 0 && <p className="py-10 text-center text-sm text-muted-foreground">{emptyText}</p>}
        {messages.map((m, i) => {
          const prev = messages[i - 1];
          const next = messages[i + 1];
          const showDay = !prev || fmtDay(prev.created_at) !== fmtDay(m.created_at);
          const grouped = prev && !showDay && prev.author_id === m.author_id
            && new Date(m.created_at).getTime() - new Date(prev.created_at).getTime() < 5 * 60 * 1000;
          const lastOfRun = !next || next.author_id !== m.author_id || fmtDay(next.created_at) !== fmtDay(m.created_at);
          const mine = m.author_id === meId;
          const seen = mine ? readState(m) : null;
          const bubble = (
            <div data-mid={m.id}
              className={`group relative max-w-[82%] rounded-2xl px-3 py-1.5 text-sm shadow-3d transition-shadow sm:max-w-[70%] ${mine
                ? "rounded-br-md border border-gold/30 bg-gradient-to-br from-gold/25 to-gold/10"
                : "rounded-bl-md border border-border/70 bg-background/90"}`}>
              {senderNames && !mine && !grouped && (
                <p className={`mb-0.5 text-[11px] font-semibold ${NAME_TEXT[m.author_id % NAME_TEXT.length]}`}>{m.author}{m.role ? <span className="ml-1 font-normal text-muted-foreground">· {m.role}</span> : null}</p>
              )}
              {m.reply_to && (
                <button type="button" onClick={() => jumpTo(m.reply_to!.id)} className="mb-1 block w-full rounded-lg border-l-4 border-gold bg-black/5 px-2 py-1 text-left dark:bg-white/5">
                  <span className="block text-[11px] font-semibold text-gold">{m.reply_to.author}</span>
                  <span className="block truncate text-[11px] text-muted-foreground">{m.reply_to.snippet}</span>
                </button>
              )}
              {editingId === m.id ? (
                <div className="flex items-center gap-2">
                  <input autoFocus value={editText} onChange={(e) => setEditText(e.target.value)}
                    onKeyDown={(e) => { if (e.key === "Enter") saveEdit(m.id); if (e.key === "Escape") setEditingId(null); }}
                    className="min-w-[200px] flex-1 rounded-md border border-border bg-background px-2 py-1 text-sm" />
                  <button onClick={() => saveEdit(m.id)} className="text-emerald-600" aria-label="Save"><Check className="h-4 w-4" /></button>
                  <button onClick={() => setEditingId(null)} className="text-muted-foreground" aria-label="Cancel"><X className="h-4 w-4" /></button>
                </div>
              ) : (
                <>
                  {m.content && <p className="whitespace-pre-wrap break-words leading-relaxed">{renderContent(m.content, mentionNames)}</p>}
                  {m.attachments?.length > 0 && (
                    <div className="mt-1 flex flex-col gap-1.5">
                      {m.attachments.map((a) => isImage(a) && epRef.current.inlineImageUrl ? (
                        <a key={a.path} href={epRef.current.inlineImageUrl(a.path)} target="_blank" rel="noreferrer" className="block overflow-hidden rounded-xl border border-border/60">
                          <img src={epRef.current.inlineImageUrl(a.path)} alt={a.name} loading="lazy" className="max-h-56 w-full object-cover" />
                        </a>
                      ) : (
                        <button key={a.path} onClick={() => epRef.current.downloadAttachment(a.path, a.name)}
                          className="flex items-center gap-2 rounded-xl border border-border/60 bg-muted/40 px-2.5 py-2 text-left text-xs hover:bg-muted">
                          <FileText className="h-5 w-5 shrink-0 text-gold" />
                          <span className="min-w-0"><span className="block max-w-[200px] truncate font-medium">{a.name}</span>
                            <span className="text-[10px] text-muted-foreground">{fmtSize(a.size)}</span></span>
                          <Download className="h-3.5 w-3.5 text-muted-foreground" />
                        </button>
                      ))}
                    </div>
                  )}
                </>
              )}
              <div className="mt-0.5 flex items-center justify-end gap-1 text-[10px] text-muted-foreground">
                {m.edited_at && <span>edited</span>}
                <span className="tabular-nums">{fmtTime(m.created_at)}</span>
                {mine && (seen === "sent"
                  ? <Check className="h-3.5 w-3.5" aria-label="Sent" />
                  : <CheckCheck className={`h-3.5 w-3.5 ${seen === "all" ? "text-sky-500" : ""}`} aria-label={seen === "all" ? "Read" : "Read by some"} />)}
              </div>
              {/* hover actions */}
              {editingId !== m.id && (
                <div className={`absolute -top-3 hidden gap-1 group-hover:flex ${mine ? "right-2" : "left-2"}`}>
                  {epRef.current.supportsReply && <button onClick={() => { setReplyTo(m); draftRef.current?.focus(); }} title="Reply" aria-label="Reply" className="rounded-full border border-border bg-background p-1 text-muted-foreground shadow-sm hover:text-foreground"><Reply className="h-3 w-3" /></button>}
                  {mine && <button onClick={() => { setEditingId(m.id); setEditText(m.content); }} title="Edit" aria-label="Edit" className="rounded-full border border-border bg-background p-1 text-muted-foreground shadow-sm hover:text-foreground"><Pencil className="h-3 w-3" /></button>}
                  {(mine || state.can_moderate) && <button onClick={() => remove(m.id)} title="Delete" aria-label="Delete" className="rounded-full border border-border bg-background p-1 text-muted-foreground shadow-sm hover:text-destructive"><Trash2 className="h-3 w-3" /></button>}
                </div>
              )}
            </div>
          );
          return (
            <div key={m.id}>
              {showDay && (
                <div className="my-3 flex justify-center">
                  <span className="rounded-full bg-muted/80 px-3 py-0.5 text-[10px] font-medium uppercase tracking-wide text-muted-foreground shadow-sm">{fmtDay(m.created_at)}</span>
                </div>
              )}
              <motion.div initial={m.id === freshId ? { opacity: 0, y: 10, scale: 0.97 } : false} animate={{ opacity: 1, y: 0, scale: 1 }} transition={{ type: "spring", stiffness: 380, damping: 28 }}
                className={`flex items-end gap-2 ${mine ? "justify-end" : "justify-start"} ${grouped ? "mt-0.5" : "mt-2"}`}>
                {!mine && senderNames && (
                  <div className="w-7 shrink-0">{lastOfRun && <Avatar name={m.author} url={m.avatar_url} id={m.author_id} size={28} />}</div>
                )}
                {bubble}
              </motion.div>
            </div>
          );
        })}
      </div>

      {/* Composer */}
      <div className="relative border-t border-border bg-background/90 p-2.5">
        {emojiOpen && <EmojiPicker onPick={insertEmoji} onClose={() => setEmojiOpen(false)} />}
        {mentionOpen && mentionMatches.length > 0 && (
          <div className="absolute bottom-full left-3 mb-1 w-64 overflow-hidden rounded-md border border-border bg-popover shadow-lg">
            {mentionMatches.map((p) => (
              <button key={p.id} onClick={() => pickMention(p)} className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-muted">
                <Avatar name={p.name} url={p.avatar_url} id={p.id} size={22} />
                <span>{p.name}</span>{p.role && <span className="text-xs text-muted-foreground">· {p.role}</span>}
              </button>
            ))}
          </div>
        )}
        {replyTo && (
          <div className="mb-2 flex items-center gap-2 rounded-xl border-l-4 border-gold bg-muted/40 px-2.5 py-1.5">
            <div className="min-w-0 flex-1"><p className="text-[11px] font-semibold text-gold">Replying to {replyTo.author_id === meId ? "yourself" : replyTo.author}</p><p className="truncate text-xs text-muted-foreground">{replyTo.content || "Attachment"}</p></div>
            <button onClick={() => setReplyTo(null)} aria-label="Cancel reply" className="text-muted-foreground hover:text-foreground"><X className="h-4 w-4" /></button>
          </div>
        )}
        {attachError && <p role="alert" className="mb-2 text-xs text-destructive">{attachError}</p>}
        {files.length > 0 && (
          <div className="mb-2 flex flex-wrap gap-2">
            {files.map((f, i) => (
              <span key={i} className="flex items-center gap-1.5 rounded-xl border border-border bg-muted/30 px-2 py-1 text-xs">
                <FileText className="h-3.5 w-3.5 text-muted-foreground" /><span className="max-w-[140px] truncate">{f.name}</span>
                <button aria-label={`Remove ${f.name}`} onClick={() => setFiles((fs) => fs.filter((_, j) => j !== i))}><X className="h-3.5 w-3.5 text-muted-foreground hover:text-destructive" /></button>
              </span>
            ))}
          </div>
        )}
        <div className="flex items-end gap-1.5">
          <button aria-label="Emoji" title="Emoji" onClick={() => setEmojiOpen((v) => !v)} className={`mb-0.5 rounded-full p-2 hover:bg-muted ${emojiOpen ? "text-gold" : "text-muted-foreground hover:text-foreground"}`}><Smile className="h-5 w-5" /></button>
          <button aria-label="Attach files" onClick={() => fileInputRef.current?.click()} title="Attach files" className="mb-0.5 rounded-full p-2 text-muted-foreground hover:bg-muted hover:text-foreground"><Paperclip className="h-5 w-5" /></button>
          <input ref={fileInputRef} type="file" multiple hidden aria-hidden="true"
            onChange={(e) => {
              const picked = Array.from(e.target.files ?? []);
              const rejected = picked.map(rejectReason).find(Boolean) ?? null;
              setAttachError(rejected);
              setFiles((fs) => [...fs, ...picked.filter((f) => !rejectReason(f))]);
              e.target.value = "";
            }} />
          <textarea ref={draftRef} value={draft} onChange={(e) => onDraftChange(e.target.value)}
            onKeyDown={(e) => { if (e.key === "Enter" && !e.shiftKey && !mentionOpen) { e.preventDefault(); send(); } }}
            rows={1} placeholder={placeholder} aria-label="Message"
            className="max-h-32 min-h-[40px] flex-1 resize-none rounded-2xl border border-border bg-background px-3.5 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-gold/30" />
          <button aria-label="Send message" onClick={send} disabled={sending || (!draft.trim() && files.length === 0)}
            className="mb-0.5 grid h-10 w-10 place-items-center rounded-full bg-gold text-black shadow-3d transition-transform hover:scale-105 disabled:opacity-40 disabled:hover:scale-100">
            {sending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
          </button>
        </div>
      </div>
    </div>
  );
}
