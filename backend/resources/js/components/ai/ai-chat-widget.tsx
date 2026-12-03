import { Link, usePage } from "@inertiajs/react";
import { useCallback, useEffect, useRef, useState } from "react";
import { AnimatePresence, motion } from "framer-motion";
import { AiIcon } from "@/components/ai/ai-icon";
import { Copy, Check, Loader2, Plug, RotateCcw, Send, Sparkles, Square, Wrench, X } from "lucide-react";
import { api } from "@/lib/api-client";
import type { AIProviders } from "@/types";
import { streamAI, AiStreamError, type AiProvider } from "@/lib/ai-stream";
import { RichText } from "@/components/ai/rich-text";
import { CLIENT_PROMPTS, CLIENT_WELCOME, QUICK_PROMPTS, STAFF_WELCOME, TOOL_LABEL } from "@/components/ai/prompts";

interface Msg { role: "user" | "assistant"; content: string; tools?: string[]; error?: boolean; streaming?: boolean }

// Providers answer is cached for the page's lifetime (every page remounts the layout).
let providersCache: AIProviders | null | undefined;

/**
 * The AI Assistant as a floating chat at the bottom right of every page (Ctrl+J). Answers stream in as they are
 * written. The conversation lives in this browser tab only (sessionStorage), per user.
 */
