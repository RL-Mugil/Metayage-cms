import { Head } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { Loader2 } from "lucide-react";
import { toast } from "sonner";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent } from "@/components/ui/card";
import { api } from "@/lib/api-client";
import type { CapacityData } from "@/lib/api-client";
import { fmtDateTime } from "@/lib/date-utils";

const cell = (u: number, over: number) =>
  u > over * 1.25 ? "bg-red-500/30 text-red-600" : u > over ? "bg-red-500/15 text-red-500" : u >= 80 ? "bg-amber-500/15 text-amber-500" : u > 0 ? "bg-emerald-500/10 text-emerald-600" : "text-muted-foreground";
const wk = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { day: "2-digit", month: "short" });

/** Forecast workload against available hours, per person, for the coming weeks. */
export default function Capacity() {
  const [data, setData] = useState<CapacityData | null>(null);

  useEffect(() => { api.getCapacity().then(setData).catch((e: Error) => toast.error(e.message || "Could not load the forecast.")); }, []);

  return (
    <AppLayout>
      <Head title="Team Capacity" />
      <PageHeader eyebrow="Analytics" title="Team Capacity"
        description="Open tasks, deadlines and renewals against each person's available hours (after leave and holidays), week by week." />
      <div className="space-y-4 px-8 py-6">
        {!data ? <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" /> : (
          <>
            <Card className="border-border"><CardContent className="flex flex-wrap items-center gap-8 p-4 text-sm">
              <div><div className="text-xs uppercase tracking-wider text-muted-foreground">Next 4 weeks</div>
                <div className={`font-display text-2xl ${data.team.utilization > 110 ? "text-red-500" : ""}`}>{data.team.utilization}% booked</div>
                <div className="text-xs text-muted-foreground">{data.team.demand_hours} h of work for {data.team.capacity_hours} h available</div></div>
              {data.team.people_short > 0 && <div className="rounded-md bg-red-500/10 px-3 py-2 text-red-500">The team looks about {data.team.people_short} {data.team.people_short === 1 ? "person" : "people"} short. Consider hiring or outside help.</div>}
              <div className="ml-auto text-xs text-muted-foreground">{data.computed_at ? `Updated ${fmtDateTime(data.computed_at)}` : "Not computed yet - it runs nightly."}</div>
            </CardContent></Card>

            {data.people.length === 0 ? <p className="text-sm text-muted-foreground">No forecast yet.</p> : (
              <div className="overflow-x-auto rounded-lg border border-border">
                <table className="w-full text-sm">
                  <thead className="bg-muted/40 text-xs uppercase tracking-wider text-muted-foreground">
                    <tr><th className="px-3 py-2 text-left">Person</th>{data.weeks.map((w) => <th key={w} className="px-2 py-2 text-center">{wk(w)}</th>)}</tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {data.people.map((p) => (
                      <tr key={p.user_id}>
                        <td className="px-3 py-2">{p.name}{p.overloaded && <span className="ml-2 rounded bg-red-500/10 px-1.5 py-0.5 text-[10px] text-red-500">overloaded</span>}
                          <div className="text-[11px] text-muted-foreground">{p.role}</div></td>
                        {p.weeks.map((w) => (
                          <td key={w.week_start} className={`px-2 py-2 text-center ${cell(w.utilization, data.overload_over)}`}
                            title={`${w.demand_hours} h of work (${w.task_hours} tasks, ${w.deadline_hours} deadlines) for ${w.capacity_hours} h available${w.leave_days ? `, ${w.leave_days} leave day(s)` : ""}`}>
                            {w.capacity_hours === 0 && w.demand_hours === 0 ? "off" : `${w.utilization}%`}
                          </td>
                        ))}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            <p className="text-xs text-muted-foreground">Overloaded means over {data.overload_over}% in at least 2 of the next 4 weeks. Hover a cell for the hours behind it.</p>
          </>
        )}
      </div>
    </AppLayout>
  );
}
