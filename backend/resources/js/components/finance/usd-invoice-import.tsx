import { useRef, useState } from "react"
import { CheckCircle2, FileUp, Loader2, TriangleAlert } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { api } from "@/lib/api-client"
import type { UsdImportPreview, UsdImportReport } from "@/lib/api-client"

const money = (n: number, cur: string) => { try { return new Intl.NumberFormat("en-US", { style: "currency", currency: cur }).format(n) } catch { return `${cur} ${n.toFixed(2)}` } }

function Counts({ r }: { r: UsdImportReport }) {
  const cells: [string, number][] = [["Rows read", r.rows], ["New", r.new], ["Changed", r.changed], ["Identical", r.identical], ["Skipped", r.skipped_count], ["Not updated", r.blocked_count]]
  return (
    <div className="grid grid-cols-3 gap-px overflow-hidden rounded-md border border-border bg-border sm:grid-cols-6">
      {cells.map(([label, n]) => <div key={label} className="bg-background p-2"><p className="text-[10px] text-muted-foreground">{label}</p><p className="text-lg font-semibold">{n}</p></div>)}
    </div>
  )
}

function Lists({ r }: { r: UsdImportReport }) {
  const block = (title: string, total: number, rows: { line: string; number?: string | null; reason: string }[]) => total > 0 && (
    <details className="rounded-md border border-border p-2 text-xs">
      <summary className="cursor-pointer font-medium">{title} ({total}{rows.length < total ? `, first ${rows.length} shown` : ""})</summary>
      <ul className="mt-2 max-h-48 space-y-0.5 overflow-y-auto">{rows.map((x, i) => <li key={i}><span className="font-mono">line {x.line}{x.number ? ` · ${x.number}` : ""}</span>: {x.reason}</li>)}</ul>
    </details>
  )
  return (
    <div className="space-y-2">
      {block("Skipped", r.skipped_count, r.skipped)}
      {block("Not updated", r.blocked_count, r.blocked)}
      {r.case_unmatched > 0 && (
        <details className="rounded-md border border-border p-2 text-xs">
          <summary className="cursor-pointer font-medium">No matching case ({r.case_unmatched}): linked to the client only, shown under "Needs attention"</summary>
          <ul className="mt-2 max-h-48 space-y-0.5 overflow-y-auto font-mono">{r.unmatched.map((x, i) => <li key={i}>line {x.line} · {x.number} · {x.client}</li>)}</ul>
        </details>
      )}
    </div>
  )
}

/** Financial Suite → USD Accounts → Import. Drop the InvoiceTrak USD register or the Form export, preview, then import. */
export function UsdInvoiceImport({ open, onClose, onImported }: { open: boolean; onClose: () => void; onImported: () => void }) {
  const input = useRef<HTMLInputElement>(null)
  const [busy, setBusy] = useState(false)
  const [preview, setPreview] = useState<UsdImportPreview | null>(null)
  const [done, setDone] = useState<UsdImportReport | null>(null)

  const close = () => { setPreview(null); setDone(null); onClose() }
  const pick = async (file: File | undefined) => {
    if (!file) return
    setBusy(true); setDone(null)
    try { setPreview(await api.previewUsdImport(file)) } catch (e) { toast.error((e as Error).message); setPreview(null) } finally { setBusy(false); if (input.current) input.current.value = "" }
  }
  const run = async () => {
    if (!preview) return
    setBusy(true)
    try { const r = await api.runUsdImport(preview.token); setDone(r.report); setPreview(null); toast.success(`${r.report.new} new, ${r.report.changed} updated.`); onImported() } catch (e) { toast.error((e as Error).message) } finally { setBusy(false) }
  }
  const r = preview?.report ?? done

  return (
    <Dialog open={open} onOpenChange={(o) => !o && close()}>
      <DialogContent className="max-h-[90vh] max-w-3xl overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Import USD invoices</DialogTitle>
          <DialogDescription>
            The InvoiceTrak USD register or the InvoiceTrak USD form export (CSV or Excel). Nothing is saved until you confirm. Invoices are logged unpaid; tick them later to mark paid. Run the same file again any time: rows already imported are skipped.
          </DialogDescription>
        </DialogHeader>

        <div className="flex flex-wrap items-center gap-2">
          <input ref={input} type="file" accept=".csv,.xlsx,text/csv" className="hidden" onChange={(e) => pick(e.target.files?.[0])} />
          <Button variant="outline" disabled={busy} onClick={() => input.current?.click()}>{busy && !preview ? <Loader2 className="mr-1 h-4 w-4 animate-spin" /> : <FileUp className="mr-1 h-4 w-4" />}Choose file</Button>
          <Button variant="ghost" size="sm" onClick={() => api.downloadUsdFile("/usd-billing/import/template", "usd-invoice-form-template.csv").catch((e) => toast.error(e.message))}>Download template</Button>
          {preview && <span className="text-xs text-muted-foreground">{preview.file} · {preview.report.format === "form" ? "Form export" : "Old register"}</span>}
        </div>

        {r && (
          <div className="space-y-3">
            {done && <p className="flex items-center gap-1 text-sm text-emerald-600"><CheckCircle2 className="h-4 w-4" />Imported.</p>}
            <Counts r={r} />
            <div className="flex flex-wrap gap-2 text-xs text-muted-foreground">
              {Object.entries(r.by_currency).map(([cur, v]) => <span key={cur} className="rounded border border-border px-2 py-1">{cur}: {v.count} invoices, {money(v.total, cur)}</span>)}
            </div>
            {done && done.rate_missing > 0 && <p className="flex items-center gap-1 text-xs text-amber-600"><TriangleAlert className="h-3 w-3" />{done.rate_missing} invoice(s) have no INR value: the rate service did not answer. Enter rates and import again.</p>}
            {preview && <p className="text-xs text-muted-foreground">INR values use the FBIL reference rate of each invoice date (ECB cross rate for currencies FBIL does not publish), labelled "back-filled".</p>}
            <Lists r={r} />
          </div>
        )}

        <DialogFooter>
          <Button variant="outline" onClick={close}>{done ? "Close" : "Cancel"}</Button>
          {preview && <Button disabled={busy || preview.report.new + preview.report.changed === 0} onClick={run}>{busy && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Import {preview.report.new} new{preview.report.changed ? ` and update ${preview.report.changed}` : ""}</Button>}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
