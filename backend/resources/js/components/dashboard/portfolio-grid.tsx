import { useEffect, useMemo, useState } from "react"
import { Link, router } from "@inertiajs/react"
import { motion } from "framer-motion"
import { ArrowUpRight, GitBranch, Loader2, MapPin, PieChart } from "lucide-react"
import { GlassCard, staggerParent } from "@/components/modern/glass-card"
import { Ring3D, type RingDatum } from "@/components/modern/ring-3d"
import { HBar3D } from "@/components/modern/bar-3d"
import { GlossaryText } from "@/components/glossary-text"
import { officeLabel } from "@/components/portfolio-charts"
import { api } from "@/lib/api-client"

/**
 * The three IP Portfolio datasets from `/patent-portfolio/stats`, derived from the same
 * case-level dedup the /patent-portfolio page uses. Shared by the staff and client dashboards.
 */
export function derivePortfolio(portfolio: any) {
  const sum = (key: string) => Object.values((portfolio?.[key] ?? {}) as Record<string, number>).reduce((s: number, v) => s + Number(v), 0)
  const data = portfolio ? [
    { code: "granted", name: "Granted", value: sum("granted_by_office"), color: "#22c55e" },
    { code: "active", name: "Active / Pending", value: sum("active_by_office"), color: "#f59e0b" },
    { code: "refused", name: "Refused / Abandoned", value: sum("refused_by_office"), color: "#ef4444" },
    { code: "closed", name: "Closed / Completed", value: sum("closed_by_office"), color: "#6b7280" },
  ].filter((d) => d.value > 0) : []
  const statusMix = { data, total: data.reduce((s, d) => s + d.value, 0) }

  const granted: Record<string, number> = portfolio?.granted_by_office ?? {}
  const active: Record<string, number> = portfolio?.active_by_office ?? {}
  const officeRows = [...new Set([...Object.keys(granted), ...Object.keys(active)])]
    .map((code) => ({ code, name: officeLabel(code), granted: Number(granted[code] ?? 0), pending: Number(active[code] ?? 0) }))
    .map((r) => ({ ...r, total: r.granted + r.pending }))
    .sort((a, b) => b.total - a.total)
  const offices = { rows: officeRows, max: officeRows.reduce((m, r) => Math.max(m, r.total), 0) }

  const stageRows = ((portfolio?.pending_by_stage as any[]) ?? []).map((s: any) => ({ name: s.stage_name, count: Number(s.count) }))
  const stages = { rows: stageRows, max: stageRows.reduce((m, r) => Math.max(m, r.count), 0) }
  return { statusMix, offices, stages }
}

/** Dashboard → IP Portfolio for a client login: the server scopes the stats to their own client. */
export function PortfolioTab() {
  const [stats, setStats] = useState<any>(null)
  const [error, setError] = useState("")
  useEffect(() => { api.getPatentPortfolioStats().then(setStats).catch((e: Error) => setError(e.message)) }, [])
  const derived = useMemo(() => derivePortfolio(stats), [stats])
  if (error) return <p className="py-10 text-center text-sm text-destructive">{error}</p>
  if (!stats) return <div className="flex justify-center py-16"><Loader2 className="h-6 w-6 animate-spin text-gold" /></div>
  return <PortfolioGrid statusMix={derived.statusMix} offices={derived.offices} stages={derived.stages} />
}

/** Dashboard → IP Portfolio: case mix ring, offices (granted vs pending), pipeline by stage. */
export function PortfolioGrid({ statusMix, offices, stages }: {
  statusMix: { data: RingDatum[]; total: number }
  offices: { rows: { code: string; name: string; granted: number; pending: number; total: number }[]; max: number }
  stages: { rows: { name: string; count: number }[]; max: number }
}) {
  if (statusMix.total === 0) return <p className="py-12 text-center text-sm text-muted-foreground">No patent portfolio data for your scope yet.</p>
  const open = () => router.visit("/patent-portfolio")

  return (
    <motion.div variants={staggerParent} initial="hidden" animate="show" className="grid gap-3 lg:grid-cols-3 fit:h-full">
      <GlassCard title="Case status mix" icon={<PieChart className="h-4 w-4 text-gold" />} subtitle={`${statusMix.total} unique patent cases`}
        actions={<Link href="/patent-portfolio" className="flex items-center gap-1 text-[11px] font-medium text-gold hover:underline">Full portfolio <ArrowUpRight className="h-3 w-3" /></Link>}>
        <div className="flex h-full items-center justify-center px-4 pb-4">
          <Ring3D data={statusMix.data} total={statusMix.total} label="cases" size={200} thickness={26} onSelect={open} />
        </div>
      </GlassCard>

      <GlassCard title="Where the patents are" icon={<MapPin className="h-4 w-4 text-gold" />} subtitle="Granted and pending by office" scroll bodyClassName="px-3 pb-3">
        <div className="space-y-2">
          {offices.rows.map((r) => (
            <button key={r.code} onClick={open} className="block w-full rounded-lg px-2 py-1 text-left hover:bg-muted/50">
              <div className="flex items-center justify-between text-[11px]">
                <span className="font-medium">{r.name}</span>
                <span className="font-mono text-muted-foreground">{r.granted} granted · {r.pending} pending</span>
              </div>
              <div className="mt-1 flex h-2.5 overflow-hidden rounded-full bg-muted/70" style={{ width: `${Math.max(8, (r.total / (offices.max || 1)) * 100)}%`, boxShadow: "inset 0 1px 2px rgb(15 23 42 / 0.12)" }}>
                <div style={{ flex: r.granted, background: "linear-gradient(180deg,#4ade80,#16a34a)" }} />
                <div style={{ flex: r.pending, background: "linear-gradient(180deg,#fcd34d,#d97706)" }} />
              </div>
            </button>
          ))}
          <div className="flex gap-3 pt-1 text-[10px] text-muted-foreground">
            <span className="flex items-center gap-1"><span className="h-2 w-2 rounded-full bg-green-500" />Granted</span>
            <span className="flex items-center gap-1"><span className="h-2 w-2 rounded-full bg-amber-500" />Pending</span>
          </div>
        </div>
      </GlassCard>

      <GlassCard title="Prosecution pipeline" icon={<GitBranch className="h-4 w-4 text-gold" />} subtitle="Pending patents by current stage" scroll bodyClassName="px-2 pb-3">
        {stages.rows.length === 0 ? <p className="py-8 text-center text-xs text-muted-foreground">No pending patents.</p> : (
          <div className="space-y-0.5">
            {stages.rows.map((s) => <HBar3D key={s.name} label={s.name} value={s.count} max={stages.max} onClick={open} right={<GlossaryText text={String(s.count)} />} />)}
          </div>
        )}
      </GlassCard>
    </motion.div>
  )
}
