import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Award, ChevronDown, ChevronLeft, ChevronRight, Hourglass, Image as ImageIcon, Loader2, Sparkles } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { CountryBadge } from "@/components/country-badge"
import { SegmentTabs } from "@/components/modern/segment-tabs"
import { api, type IpAssetEntry, type IpAssetDetail } from "@/lib/api-client"

const PAGE = 8
const fmtDate = (d: string | null | undefined) => d ? new Date(d + "T00:00:00").toLocaleDateString("en-IN", { day: "numeric", month: "short", year: "numeric" }) : null
const years = (days: number) => (days / 365).toFixed(days >= 3650 ? 0 : 1)

/** Dashboard -> My IP Assets: a switch between the granted patents (showcase) and the pending ones (progress towards grant). */
export function IpAssetsTab() {
  const { data, isLoading, error } = useQuery({ queryKey: ["ip-assets"], queryFn: () => api.getIpAssets() })
  const [view, setView] = useState<"granted" | "progress">("granted")
  const [page, setPage] = useState(0)
  const [openId, setOpenId] = useState<number | null>(null)
  if (isLoading) return <div className="flex justify-center py-16"><Loader2 className="h-6 w-6 animate-spin text-gold" /></div>
  if (error || !data) return <p className="py-10 text-center text-sm text-destructive">{(error as Error | null)?.message ?? "Could not load your IP assets."}</p>

  const pages = Math.max(1, Math.ceil(data.granted.length / PAGE))
  const shown = data.granted.slice(page * PAGE, page * PAGE + PAGE)

  return (
    <div className="flex flex-col gap-4 fit:h-full fit:min-h-0 fit:gap-3">
      <div className="flex shrink-0 flex-wrap items-center justify-between gap-3">
        <SegmentTabs size="sm" value={view} onChange={setView} options={[
          { value: "granted", label: <span className="flex items-center gap-1.5"><Award className="h-4 w-4" />Granted patents</span>, badge: data.granted.length },
          { value: "progress", label: <span className="flex items-center gap-1.5"><Hourglass className="h-4 w-4" />On the way to grant</span>, badge: data.in_progress.length },
        ]} />
        {view === "granted" && pages > 1 && (
          <div className="flex items-center gap-1 text-xs text-muted-foreground">
            <Button size="icon" variant="ghost" className="h-7 w-7" disabled={page === 0} onClick={() => setPage(page - 1)} aria-label="Previous page"><ChevronLeft className="h-4 w-4" /></Button>
            {page + 1} / {pages}
            <Button size="icon" variant="ghost" className="h-7 w-7" disabled={page >= pages - 1} onClick={() => setPage(page + 1)} aria-label="Next page"><ChevronRight className="h-4 w-4" /></Button>
          </div>
        )}
      </div>

      {view === "granted" ? (
        <section className="fit:min-h-0 fit:flex-1 fit:overflow-y-auto fit:pr-1">
          {data.granted.length === 0
            ? <p className="rounded-xl border border-dashed border-border py-10 text-center text-sm text-muted-foreground">Your granted patents will appear here.</p>
            : <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">{shown.map((a) => <GrantedCard key={`${a.project_id}`} asset={a} onOpen={() => setOpenId(a.project_id)} />)}</div>}
        </section>
      ) : (
        <section className="fit:min-h-0 fit:flex-1 fit:overflow-y-auto fit:pr-1">
          {data.in_progress.length === 0
            ? <p className="rounded-xl border border-dashed border-border py-10 text-center text-sm text-muted-foreground">Nothing is pending grant right now.</p>
            : <div className="grid gap-3 lg:grid-cols-2">{data.in_progress.map((a) => <ProgressCard key={a.project_id} asset={a} onOpen={() => setOpenId(a.project_id)} />)}</div>}
        </section>
      )}

      {openId !== null && <AssetDialog projectId={openId} onClose={() => setOpenId(null)} />}
    </div>
  )
}

function Figure({ url, alt, className = "" }: { url: string | null; alt: string; className?: string }) {
  return url
    ? <img src={url} alt={alt} className={"bg-white object-contain " + className} loading="lazy" />
    : <div className={"flex items-center justify-center bg-muted/50 text-muted-foreground " + className}><ImageIcon className="h-8 w-8 opacity-40" /></div>
}

function GrantedCard({ asset, onOpen }: { asset: IpAssetEntry; onOpen: () => void }) {
  return (
    <button onClick={onOpen} className="group flex flex-col overflow-hidden rounded-xl border border-border bg-card text-left shadow-sm transition hover:-translate-y-0.5 hover:border-gold/50 hover:shadow-md">
      <Figure url={asset.figure_url} alt={asset.title ?? "Patent figure"} className="h-40 w-full border-b border-border p-2 fit:h-36" />
      <div className="flex flex-1 flex-col gap-2 p-3">
        <CountryBadge office={asset.office} className="self-start" />
        <p className="line-clamp-2 text-sm font-semibold leading-snug group-hover:text-gold">{asset.title ?? "Untitled invention"}</p>
        <div className="mt-auto font-mono text-[11px] text-muted-foreground">
          {asset.grant_number && <div>Patent no. {asset.grant_number}</div>}
          {asset.grant_date && <div>Granted {fmtDate(asset.grant_date)}</div>}
        </div>
      </div>
    </button>
  )
}

function Bar({ percent, tone }: { percent: number; tone: string }) {
  return <div className="h-2 overflow-hidden rounded-full bg-muted"><div className={"h-full rounded-full " + tone} style={{ width: `${Math.max(3, Math.min(100, percent))}%` }} /></div>
}

function ProgressCard({ asset, onOpen }: { asset: IpAssetEntry; onOpen: () => void }) {
  const p = asset.progress
  if (!p) return null
  return (
    <button onClick={onOpen} className="rounded-xl border border-border bg-card p-4 text-left shadow-sm transition hover:border-gold/50 hover:shadow-md">
      <div className="flex items-start justify-between gap-3">
        <p className="line-clamp-2 text-sm font-semibold leading-snug">{asset.title ?? "Untitled invention"}</p>
        <CountryBadge office={asset.office} compact />
      </div>
      <p className="mt-1 text-xs text-muted-foreground">Now: <span className="font-medium text-foreground">{p.milestone_label}</span>{p.next_label ? <> · Next: {p.next_label}</> : null}</p>
      <div className="mt-3 space-y-2.5">
        <div>
          <div className="mb-1 flex justify-between text-[11px]"><span className="text-muted-foreground">Progress towards grant</span><span className="font-mono font-semibold">{p.percent}%</span></div>
          <Bar percent={p.percent} tone="bg-gradient-to-r from-amber-400 to-amber-600" />
        </div>
        {p.elapsed_days !== null && p.typical_days && p.timeline_percent !== null && (
          <div>
            <div className="mb-1 flex justify-between text-[11px]"><span className="text-muted-foreground">Time since filing</span><span className="font-mono">{years(p.elapsed_days)} of ~{years(p.typical_days)} yrs (typical, estimate)</span></div>
            <Bar percent={p.timeline_percent} tone="bg-gradient-to-r from-sky-400 to-sky-600" />
          </div>
        )}
      </div>
    </button>
  )
}

function Section({ title, text }: { title: string; text: string | null }) {
  if (!text) return null
  return <section><h3 className="mb-1 text-xs font-semibold uppercase tracking-wide text-gold">{title}</h3><p className="whitespace-pre-line text-sm leading-relaxed">{text}</p></section>
}

/** The value page of one patent: figure, abstract, where it is used, advantages, what makes it unique. */
function AssetDialog({ projectId, onClose }: { projectId: number; onClose: () => void }) {
  const { data, isLoading, error } = useQuery<IpAssetDetail>({ queryKey: ["ip-asset", projectId], queryFn: () => api.getIpAsset(projectId) })
  const s = data?.showcase
  const [shot, setShot] = useState<string | null>(null)
  const images = [s?.figure_url, ...(s?.figures ?? []).map((f) => f.url)].filter((u): u is string => !!u)
  const current = shot && images.includes(shot) ? shot : images[0]
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[90vh] max-w-4xl overflow-y-auto">
        <DialogHeader><DialogTitle className="pr-6 font-display text-xl leading-snug">{data?.title ?? "Patent"}</DialogTitle></DialogHeader>
        {isLoading && <div className="flex justify-center py-12"><Loader2 className="h-6 w-6 animate-spin text-gold" /></div>}
        {error && <p className="py-6 text-center text-sm text-destructive">{(error as Error).message}</p>}
        {data && (
          <div className="space-y-5">
            <div className="flex flex-wrap items-center gap-2">
              {data.offices.map((o) => (
                <span key={o.project_id} className="flex items-center gap-1.5">
                  <CountryBadge office={o.office} />
                  <span className="text-[11px] text-muted-foreground">{o.status === "Granted" ? [o.grant_number && `No. ${o.grant_number}`, fmtDate(o.grant_date)].filter(Boolean).join(" · ") || "Granted" : "In progress"}</span>
                </span>
              ))}
              {data.technology_field && <span className="rounded-full bg-muted px-2 py-0.5 text-[11px]">{data.technology_field}</span>}
            </div>
            {current && (
              <div className="space-y-2">
                <div className="rounded-xl border border-border bg-white p-3"><img src={current} alt={data.title ?? "Patent figure"} className="mx-auto max-h-[340px] object-contain" /></div>
                {images.length > 1 && (
                  <div className="flex flex-wrap gap-2">
                    {images.map((u) => (
                      <button key={u} type="button" onClick={() => setShot(u)} aria-label="Show this image" className={"h-14 w-20 overflow-hidden rounded-md border bg-white " + (u === current ? "border-gold ring-1 ring-gold" : "border-border opacity-80 hover:opacity-100")}>
                        <img src={u} alt="" className="h-full w-full object-contain" loading="lazy" />
                      </button>
                    ))}
                  </div>
                )}
              </div>
            )}
            {s ? (
              <div className="grid gap-5 md:grid-cols-2">
                <div className="space-y-5 md:col-span-2"><Section title="Abstract" text={s.abstract} /></div>
                <Section title="Where it is used" text={s.applications} />
                <Section title="Advantages" text={s.advantages} />
                <div className="md:col-span-2"><Section title="What makes it unique" text={s.uniqueness} /></div>
                {s.claims && (
                  <details className="group rounded-lg border border-border md:col-span-2">
                    <summary className="flex cursor-pointer list-none items-center justify-between px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gold">Claims <ChevronDown className="h-4 w-4 transition group-open:rotate-180" /></summary>
                    <p className="whitespace-pre-line border-t border-border px-3 py-3 text-sm leading-relaxed">{s.claims}</p>
                  </details>
                )}
              </div>
            ) : (
              <p className="flex items-center gap-2 rounded-lg border border-dashed border-border p-4 text-sm text-muted-foreground"><Sparkles className="h-4 w-4 text-gold" /> A detailed write-up of this patent is being prepared by your IP team.</p>
            )}
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}
