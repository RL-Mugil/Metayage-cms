import { Head } from "@inertiajs/react";
import { useEffect, useMemo, useState } from "react";
import { Loader2 } from "lucide-react";
import { toast } from "sonner";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent } from "@/components/ui/card";
import { api } from "@/lib/api-client";
import type { TurnaroundData } from "@/lib/api-client";
import { fmtDateTime } from "@/lib/date-utils";

const num = (v: string | number) => Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 });

export default function Turnaround() {
  const [data, setData] = useState<TurnaroundData | null>(null);
  const [office, setOffice] = useState("all");

  useEffect(() => {
    api.getTurnaround().then(setData).catch(() => toast.error("Could not load turnaround benchmarks."));
  }, []);

  const offices = useMemo(() => Array.from(new Set((data?.data ?? []).map((r) => r.office))).sort(), [data]);
  const rows = (data?.data ?? []).filter((r) => office === "all" || r.office === office);

  return (
    <AppLayout>
      <Head title="Office Turnaround" />
      <PageHeader eyebrow="Analytics" title="Office Turnaround"
        description={`How long each office really takes at each stage, from your own history (last ${data?.window_months ?? 24} months).`} />
      <div className="space-y-4 px-8 py-6">
        {!data ? <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" /> : (
          <>
            <Card className="border-border">
              <CardContent className="flex flex-wrap items-center gap-6 p-4 text-sm">
                <div>
                  <div className="text-xs uppercase tracking-wider text-muted-foreground">Usable stage dates</div>
                  <div className="font-display text-xl">{num(data.quality.usable_pct)}%</div>
                  <div className="text-xs text-muted-foreground">{data.quality.usable_stages} of {data.quality.completed_stages} completed stages have real start and end dates</div>
                </div>
                <div className="text-xs text-muted-foreground">
                  Only combinations with at least {data.min_samples} completed stages are shown.
                  Dates filled in automatically are left out. {data.computed_at ? `Updated ${fmtDateTime(data.computed_at)}.` : "Not computed yet - it runs nightly."}
                </div>
                <select value={office} onChange={(e) => setOffice(e.target.value)}
                  className="ml-auto h-9 rounded-md border border-border bg-background px-3 text-sm">
                  <option value="all">All offices</option>
                  {offices.map((o) => <option key={o} value={o}>{o}</option>)}
                </select>
              </CardContent>
            </Card>

            {rows.length === 0 ? <p className="text-sm text-muted-foreground">Not enough dated stages yet.</p> : (
              <div className="overflow-x-auto rounded-lg border border-border">
                <table className="w-full text-sm">
                  <thead className="bg-muted/40 text-left text-xs uppercase tracking-wider text-muted-foreground">
                    <tr>
                      <th className="px-3 py-2">Office</th><th className="px-3 py-2">Service</th><th className="px-3 py-2">Stage</th>
                      <th className="px-3 py-2 text-right">Cases</th><th className="px-3 py-2 text-right">Typical (median)</th>
                      <th className="px-3 py-2 text-right">Usual range</th><th className="px-3 py-2 text-right">Slow (90%)</th>
                      <th className="px-3 py-2 text-right">Planned</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {rows.map((r) => {
                      const slower = r.planned_days !== null && Number(r.median_days) > Number(r.planned_days);
                      return (
                        <tr key={`${r.office}|${r.service_code}|${r.stage}`}>
                          <td className="px-3 py-2 font-mono">{r.office}</td>
                          <td className="px-3 py-2 font-mono">{r.service_code || "-"}</td>
                          <td className="px-3 py-2">{r.stage}</td>
                          <td className="px-3 py-2 text-right">{r.samples}</td>
                          <td className="px-3 py-2 text-right font-medium">{num(r.median_days)} d</td>
                          <td className="px-3 py-2 text-right text-muted-foreground">{num(r.p25_days)} - {num(r.p75_days)} d</td>
                          <td className="px-3 py-2 text-right text-muted-foreground">{num(r.p90_days)} d</td>
                          <td className={`px-3 py-2 text-right ${slower ? "text-amber-500" : "text-muted-foreground"}`}>{r.planned_days === null ? "-" : `${num(r.planned_days)} d`}</td>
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