export function AiChatWidget() {
  const { props } = usePage() as any;
  const userId = props.auth?.user?.id;
  const isClient = String(props.auth?.user?.role ?? "").startsWith("client");
  const storeKey = `ipflow.ai.chat.${userId}`;
  const welcome = isClient ? CLIENT_WELCOME : STAFF_WELCOME;
  const prompts = isClient ? CLIENT_PROMPTS : QUICK_PROMPTS;

  const [providers, setProviders] = useState<AIProviders | null | undefined>(providersCache);
  const [open, setOpen] = useState(false);
  const [provider, setProvider] = useState<AiProvider>("claude");
  const [messages, setMessages] = useState<Msg[]>(() => {
    try { const raw = sessionStorage.getItem(storeKey); if (raw) return JSON.parse(raw) as Msg[]; } catch { /* ignore */ }
    return [];
  });
  const [input, setInput] = useState("");
  const [busy, setBusy] = useState(false);
  const [wait, setWait] = useState(0);
  const [copied, setCopied] = useState<number | null>(null);
  const positionKey = `ipflow.ai.position.${userId}`;
  const [dragOffset, setDragOffset] = useState(() => {
    try {
      const saved = localStorage.getItem(positionKey);
      if (saved) {
        const parsed = JSON.parse(saved) as { x?: unknown; y?: unknown };
        return { x: typeof parsed.x === "number" ? parsed.x : 0, y: typeof parsed.y === "number" ? parsed.y : 0 };
      }
    } catch { /* ignore malformed or unavailable storage */ }
    return { x: 0, y: 0 };
  });
  const dragRef = useRef<{ x: number; y: number; moved: boolean } | null>(null);
  const suppressClickRef = useRef(false);
  const abortRef = useRef<AbortController | null>(null);
  const bottomRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLTextAreaElement>(null);
  const pending = useRef("");
  const flushTimer = useRef<ReturnType<typeof setTimeout> | null>(null);

  useEffect(() => {
    if (providersCache !== undefined) return;
    api.getAIProviders().then((p) => { providersCache = p; setProviders(p); }).catch(() => { providersCache = null; setProviders(null); });
  }, []);
  useEffect(() => { if (providers) setProvider(providers.personal?.provider ?? (providers.groq ? "groq" : "claude")); }, [providers]);

  useEffect(() => {
    try { sessionStorage.setItem(storeKey, JSON.stringify(messages.filter((m) => !m.streaming).slice(-40))); } catch { /* ignore */ }
  }, [messages, storeKey]);
  useEffect(() => { bottomRef.current?.scrollIntoView({ behavior: "smooth", block: "end" }); }, [messages, open]);
  useEffect(() => { if (open) setTimeout(() => inputRef.current?.focus(), 80); }, [open]);
  useEffect(() => {
    try { localStorage.setItem(positionKey, JSON.stringify(dragOffset)); } catch { /* ignore unavailable storage */ }
  }, [dragOffset, positionKey]);

  // Ctrl+J toggles, Esc closes.
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "j") { e.preventDefault(); setOpen((v) => !v); }
      else if (e.key === "Escape") setOpen(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  // "Try again in N s" countdown after a 429.
  useEffect(() => {
    if (wait <= 0) return;
    const t = setTimeout(() => setWait((w) => w - 1), 1000);
    return () => clearTimeout(t);
  }, [wait]);

  const brand = providers?.branding ?? { name: "AI Assistant", tagline: "Intellectual Property for You", icon_url: null };
  const ready = !!providers && (providers.claude || providers.groq);
  const append = useCallback((text: string) => {
    pending.current += text;
    if (flushTimer.current) return;
    flushTimer.current = setTimeout(() => {
      const chunk = pending.current; pending.current = ""; flushTimer.current = null;
      setMessages((prev) => { const copy = prev.slice(); const last = copy[copy.length - 1]; if (last?.streaming) copy[copy.length - 1] = { ...last, content: last.content + chunk }; return copy; });
    }, 40);
  }, []);

  async function send(text: string) {
    const query = text.trim();
    if (!query || busy || wait > 0 || !ready) return;
    const history = messages.filter((m) => !m.error && !m.streaming).map((m) => ({ role: m.role, content: m.content })).slice(-10);
    setMessages((p) => [...p, { role: "user", content: query }, { role: "assistant", content: "", streaming: true, tools: [] }]);
    setInput(""); setBusy(true);
    const ctl = new AbortController(); abortRef.current = ctl;
    const finish = (patch: Partial<Msg>) => {
      if (flushTimer.current) { clearTimeout(flushTimer.current); flushTimer.current = null; }
      const rest = pending.current; pending.current = "";
      setMessages((prev) => { const copy = prev.slice(); const last = copy[copy.length - 1]; if (last?.streaming) copy[copy.length - 1] = { ...last, content: last.content + rest, streaming: false, ...patch }; return copy; });
    };
    try {
      await streamAI({ query, provider, history }, (e) => {
        if (e.type === "token") append(e.text);
        else if (e.type === "tool") setMessages((prev) => { const c = prev.slice(); const l = c[c.length - 1]; if (l?.streaming) c[c.length - 1] = { ...l, tools: [...(l.tools ?? []), e.name] }; return c; });
        else finish({ tools: e.tools });
      }, ctl.signal);
      finish({});
    } catch (err) {
      if (ctl.signal.aborted) { finish({}); }
      else {
        const e = err instanceof AiStreamError ? err : null;
        if (e?.retryAfter) setWait(Math.min(300, e.retryAfter));
        finish({ error: true, content: e?.message ?? "Sorry, something went wrong. Please try again." });
        setMessages((prev) => { const l = prev[prev.length - 1]; return l && l.error && !l.content ? prev.slice(0, -1) : prev; });
      }
    } finally { setBusy(false); abortRef.current = null; }
  }

  const stop = () => abortRef.current?.abort();
  const reset = () => { abortRef.current?.abort(); setMessages([]); };
  const copy = (i: number, text: string) => { navigator.clipboard.writeText(text).then(() => { setCopied(i); setTimeout(() => setCopied(null), 1500); }).catch(() => {}); };
  const startDrag = (event: React.PointerEvent<HTMLElement>) => { if (event.button !== 0) return; event.stopPropagation(); dragRef.current = { x: event.clientX, y: event.clientY, moved: false }; event.currentTarget.setPointerCapture?.(event.pointerId); };
  const moveDrag = (event: React.PointerEvent<HTMLElement>) => { const drag = dragRef.current; if (!drag) return; const dx = event.clientX - drag.x; const dy = event.clientY - drag.y; if (Math.abs(dx) + Math.abs(dy) > 4) drag.moved = true; setDragOffset((current) => ({ x: current.x + dx, y: current.y + dy })); drag.x = event.clientX; drag.y = event.clientY; };
  const endDrag = () => { if (dragRef.current?.moved) suppressClickRef.current = true; dragRef.current = null; };
  const dragStyle = { translate: `${dragOffset.x}px ${dragOffset.y}px`, touchAction: "none" as const };

  if (!providers) return null;   // not allowed (403) or still loading

  return (
    <>
      {!open && (
        <button onClick={() => { if (suppressClickRef.current) { suppressClickRef.current = false; return; } setOpen(true); }} onPointerDown={startDrag} onPointerMove={moveDrag} onPointerUp={endDrag} onPointerCancel={endDrag} style={dragStyle} aria-label={`Open ${brand.name} (Ctrl+J)`} title={`${brand.name} (Ctrl+J)`}
          className="fixed bottom-5 right-5 z-40 grid h-14 w-14 cursor-move place-items-center rounded-full bg-[#0b1f3a] ring-2 ring-cyan-400/60 shadow-3d-lg transition-transform hover:scale-105 active:scale-95">
          <AiIcon size={38} url={brand.icon_url} />
        </button>
      )}
      <AnimatePresence>
        {open && (
          <motion.section role="dialog" aria-label={brand.name}
            initial={{ opacity: 0, y: 24, scale: 0.97 }} animate={{ opacity: 1, y: 0, scale: 1 }} exit={{ opacity: 0, y: 24, scale: 0.97 }} transition={{ type: "spring", stiffness: 380, damping: 32 }}
            style={dragStyle}
            className="fixed inset-x-2 bottom-2 z-50 flex h-[min(640px,calc(100dvh-1rem))] flex-col overflow-hidden rounded-2xl border border-border bg-background shadow-3d-lg sm:inset-x-auto sm:bottom-5 sm:right-5 sm:w-[400px]">
            <header className="flex items-center gap-2 border-b border-border bg-muted/40 px-3 py-2.5">
              <div onPointerDown={startDrag} onPointerMove={moveDrag} onPointerUp={endDrag} onPointerCancel={endDrag} title="Drag to move" className="flex min-w-0 flex-1 cursor-move items-center gap-2">
                <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[#0b1f3a] ring-1 ring-cyan-400/40"><AiIcon size={26} url={brand.icon_url} /></span>
                <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-semibold leading-tight">{brand.name}</p>
                {brand.tagline && <p className="truncate text-[10px] text-muted-foreground">{brand.tagline}</p>}
                </div>
              </div>
              {providers.claude && providers.groq && (
                <select value={provider} onChange={(e) => setProvider(e.target.value as AiProvider)} aria-label="Model" className="rounded-md border border-border bg-background px-1.5 py-1 text-xs">
                  <option value="claude">Claude</option><option value="groq">Groq</option>
                </select>
              )}
              <Link href="/ai" onPointerDown={(event) => event.stopPropagation()} title="Connect the Claude app" aria-label="Connect Claude" className="rounded-full p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground"><Plug className="h-4 w-4" /></Link>
              {messages.length > 0 && <button onPointerDown={(event) => event.stopPropagation()} onClick={reset} title="New chat" aria-label="New chat" className="rounded-full p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground"><RotateCcw className="h-4 w-4" /></button>}
              <button onPointerDown={(event) => event.stopPropagation()} onClick={() => setOpen(false)} aria-label="Close" className="rounded-full p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground"><X className="h-4 w-4" /></button>
            </header>

            <div className="thin-scrollbar flex-1 space-y-3 overflow-y-auto px-3 py-3" role="log" aria-live="polite">
              {!ready && <p className="rounded-lg border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-700 dark:text-amber-300">No AI key is set up yet. A System Admin can add one on the Integrations page.</p>}
              {messages.length === 0 && (
                <>
                  <div className="rounded-2xl rounded-bl-sm bg-muted px-3.5 py-2.5 text-sm">{welcome}</div>
                  <div className="flex flex-wrap gap-1.5">
                    {prompts.slice(0, 6).map((q) => (
                      <button key={q} onClick={() => send(q)} disabled={!ready || busy} className="rounded-full border border-border px-2.5 py-1 text-xs text-foreground transition-colors hover:border-gold/50 hover:bg-gold/10 disabled:opacity-50">{q}</button>
                    ))}
                  </div>
                </>
              )}
              {messages.map((m, i) => (
                <div key={i} className={`flex ${m.role === "user" ? "justify-end" : "justify-start"}`}>
                  <div className={`group relative flex max-w-[88%] flex-col gap-1 ${m.role === "user" ? "items-end" : "items-start"}`}>
                    <div className={`rounded-2xl px-3.5 py-2 text-sm leading-relaxed ${m.role === "user" ? "rounded-br-sm bg-gold font-medium text-black"
                      : m.error ? "rounded-bl-sm border border-red-500/30 bg-red-500/10" : "rounded-bl-sm bg-muted"}`}>
                      {m.role === "assistant" ? (m.content ? <RichText text={m.content} /> : <Loader2 className="h-4 w-4 animate-spin text-gold" />) : m.content}
                      {m.streaming && m.content && <span className="ml-0.5 inline-block h-3.5 w-1.5 animate-pulse bg-gold align-middle" />}
                    </div>
                    {m.tools && m.tools.length > 0 && (
                      <div className="flex items-center gap-1 text-[10px] text-muted-foreground"><Wrench className="h-3 w-3" />{m.streaming ? "Looking up" : "Looked up"}: {[...new Set(m.tools)].map((t) => TOOL_LABEL[t] ?? t).join(", ")}</div>
                    )}
                    {m.role === "assistant" && !m.streaming && m.content && !m.error && (
                      <button onClick={() => copy(i, m.content)} aria-label="Copy answer" className="absolute -right-1 -top-2 hidden rounded-full border border-border bg-background p-1 text-muted-foreground shadow-sm hover:text-foreground group-hover:block">
                        {copied === i ? <Check className="h-3 w-3 text-green-600" /> : <Copy className="h-3 w-3" />}
                      </button>
                    )}
                  </div>
                </div>
              ))}
              <div ref={bottomRef} />
            </div>

            <div className="border-t border-border bg-background p-2.5">
              {wait > 0 && <p role="status" className="mb-1.5 text-center text-xs text-amber-600">Too many questions. You can ask again in {wait}s.</p>}
              <div className="flex items-end gap-2">
                <textarea ref={inputRef} rows={1} value={input} maxLength={2000} disabled={!ready || wait > 0} aria-label="Ask the assistant"
                  onChange={(e) => setInput(e.target.value)}
                  onKeyDown={(e) => { if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); send(input); } }}
                  placeholder="Ask about cases, deadlines, billing…"
                  className="max-h-28 min-h-[40px] flex-1 resize-none rounded-2xl border border-border bg-background px-3.5 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-gold/30 disabled:opacity-60" />
                {busy ? (
                  <button onClick={stop} aria-label="Stop" title="Stop" className="mb-0.5 grid h-10 w-10 place-items-center rounded-full bg-muted text-foreground hover:bg-muted/70"><Square className="h-4 w-4 fill-current" /></button>
                ) : (
                  <button onClick={() => send(input)} disabled={!ready || wait > 0 || !input.trim()} aria-label="Send" className="mb-0.5 grid h-10 w-10 place-items-center rounded-full bg-gold text-black shadow-3d transition-transform hover:scale-105 disabled:opacity-40 disabled:hover:scale-100"><Send className="h-4 w-4" /></button>
                )}
              </div>
            </div>
          </motion.section>
        )}
      </AnimatePresence>
    </>
  );
}
