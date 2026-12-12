import { Head } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { Loader2 } from "lucide-react";
import { toast } from "sonner";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent } from "@/components/ui/card";
import { api } from "@/lib/api-client";
import type { CollectionsForecastData } from "@/lib/api-client";
import { fmtDateTime } from "@/lib/date-utils";

const inr = (v: number | string) => `₹${Math.round(Number(v)).toLocaleString("en-IN")}`;
const day = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "2-digit" });
const BASIS: Record<string, string> = { client: "This client's history", service: "This service's history", firm: "Firm-wide history", promise: "Promised date" };
const CONF: Record<string, string> = { high: "text-emerald-600", medium: "text-amber-500", low: "text-muted-foreground" };

function Stat({ label, value, sub, tone }: { label: string; value: string; sub?: string; tone?: string }) {
  return (
    <Card className="border-border"><CardContent className="p-4">
      <div className="text-xs uppercase tracking-wider text-muted-foreground">{label}</div>
      <div className={`mt-1 font-display text-2xl ${tone ?? ""}`}>{value}</div>
      {sub && <div className="text-xs text-muted-foreground">{sub}</div>}
    </CardContent></Card>
  );
}

/** Finance: which open invoices to chase first, and when the money is expected, from each client's own payment history. */
export default function CollectionsForecast() {
  const [data, setData] = useState<CollectionsForecastData | null>(null);

  useEffect(() => { api.getCollectionsForecast().then(setData).catch((e: Error) => toast.error(e.message || "Could not load the forecast.")); }, []);

  return (
    <AppLayout>
      <Head title="Collections Forecast" />
      <PageHeader eyebrow="Finance" title="Collections Forecast"
        description="When each open invoice is likely to be paid, from how long that client has really taken before. Ordered by who to chase first." />
      <div className="space-y-4 px-8 py-6">
        {!data ? <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" /> : (
          <>
            <div className="grid gap-3 md:grid-cols-4">
              <Stat label="Expected in 30 days" value={inr(data.inflow["30"] ?? 0)} />
              <Stat label="Expected in 60 days" value={inr(data.inflow["60"] ?? 0)} />
              <Stat label="Expected in 90 days" value={inr(data.inflow["90"] ?? 0)} sub={`of ${inr(data.totals.open_amount)} open`} />
              <Stat label="Overdue now" value={inr(data.totals.overdue_amount)} tone="text-red-500"
                sub={`${data.totals.broken_promises} broken promise(s) · ${inr(data.totals.likely_late_amount)} likely late`} />
            </div>
            <p className="text-xs text-muted-foreground">
              {data.computed_at ? `Updated ${fmtDateTime(data.computed_at)}. ` : "Not computed yet - it runs nightly. "}
              Predictions use plain medians of real past receipts (estimated payment dates are ignored). Confidence is low when a client has fewer than 3 paid invoices.
            </p>
            {data.items.length === 0 ? <p className="text-sm text-muted-foreground">No open invoices.</p> : (
              <div className="overflow-x-auto rounded-lg border border-border">
                <table className="w-full min-w-[1000px] text-sm">
                  <thead className="bg-muted/40 text-left text-xs uppercase tracking-wider text-muted-foreground">
                    <tr><th className="px-3 py-2">Client</th><th className="px-3 py-2">Invoice</th><th className="px-3 py-2 text-right">Amount</th><th className="px-3 py-2">Due</th>
                      <th className="px-3 py-2">Expected</th><th className="px-3 py-2">Slow end</th><th className="px-3 py-2 text-right">Chance late</th><th className="px-3 py-2">Based on</th></tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {data.items.map((r) => {
                      const overdue = r.due_on < new Date().toISOString().slice(0, 10);
                      return (
                        <tr key={r.invoice_id}>
                          <td className="px-3 py-2">{r.company_name || r.legal_name}<div className="font-mono text-[11px] text-muted-foreground">{r.client_code}</div></td>
                          <td className="px-3 py-2 font-mono text-xs">{r.invoice_uin ?? `#${r.invoice_id}`}{r.promise_broken ? <span className="ml-2 rounded bg-red-500/10 px-1.5 py-0.5 text-[10px] text-red-500">promise broken</span> : null}</td>
                          <td className="px-3 py-2 text-right font-mono">{inr(r.amount_inr)}</td>
                          <td className={`px-3 py-2 ${overdue ? "text-red-500" : ""}`}>{day(r.due_on)}</td>
                          <td className="px-3 py-2">{day(r.predicted_date)}</td>
                          <td className="px-3 py-2 text-muted-foreground">{day(r.slow_date)}</td>
                          <td className="px-3 py-2 text-right">{Math.round(Number(r.probability_late) * 100)}%</td>
                          <td className="px-3 py-2 text-xs"><span className={CONF[r.confidence]}>{r.confidence}</span> · {BASIS[r.basis] ?? r.basis}{r.sample_size ? ` (${r.sample_size})` : ""}</td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
          </>
        )}
      </div>
    </AppLayout>
  );
}
