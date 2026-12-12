import { Head } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { ArrowDown, ArrowUp, Loader2 } from "lucide-react";
import { toast } from "sonner";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent } from "@/components/ui/card";
import { api } from "@/lib/api-client";
import type { ClientHealthData } from "@/lib/api-client";
import { fmtDateTime } from "@/lib/date-utils";

const LABEL: Record<string, string> = { payment: "Payment", responsiveness: "Replies", satisfaction: "Satisfaction", engagement: "Portal use", volume: "Matters" };
const tone = (s: number) => (s >= 75 ? "text-emerald-600" : s >= 50 ? "text-amber-500" : "text-red-500");

/** Staff only: never shown to clients. Which clients may be drifting away and which are ready for more work. */
export default function ClientHealth() {
  const [data, setData] = useState<ClientHealthData | null>(null);
  const [filter, setFilter] = useState<"all" | "risk" | "growth">("all");

  useEffect(() => { api.getClientHealth().then(setData).catch((e: Error) => toast.error(e.message || "Could not load client health.")); }, []);

  const rows = (data?.data ?? []).filter((r) => filter === "all" || (filter === "risk" ? r.at_risk : r.growth_opportunity));

  return (
    <AppLayout>
      <Head title="Client Health" />
      <PageHeader eyebrow="Analytics" title="Client Health"
        description="Internal guide only. Combines payment behaviour, replies, satisfaction, portal use and matter volume. Clients never see this." />
      <div className="space-y-4 px-8 py-6">
        {!data ? <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" /> : (
          <>
            <div className="flex flex-wrap items-center gap-3">
              {([["all", `All (${data.summary.scored})`], ["risk", `At risk (${data.summary.at_risk})`], ["growth", `Ready for more work (${data.summary.growth})`]] as const).map(([k, l]) => (
                <button key={k} onClick={() => setFilter(k)}
                  className={`rounded-md border px-3 py-1.5 text-sm ${filter === k ? "border-gold bg-gold/10 text-gold" : "border-border text-muted-foreground"}`}>{l}</button>
              ))}
              <span className="text-xs text-muted-foreground">{data.computed_at ? `Updated ${fmtDateTime(data.computed_at)}` : "Not computed yet - it runs nightly."}</span>
            </div>
            {rows.length === 0 ? <p className="text-sm text-muted-foreground">No clients match.</p> : rows.map((r) => {
              const delta = r.previous_score === null ? null : r.score - r.previous_score;
              return (
                <Card key={r.client_id} className="border-border">
                  <CardContent className="flex flex-wrap items-start gap-6 p-4">
                    <div className="w-20 text-center">
                      <div className={`font-display text-3xl ${tone(r.score)}`}>{r.score}</div>
                      {delta !== null && delta !== 0 && (
                        <div className={`flex items-center justify-center text-xs ${delta > 0 ? "text-emerald-600" : "text-red-500"}`}>
                          {delta > 0 ? <ArrowUp className="h-3 w-3" /> : <ArrowDown className="h-3 w-3" />}{Math.abs(delta)}
                        </div>
                      )}
                    </div>
                    <div className="min-w-[220px] flex-1">
                      <div className="font-medium">{r.company_name || r.legal_name} <span className="font-mono text-xs text-muted-foreground">{r.client_code}</span></div>
                      <div className="mt-1 flex gap-2">
                        {r.at_risk ? <span className="rounded bg-red-500/10 px-2 py-0.5 text-xs text-red-500">At risk</span> : null}
                        {r.growth_opportunity ? <span className="rounded bg-emerald-500/10 px-2 py-0.5 text-xs text-emerald-600">Ready for more work</span> : null}
                      </div>
                      {r.reasons.length > 0 && <ul className="mt-2 list-disc pl-4 text-xs text-muted-foreground">{r.reasons.map((x) => <li key={x}>{x}</li>)}</ul>}
                    </div>
                    <div className="flex gap-4 text-xs">
                      {Object.entries(LABEL).map(([k, l]) => (
                        <div key={k} className="text-center">
                          <div className={r.components[k] == null ? "text-muted-foreground" : tone(r.components[k] as number)}>{r.components[k] == null ? "-" : Math.round(r.components[k] as number)}</div>
                          <div className="text-[10px] uppercase tracking-wider text-muted-foreground">{l}</div>
                        </div>
                      ))}
                    </div>
                  </CardContent>
                </Card>
              );
            })}
          </>
        )}
      </div>
    </AppLayout>
  );
}
