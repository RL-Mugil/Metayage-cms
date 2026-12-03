import { Head, Link } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { Plug, Copy, Check, ShieldCheck, KeyRound, Loader2, Trash2 } from "lucide-react";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api-client";
import type { AIProviders } from "@/types";

function ConnectClaude({ providers }: { providers: AIProviders | null }) {
  const [copied, setCopied] = useState(false);
  const url = providers?.mcp_url ?? `${window.location.origin}/mcp`;
  const copy = () => {
    navigator.clipboard.writeText(url).then(() => { setCopied(true); setTimeout(() => setCopied(false), 2000); }).catch(() => {});
  };
  return (
    <Card className="border-border">
      <CardContent className="space-y-5 p-6">
        <div className="flex items-start gap-3">
          <div className="flex h-10 w-10 items-center justify-center rounded-xl border border-gold/30 bg-gold/10"><Plug className="h-5 w-5 text-gold" /></div>
          <div>
            <h2 className="font-display text-lg font-semibold">Connect Claude to the portal</h2>
            <p className="text-sm text-muted-foreground">Use Claude (claude.ai, Claude Desktop or mobile) to read and analyse your portal data and make report files. It sees only what you can see and cannot create, edit or delete portal records.</p>
          </div>
        </div>
        {providers && !providers.mcp_enabled && (
          <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-700 dark:text-amber-300">
            The Claude connector is turned off. A System Admin can turn it on in Integrations → Claude connector (MCP).
          </div>
        )}
        <div>
          <div className="mb-1 text-xs font-semibold uppercase tracking-wider text-muted-foreground">Connector URL</div>
          <div className="flex items-center gap-2">
            <code className="flex-1 truncate rounded-lg border border-border bg-muted/40 px-3 py-2 font-mono text-sm">{url}</code>
            <Button variant="outline" size="sm" onClick={copy}>{copied ? <Check className="h-4 w-4 text-green-600" /> : <Copy className="h-4 w-4" />}</Button>
          </div>
        </div>
        <ol className="list-decimal space-y-2 pl-5 text-sm">
          <li>In claude.ai (or Claude Desktop), open <strong>Settings → Connectors</strong> and choose <strong>Add custom connector</strong>.</li>
          <li>Name it <strong>MyIPStrategy</strong> and paste the URL above. Leave the advanced settings empty.</li>
          <li>Click <strong>Connect</strong>. A portal page opens — sign in if asked, check it says <em>read-only</em>, and press <strong>Allow</strong>.</li>
          <li>In a chat, turn the connector on from the tools menu and ask, for example, “What deadlines do I have in the next two weeks?”.</li>
        </ol>
        <div className="flex items-start gap-2 rounded-lg border border-border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
          <ShieldCheck className="mt-0.5 h-4 w-4 shrink-0 text-gold" />
          <span>Your access follows your role: the same clients, cases and finance you see in the portal. Every question Claude asks the portal is recorded in the audit log. You can disconnect any time in <Link href="/settings" className="underline">Settings → Profile → Connected apps</Link>.</span>
        </div>
      </CardContent>
    </Card>
  );
}

function PersonalAIKey() {
  const [provider, setProvider] = useState<"groq" | "claude">("groq");
  const [model, setModel] = useState("openai/gpt-oss-120b");
  const [key, setKey] = useState("");
  const [saved, setSaved] = useState<{ enabled: boolean; provider: "groq" | "claude" | null; model: string | null } | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  useEffect(() => { api.getPersonalAI().then((v) => { setSaved(v); if (v.provider) setProvider(v.provider); if (v.model) setModel(v.model); }).catch(() => {}); }, []);
  const save = async () => {
    if (!key.trim() || !model.trim()) return;
    setBusy(true); setMessage(null);
    try { const v = await api.savePersonalAI({ provider, model: model.trim(), api_key: key.trim() }); setSaved(v); setKey(""); setMessage("Your personal AI key is saved securely and will be used only for your account."); }
    catch (e) { setMessage(e instanceof Error ? e.message : "Could not save the personal AI key."); }
    finally { setBusy(false); }
  };
  const remove = async () => {
    setBusy(true); setMessage(null);
    try { await api.clearPersonalAI(); setSaved({ enabled: false, provider: null, model: null }); setMessage("Personal AI key removed. The portal key pool will be used again."); }
    catch (e) { setMessage(e instanceof Error ? e.message : "Could not remove the personal AI key."); }
    finally { setBusy(false); }
  };
  return <Card className="border-border"><CardContent className="space-y-4 p-6">
    <div className="flex items-start gap-3"><div className="flex h-10 w-10 items-center justify-center rounded-xl border border-blue-500/30 bg-blue-500/10"><KeyRound className="h-5 w-5 text-blue-600" /></div><div><h2 className="font-display text-lg font-semibold">Use your own AI key</h2><p className="text-sm text-muted-foreground">Use your own Groq or Claude billing account and model. Your key is encrypted and is never shown again or used by another user.</p></div></div>
    {saved?.enabled && <div className="rounded-lg border border-emerald-500/40 bg-emerald-500/5 px-3 py-2 text-xs text-emerald-700 dark:text-emerald-400">Personal key active · {saved.provider} · {saved.model}<button className="ml-3 inline-flex items-center gap-1 underline" disabled={busy} onClick={remove}><Trash2 className="h-3 w-3" /> Remove</button></div>}
    <div className="grid gap-3 sm:grid-cols-3"><select value={provider} onChange={(e) => setProvider(e.target.value as "groq" | "claude")} className="h-9 rounded border border-border bg-background px-2 text-sm"><option value="groq">Groq</option><option value="claude">Claude / Anthropic</option></select><input value={model} onChange={(e) => setModel(e.target.value)} placeholder="Model ID, e.g. openai/gpt-oss-120b" className="h-9 rounded border border-border bg-background px-2 text-sm sm:col-span-2" /></div>
    <div className="flex gap-2"><input type="password" autoComplete="off" value={key} onChange={(e) => setKey(e.target.value)} placeholder={saved?.enabled ? "Enter a new key to replace the saved key" : "Paste your provider API key"} className="h-9 flex-1 rounded border border-border bg-background px-2 text-sm" /><Button onClick={save} disabled={busy || !key.trim() || !model.trim()}>{busy ? <Loader2 className="h-4 w-4 animate-spin" /> : "Save personal key"}</Button></div>
    {message && <p className="text-xs text-muted-foreground">{message}</p>}
    <p className="text-xs text-muted-foreground">For Groq, create a key at console.groq.com. For Claude, create one at console.anthropic.com. The key is used only for this portal assistant and remains read-only with respect to portal data.</p>
  </CardContent></Card>;
}

/**
 * The assistant itself is the floating chat (bottom right of every page, Ctrl+J). This page only explains how to
 * connect the Claude app to the portal; the chat's header links here.
 */
export default function AI() {
  const [providers, setProviders] = useState<AIProviders | null>(null);
  useEffect(() => { api.getAIProviders().then(setProviders).catch(() => {}); }, []);
  return (
    <AppLayout>
      <Head title="Connect Claude" />
      <PageHeader
        eyebrow="Knowledge"
        title="Connect Claude"
        description="Use Claude on claude.ai, desktop or mobile with your portal data. Read-only, limited to what you can see."
        actions={<Badge variant="outline" className="gap-1"><ShieldCheck className="h-3 w-3 text-gold" /> Read-only</Badge>}
      />
      <div className="space-y-4 px-4 py-6 md:px-8"><PersonalAIKey /><ConnectClaude providers={providers} /></div>
    </AppLayout>
  );
}
