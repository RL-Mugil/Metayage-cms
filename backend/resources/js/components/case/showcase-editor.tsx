import { useEffect, useRef, useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { Eye, EyeOff, ImagePlus, Loader2, Save, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { api, type IpAssetDetail } from "@/lib/api-client"

type Fields = { abstract: string; applications: string; advantages: string; uniqueness: string; claims: string }
const EMPTY: Fields = { abstract: "", applications: "", advantages: "", uniqueness: "", claims: "" }
const FIELDS: { key: keyof Fields; label: string; hint: string; rows: number }[] = [
  { key: "abstract", label: "Abstract", hint: "What the invention is, in plain language.", rows: 5 },
  { key: "applications", label: "Where it is used", hint: "Industries and products that use it, e.g. the launch it supports.", rows: 4 },
  { key: "advantages", label: "Advantages", hint: "Technical benefits over what existed before.", rows: 4 },
  { key: "uniqueness", label: "What makes it unique", hint: "The main USP the claims protect.", rows: 4 },
  { key: "claims", label: "Claims", hint: "The granted independent claim(s), as plain text. Clients see them collapsed.", rows: 8 },
]

/** Staff: the figure and write-up the client sees under My IP Assets. Nothing shows to the client until published. */
export function ShowcaseEditor({ projectId }: { projectId: number }) {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery<IpAssetDetail>({ queryKey: ["ip-asset-edit", projectId], queryFn: () => api.getIpAsset(projectId) })
  const [form, setForm] = useState<Fields>(EMPTY)
  const [busy, setBusy] = useState(false)
  const fileRef = useRef<HTMLInputElement>(null)
  const galleryRef = useRef<HTMLInputElement>(null)

  useEffect(() => {
    const s = data?.showcase
    setForm(s ? { abstract: s.abstract ?? "", applications: s.applications ?? "", advantages: s.advantages ?? "", uniqueness: s.uniqueness ?? "", claims: s.claims ?? "" } : EMPTY)
  }, [data])

  const refresh = (next: IpAssetDetail) => { qc.setQueryData(["ip-asset-edit", projectId], next); void qc.invalidateQueries({ queryKey: ["ip-assets"] }); void qc.invalidateQueries({ queryKey: ["ip-asset", projectId] }) }
  const run = async (fn: () => Promise<IpAssetDetail>, ok: string) => {
    setBusy(true)
    try { refresh(await fn()); toast.success(ok) } catch (e) { toast.error((e as Error).message) } finally { setBusy(false) }
  }

  if (isLoading || !data) return <div className="flex justify-center py-12"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div>
  const published = !!data.showcase?.published
  const figure = data.showcase?.figure_url
  const gallery = data.showcase?.figures ?? []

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
          <div className="flex flex-wrap gap-2">
            <Button size="sm" variant="outline" disabled={busy} onClick={() => fileRef.current?.click()}><ImagePlus className="mr-2 h-4 w-4" />{figure ? "Replace figure" : "Upload figure"}</Button>
            {figure && <Button size="sm" variant="ghost" disabled={busy} onClick={() => { if (window.confirm("Remove the main figure?")) void run(() => api.removeIpAssetFigure(projectId), "Figure removed") }}><Trash2 className="mr-2 h-4 w-4" />Remove</Button>}
          </div>
        </div>
      </div>

      <div className="space-y-3 rounded-xl border border-border p-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <p className="text-sm font-medium">More images</p>
            <p className="text-xs text-muted-foreground">Add as many as you like (up to 10 at a time): other drawings, a product photo. Clients see them under the main figure.</p>
          </div>
          <input ref={galleryRef} type="file" multiple accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => { const files = Array.from(e.target.files ?? []); e.target.value = ""; if (files.length) void run(() => api.addIpAssetImages(projectId, files), files.length === 1 ? "Image added" : `${files.length} images added`) }} />
          <Button size="sm" variant="outline" disabled={busy} onClick={() => galleryRef.current?.click()}><ImagePlus className="mr-2 h-4 w-4" />Add images</Button>
        </div>
        {gallery.length > 0 && (
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {gallery.map((g) => (
              <div key={g.id} className="group relative h-24 overflow-hidden rounded-lg border border-border bg-white">
                <img src={g.url} alt={g.caption ?? "Showcase image"} className="h-full w-full object-contain" loading="lazy" />
                <button type="button" aria-label="Remove image" disabled={busy} onClick={() => { if (window.confirm("Remove this image?")) void run(() => api.deleteIpAssetImage(projectId, g.id), "Image removed") }}
                  className="absolute right-1 top-1 rounded-md bg-background/90 p-1 text-destructive opacity-0 shadow transition group-hover:opacity-100 focus:opacity-100"><Trash2 className="h-4 w-4" /></button>
              </div>
            ))}
          </div>
        )}
      </div>

      {FIELDS.map((f) => (
        <label key={f.key} className="block space-y-1">
          <span className="text-sm font-medium">{f.label}</span>
          <span className="block text-xs text-muted-foreground">{f.hint}</span>
          <textarea value={form[f.key]} rows={f.rows} maxLength={f.key === "claims" ? 20000 : f.key === "abstract" ? 5000 : 3000} onChange={(e) => setForm({ ...form, [f.key]: e.target.value })}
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
