import { Head } from "@inertiajs/react";
import { useCallback, useEffect, useState } from "react";
import { Check, Loader2, Pencil, X } from "lucide-react";
import { toast } from "sonner";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import { api } from "@/lib/api-client";
import type { ClientTipRow } from "@/lib/api-client";

const TABS = [
  { key: "draft", label: "To review" },
  { key: "sent", label: "Sent" },
  { key: "dismissed", label: "Dismissed" },
];

const clientName = (t: ClientTipRow) => t.client?.company_name || t.client?.legal_name || `Client #${t.client_id}`;

export default function ClientTips() {
  const [status, setStatus] = useState("draft");
  const [rows, setRows] = useState<ClientTipRow[]>([]);
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [loading, setLoading] = useState(true);
  const [editing, setEditing] = useState<ClientTipRow | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.getClientTips(status);
      setRows(res.data);
      setCounts(res.counts ?? {});
    } catch {
      toast.error("Could not load client messages.");
    } finally {
      setLoading(false);
    }
  }, [status]);

  useEffect(() => { load(); }, [load]);

  const act = async (id: number, fn: () => Promise<unknown>, ok: string) => {
    setBusy(id);
    try { await fn(); toast.success(ok); await load(); }
    catch (e) { toast.error((e as Error).message); }
    finally { setBusy(null); }
  };

  return (
    <AppLayout>
      <Head title="Client Messages" />
      <PageHeader eyebrow="Operations" title="Client Messages"
        description="Reminders drafted from the docket (renewals, national phase, priority, hearings). Nothing reaches a client until you approve it." />
      <div className="space-y-4 px-8 py-6">
        <div className="flex gap-2">
          {TABS.map((t) => (
            <button key={t.key} onClick={() => setStatus(t.key)}
              className={`rounded-md border px-3 py-1.5 text-sm ${status === t.key ? "border-gold bg-gold/10 text-gold" : "border-border text-muted-foreground"}`}>
              {t.label}{counts[t.key] ? ` (${counts[t.key]})` : ""}
            </button>
          ))}
        </div>

        {loading ? <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" /> : rows.length === 0 ? (
          <p className="text-sm text-muted-foreground">Nothing here.</p>
        ) : rows.map((t) => (
          <Card key={t.id} className="border-border">
            <CardContent className="space-y-3 p-4">
              <div className="flex items-start justify-between gap-4">
                <div>
                  <div className="text-xs uppercase tracking-wider text-muted-foreground">{clientName(t)}</div>
                  {editing?.id === t.id ? (
                    <input value={editing.title} onChange={(e) => setEditing({ ...editing, title: e.target.value })}
                      className="mt-1 h-9 w-full rounded-md border border-border bg-background px-3 text-sm" />
                  ) : <div className="font-display text-lg">{t.title}</div>}
                </div>
                {status === "draft" && (
                  <div className="flex shrink-0 gap-2">
                    {editing?.id === t.id ? (
                      <Button size="sm" disabled={busy === t.id}
                        onClick={() => act(t.id, () => api.updateClientTip(t.id, { title: editing.title, body: editing.body }).then(() => setEditing(null)), "Saved")}>Save</Button>
                    ) : (
                      <Button size="sm" variant="outline" onClick={() => setEditing(t)}><Pencil className="mr-1 h-3.5 w-3.5" />Edit</Button>
                    )}
                    <Button size="sm" disabled={busy === t.id || editing?.id === t.id} onClick={() => act(t.id, () => api.approveClientTip(t.id), "Sent to the client")}>
                      <Check className="mr-1 h-3.5 w-3.5" />Approve and send
                    </Button>
                    <Button size="sm" variant="ghost" disabled={busy === t.id} onClick={() => act(t.id, () => api.dismissClientTip(t.id), "Dismissed")}>
                      <X className="mr-1 h-3.5 w-3.5" />Dismiss
                    </Button>
                  </div>
                )}
              </div>
              {editing?.id === t.id ? (
                <textarea value={editing.body} rows={8} onChange={(e) => setEditing({ ...editing, body: e.target.value })}
                  className="w-full rounded-md border border-border bg-background p-3 text-sm" />
              ) : <pre className="whitespace-pre-wrap font-sans text-sm text-muted-foreground">{t.body}</pre>}
            </CardContent>
          </Card>
        ))}
      </div>
    </AppLayout>
  );
}
