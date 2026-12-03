import { useEffect, useRef, useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { Eye, EyeOff, ImagePlus, Loader2, Save, Sparkles } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { api, type IpAssetDetail } from "@/lib/api-client"

type Fields = { abstract: string; applications: string; advantages: string; uniqueness: string }
const EMPTY: Fields = { abstract: "", applications: "", advantages: "", uniqueness: "" }
const FIELDS: { key: keyof Fields; label: string; hint: string; rows: number }[] = [
  { key: "abstract", label: "Abstract", hint: "What the invention is, in plain language.", rows: 5 },
  { key: "applications", label: "Where it is used", hint: "Industries and products that use it, e.g. the launch it supports.", rows: 4 },
  { key: "advantages", label: "Advantages", hint: "Technical benefits over what existed before.", rows: 4 },
  { key: "uniqueness", label: "What makes it unique", hint: "The main USP the claims protect.", rows: 4 },
]

/** Staff: the figure and write-up the client sees under My IP Assets. Nothing shows to the client until published. */
export function ShowcaseEditor({ projectId }: { projectId: number }) {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery<IpAssetDetail>({ queryKey: ["ip-asset-edit", projectId], queryFn: () => api.getIpAsset(projectId) })
  const [form, setForm] = useState<Fields>(EMPTY)
  const [busy, setBusy] = useState(false)
  const fileRef = useRef<HTMLInputElement>(null)
  const [source, setSource] = useState("")
  const [drafting, setDrafting] = useState(false)

  useEffect(() => {
    const s = data?.showcase
    setForm(s ? { abstract: s.abstract ?? "", applications: s.applications ?? "", advantages: s.advantages ?? "", uniqueness: s.uniqueness ?? "" } : EMPTY)
  }, [data])

  const refresh = (next: IpAssetDetail) => { qc.setQueryData(["ip-asset-edit", projectId], next); void qc.invalidateQueries({ queryKey: ["ip-assets"] }); void qc.invalidateQueries({ queryKey: ["ip-asset", projectId] }) }
  const run = async (fn: () => Promise<IpAssetDetail>, ok: string) => {
    setBusy(true)
    try { refresh(await fn()); toast.success(ok) } catch (e) { toast.error((e as Error).message) } finally { setBusy(false) }
  }

  const draftWithAi = async () => {
    setDrafting(true)
    try {
      const { draft } = await api.draftIpAssetWithAi(projectId, source)
      setForm({ abstract: draft.abstract ?? "", applications: draft.applications ?? "", advantages: draft.advantages ?? "", uniqueness: draft.uniqueness ?? "" })
      toast.success("Draft added below. Read and edit it, then save.")
    } catch (e) { toast.error((e as Error).message) } finally { setDrafting(false) }
  }

  if (isLoading || !data) return <div className="flex justify-center py-12"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div>
  const published = !!data.showcase?.published
  const figure = data.showcase?.figure_url
  const isGranted = data.offices.some((o) => o.project_id === projectId && o.status === "Granted")

  return (
    <section className="space-y-5">
      <div>
        <h2 className="text-base font-semibold">Client showcase</h2>
        <p className="mt-1 text-sm text-muted-foreground">Shared by every country of this invention. Clients see it in My IP Assets once it is published.</p>
      </div>

      <div className="flex flex-wrap items-center gap-4 rounded-xl border border-border p-4">
        <div className="flex h-28 w-40 items-center justify-center overflow-hidden rounded-lg border border-border bg-white">
          {figure ? <img src={figure} alt="Main figure" className="h-full w-full object-contain" /> : <ImagePlus className="h-8 w-8 text-muted-foreground opacity-40" />}
        </div>
        <div className="space-y-2">
          <p className="text-sm font-medium">Main figure</p>
          <p className="text-xs text-muted-foreground">PNG, JPG or WebP, up to 8 MB. Use the figure that best shows the invention.</p>
          <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => { const f = e.target.files?.[0]; e.target.value = ""; if (f) void run(() => api.uploadIpAssetFigure(projectId, f), "Figure uploaded") }} />
          <Button size="sm" variant="outline" disabled={busy} onClick={() => fileRef.current?.click()}><ImagePlus className="mr-2 h-4 w-4" />{figure ? "Replace figure" : "Upload figure"}</Button>
        </div>
      </div>

      {isGranted && (
        <div className="space-y-2 rounded-xl border border-dashed border-gold/50 p-4">
          <p className="flex items-center gap-2 text-sm font-medium"><Sparkles className="h-4 w-4 text-gold" />Draft with AI</p>
          <p className="text-xs text-muted-foreground">Paste the granted patent text (abstract, description or claims). The AI writes a first draft into the boxes below. Nothing is saved or shown to the client until you review it and save. Only for granted patents.</p>
          <textarea value={source} onChange={(e) => setSource(e.target.value)} rows={5} placeholder="Paste the patent text here (at least 200 characters)" className="w-full rounded-md border border-border bg-background p-2 text-sm outline-none focus:border-gold" />
          <Button size="sm" variant="outline" disabled={drafting || source.trim().length < 200} onClick={() => void draftWithAi()}>{drafting ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Sparkles className="mr-2 h-4 w-4" />}{drafting ? "Drafting..." : "Draft with AI"}</Button>
        </div>
      )}

      {FIELDS.map((f) => (
        <label key={f.key} className="block space-y-1">
          <span className="text-sm font-medium">{f.label}</span>
          <span className="block text-xs text-muted-foreground">{f.hint}</span>
          <textarea value={form[f.key]} rows={f.rows} maxLength={f.key === "abstract" ? 5000 : 3000} onChange={(e) => setForm({ ...form, [f.key]: e.target.value })}
            className="w-full rounded-md border border-border bg-background p-2 text-sm outline-none focus:border-gold" />
        </label>
      ))}

      <div className="flex flex-wrap items-center gap-2">
        <Button disabled={busy} onClick={() => void run(() => api.updateIpAsset(projectId, form), "Saved")}>{busy ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Save className="mr-2 h-4 w-4" />}Save</Button>
        <Button variant="outline" disabled={busy} onClick={() => void run(() => api.updateIpAsset(projectId, { ...form, published: !published }), published ? "Hidden from the client" : "Published to the client")}>
          {published ? <><EyeOff className="mr-2 h-4 w-4" />Unpublish</> : <><Eye className="mr-2 h-4 w-4" />Save and publish</>}
        </Button>
        <span className={"text-xs " + (published ? "text-green-600" : "text-muted-foreground")}>{published ? "Visible to the client" : "Not visible to the client"}</span>
      </div>
    </section>
  )
}
