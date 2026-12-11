import { useCallback, useEffect, useMemo, useState } from "react"
import { toast } from "sonner"
import { Download, FileUp, Loader2, Plus, Search, Settings2, TriangleAlert } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardContent } from "@/components/ui/card"
import { Input } from "@/components/ui/input"
import { UsdInvoiceImport } from "@/components/finance/usd-invoice-import"
import { UsdEditDialog, UsdPayDialog, UsdPaymentsDialog } from "@/components/finance/usd-document-dialogs"
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { ProjectCombobox } from "@/components/project-combobox"
import { TextField } from "@/components/ipo/party-fields"
import { api } from "@/lib/api-client"
import type { PatentInvoiceIn } from "@/lib/api-client"

interface Rate { rate: number; raw_rate?: number; rate_date: string; source: string; stale: boolean; manual: boolean }
interface UsdSettings {
  forex_charge_pct: number; lut_number: string | null; lut_date: string | null; sac_code: string | null; place_of_supply: string | null
  realisation_alert_days: number | null
  bank: { account_name?: string; bank_name?: string; account_number?: string; swift?: string; iban?: string; branch?: string; address?: string; note?: string } | null
}
interface Context { settings: UsdSettings; rate: Rate | null }

const usd = (n: number | string | null | undefined) => new Intl.NumberFormat("en-US", { style: "currency", currency: "USD" }).format(Number(n ?? 0))
const inr = (n: number | string | null | undefined) => new Intl.NumberFormat("en-IN", { style: "currency", currency: "INR", maximumFractionDigits: 0 }).format(Number(n ?? 0))
const r2 = (n: number) => Math.round(n * 100) / 100
const money = (n: number | string | null | undefined, cur?: string | null) => { try { return new Intl.NumberFormat("en-US", { style: "currency", currency: cur || "USD" }).format(Number(n ?? 0)) } catch { return `${cur} ${Number(n ?? 0).toFixed(2)}` } }

/** Opens the Draft raised by the one-tap button on Projects (?usd=ID&uin=...): check the amounts, save, or issue. */
function DraftDialog({ ctx, onSaved }: { ctx: Context | null; onSaved: () => void }) {
  const params = typeof window === "undefined" ? null : new URLSearchParams(window.location.search)
  const wantedId = Number(params?.get("usd") ?? 0)
  const uin = params?.get("uin") ?? ""
  const [doc, setDoc] = useState<PatentInvoiceIn | null>(null)
  const [pof, setPof] = useState("0")
  const [svc, setSvc] = useState("0")
  const [other, setOther] = useState("0")
  const [discount, setDiscount] = useState("0")
  const [saving, setSaving] = useState(false)
  useEffect(() => {
    if (!wantedId) return
    api.getPatentInvoicesIn(new URLSearchParams({ search: uin, per_page: "20" })).then((r) => {
      const d = (r.data ?? []).find((x) => x.id === wantedId) ?? null
      setDoc(d)
      if (d) { setPof(String(d.patent_office_fees ?? 0)); setSvc(String(d.service_fees ?? 0)); setOther(String(d.other_expenses ?? 0)); setDiscount(String(d.discount_percentage ?? 0)) }
    }).catch(() => setDoc(null))
  }, [wantedId, uin])
  if (!doc) return null
  const pofN = parseFloat(pof) || 0, svcN = parseFloat(svc) || 0, otherN = parseFloat(other) || 0
  const net = svcN - r2(svcN * ((parseFloat(discount) || 0) / 100))
  const forex = r2((pofN + net + otherN) * (Number(doc.forex_charge_pct ?? ctx?.settings.forex_charge_pct ?? 0) / 100))
  const total = r2(pofN + net + otherN + forex)
  const done = () => { window.history.replaceState(null, "", "/financial?tab=usd"); setDoc(null); onSaved() }
  const save = async (issue: boolean) => {
    setSaving(true)
    try {
      await api.updatePatentInvoiceIn(doc.id, { patent_office_fees: pofN, service_fees: svcN, other_expenses: otherN, discount_percentage: parseFloat(discount) || 0, ...(issue ? { status: "Sent" } : {}) } as Partial<PatentInvoiceIn>)
      toast.success(issue ? "Issued." : "Draft saved.")
      done()
    } catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }
  return (
    <Dialog open onOpenChange={(o) => !o && done()}>
      <DialogContent className="max-w-md">
        <DialogHeader><DialogTitle>{doc.type === "quote" ? "Quotation" : "Invoice"} {doc.invoice_uin} (Draft)</DialogTitle>
          <DialogDescription>{doc.client_name} · {doc.docket_number}. Rate 1 USD = ₹{Number(doc.exchange_rate ?? 0).toFixed(2)}. Check the amounts, then save or issue.</DialogDescription></DialogHeader>
        <div className="grid grid-cols-2 gap-3">
          <TextField label="Official fee (USD)" type="number" value={pof} onChange={setPof} />
          <TextField label="Professional fee (USD)" type="number" value={svc} onChange={setSvc} />
          <TextField label="Other expenses (USD)" type="number" value={other} onChange={setOther} />
          <TextField label="Discount on professional fee (%)" type="number" value={discount} onChange={setDiscount} />
        </div>
        <p className="text-sm">Forex charge {usd(forex)} · <b>Total {usd(total)}</b></p>
        <div className="flex justify-end gap-2">
          <Button variant="outline" disabled={saving} onClick={() => save(false)}>Save draft</Button>
          <Button disabled={saving || total <= 0} onClick={() => save(true)}>{saving && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Issue</Button>
        </div>
      </DialogContent>
    </Dialog>
  )
}

/** Marks the ticked invoices paid in full, one receipt each, on one date. */
function BulkPayDialog({ open, ids, onClose, onDone }: { open: boolean; ids: number[]; onClose: () => void; onDone: () => void }) {
  const [date, setDate] = useState(() => new Date().toISOString().slice(0, 10))
  const [mode, setMode] = useState("Wire (SWIFT)")
  const [reference, setReference] = useState("")
  const [saving, setSaving] = useState(false)
  const save = async () => {
    setSaving(true)
    try {
      const r = await api.markInvoicesPaidBulk({ ids, date, mode, reference: reference || undefined })
      toast.success(`${r.paid.length} marked paid.`)
      if (r.skipped.length) toast.warning(`${r.skipped.length} skipped: ${r.skipped.slice(0, 3).map((s) => `${s.number ?? s.id} (${s.reason})`).join("; ")}`)
      onDone()
    } catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-md">
        <DialogHeader><DialogTitle>Mark {ids.length} invoice(s) paid</DialogTitle>
          <DialogDescription>Each invoice is settled for its full balance at its own rate. Add the FIRC afterwards from Pending Payments if you need it.</DialogDescription></DialogHeader>
        <div className="grid gap-3 sm:grid-cols-2">
          <TextField label="Payment date" type="date" value={date} onChange={setDate} />
          <label className="text-xs">Mode<select className="mt-1 h-9 w-full rounded-md border border-border bg-background px-2 text-sm" value={mode} onChange={(e) => setMode(e.target.value)}>
            {["Wire (SWIFT)", "Bank transfer", "Card", "Cheque", "Cash", "Other"].map((m) => <option key={m}>{m}</option>)}</select></label>
          <div className="sm:col-span-2"><TextField label="Reference (optional)" value={reference} onChange={setReference} /></div>
        </div>
        <div className="flex justify-end gap-2"><Button variant="outline" onClick={onClose}>Cancel</Button><Button disabled={saving || !date} onClick={save}>{saving && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Mark paid</Button></div>
      </DialogContent>
    </Dialog>
  )
}

/** Financial Suite → USD Accounts: export-of-services quotes and invoices for foreign clients (client code with Y as 4th character). */
const TYPES = [["all", "All"], ["invoice", "Invoices"], ["quote", "Quotes"]] as const
const STATUSES = ["all", "Draft", "Sent", "Accepted", "Rejected", "Cancelled"] as const
const paidLabel = (r: PatentInvoiceIn) => {
  if (r.type !== "invoice" || r.status === "Draft" || r.status === "Cancelled") return "—"
  if (r.payment_status === "Confirmed" || (r.balance_due != null && Number(r.balance_due) <= 0.009)) return "Paid"
  if (r.payment_status === "Partially Paid") return "Part paid"
  return "Unpaid"
}

/**
 * canEdit: may change documents (edit, send, accept, cancel, convert, import); canPay: may record and reverse payments;
 * canConfigure: LUT, SAC and bank settings. All three mirror what the server allows.
 */
export function UsdAccounts({ canEdit, canPay, canConfigure }: { canEdit: boolean; canPay: boolean; canConfigure: boolean }) {
  const [records, setRecords] = useState<PatentInvoiceIn[]>([])
  const [loading, setLoading] = useState(true)
  const [ctx, setCtx] = useState<Context | null>(null)
  const [raise, setRaise] = useState(false)
  const [config, setConfig] = useState(false)
  const [rateDialog, setRateDialog] = useState(false)
  const [importOpen, setImportOpen] = useState(false)
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [search, setSearch] = useState("")
  const [query, setQuery] = useState("")
  const [attention, setAttention] = useState(false)
  const [selected, setSelected] = useState<Set<number>>(new Set())
  const [payOpen, setPayOpen] = useState(false)
  const [typeF, setTypeF] = useState<(typeof TYPES)[number][0]>("all")
  const [statusF, setStatusF] = useState<(typeof STATUSES)[number]>("all")
  const [details, setDetails] = useState(false)
  const [editing, setEditing] = useState<PatentInvoiceIn | null>(null)
  const [paying, setPaying] = useState<PatentInvoiceIn | null>(null)
  const [paymentsFor, setPaymentsFor] = useState<PatentInvoiceIn | null>(null)

  const load = useCallback(() => {
    setLoading(true)
    const params = new URLSearchParams({ per_page: "100", currency_group: "usd", page: String(page) })
    if (query) params.set("search", query)
    if (attention) params.set("needs_attention", "1")
    if (typeF !== "all") params.set("type", typeF)
    if (statusF !== "all") params.set("status", statusF)
    api.getPatentInvoicesIn(params).then((r) => { setRecords(r.data ?? []); setLastPage(r.last_page ?? 1); setTotal(r.total ?? 0) }).catch(() => setRecords([])).finally(() => setLoading(false))
    api.request<Context>("/usd-billing/context").then(setCtx).catch(() => setCtx(null))
  }, [page, query, attention, typeF, statusF])
  useEffect(load, [load])
  const payable = (r: PatentInvoiceIn) => r.type === "invoice" && r.status !== "Draft" && r.status !== "Cancelled" && Number(r.balance_due ?? 0) > 0.009
  const toggle = (id: number) => setSelected((s) => { const n = new Set(s); if (n.has(id)) n.delete(id); else n.add(id); return n })
  const selectable = (r: PatentInvoiceIn) => r.status !== "Cancelled"
  const pageIds = records.filter(selectable).map((r) => r.id)
  const allTicked = pageIds.length > 0 && pageIds.every((id) => selected.has(id))
  const payIds = records.filter((r) => selected.has(r.id) && payable(r)).map((r) => r.id)
  const bulk = (action: "mark_sent" | "mark_accepted" | "mark_rejected" | "cancel", label: string) => {
    if (action === "cancel" && !window.confirm(`Cancel ${selected.size} selected document(s)? Documents with a payment are skipped.`)) return
    api.batchUpdatePatentInvoicesIn([...selected], action).then((r) => {
      toast.success(`${label}: ${r.updated} updated`)
      if (r.skipped?.length) toast.warning(`${r.skipped.length} skipped: ${r.skipped.slice(0, 3).map((s) => `${s.uin ?? s.id} (${s.reason})`).join("; ")}`)
      setSelected(new Set()); load()
    }).catch((e: Error) => toast.error(e.message))
  }
  const setStatus = (r: PatentInvoiceIn, status: string) =>
    api.updatePatentInvoiceIn(r.id, { status } as Partial<PatentInvoiceIn>).then(() => { toast.success(`${r.invoice_uin ?? r.docket_number}: ${status}`); load() }).catch((e: Error) => toast.error(e.message))
  const cancel = (r: PatentInvoiceIn) => {
    if (!window.confirm(`Cancel ${r.invoice_uin ?? r.docket_number}? This cannot be undone here.`)) return
    api.deletePatentInvoiceIn(r.id).then(() => { toast.success("Cancelled."); load() }).catch((e: Error) => toast.error(e.message))
  }
  const convert = (r: PatentInvoiceIn) => {
    if (!window.confirm(`Create an invoice from quotation ${r.invoice_uin ?? r.docket_number}? It is created as a Draft at today's rate.`)) return
    api.convertPatentQuoteToInvoice(r.id).then(() => { toast.success("Invoice created as a Draft."); load() }).catch((e: Error) => toast.error(e.message))
  }

  const [stats, setStats] = useState<(Record<string, number> & { other_currencies?: Record<string, { billed: number; outstanding: number; count: number }> }) | null>(null)
  useEffect(() => { api.getFinancialStats(new URLSearchParams({ currency_group: "usd" })).then((s) => setStats(s as unknown as Record<string, number>)).catch(() => setStats(null)) }, [records])

  return (
    <div className="space-y-4">
      <div className="grid gap-px overflow-hidden rounded-md border border-border bg-border sm:grid-cols-5">
        {[["Outstanding (invoices + open quotes)", usd(stats?.total_outstanding)], ["Billed", usd(stats?.total_billed)], ["Received", usd(stats?.total_received)],
          ["Open quotes", usd(stats?.quotes_unpaid_value)], ["Overdue invoices", String(stats?.overdue_count ?? 0)]].map(([label, value]) => (
          <div key={label} className="bg-background p-3"><p className="text-[11px] text-muted-foreground">{label}</p><p className="mt-1 text-xl font-semibold">{value}</p></div>
        ))}
      </div>

      {stats?.other_currencies && Object.keys(stats.other_currencies).length > 0 && (
        <p className="text-xs text-muted-foreground">
          Other currencies (not added to the dollar figures above):{" "}
          {Object.entries(stats.other_currencies).map(([cur, v]) => `${cur} ${new Intl.NumberFormat("en-US", { style: "currency", currency: cur }).format(v.outstanding)} outstanding of ${new Intl.NumberFormat("en-US", { style: "currency", currency: cur }).format(v.billed)} (${v.count})`).join(" · ")}
        </p>
      )}

      <Card><CardContent className="flex flex-wrap items-center justify-between gap-3 p-3 text-sm">
        <div>
          {ctx?.rate ? (
            <>
              <span className="font-medium">1 USD = {inr(ctx.rate.rate).replace("₹", "₹ ")}</span>
              {!ctx.rate.manual && ctx.rate.raw_rate != null && ctx.rate.raw_rate !== ctx.rate.rate && <span className="ml-2 text-xs text-muted-foreground">(published {ctx.rate.raw_rate.toFixed(2)}, rounded up)</span>}
              <span className="ml-2 text-xs text-muted-foreground">rate of {ctx.rate.rate_date} · {ctx.rate.source}</span>
              {ctx.rate.stale && <Badge variant="destructive" className="ml-2 text-[10px]"><TriangleAlert className="mr-1 h-3 w-3" />rate is out of date</Badge>}
            </>
          ) : <span className="flex items-center gap-1 text-destructive"><TriangleAlert className="h-4 w-4" />No USD rate yet. Enter one before raising a document.</span>}
        </div>
        <div className="flex gap-2">
          {canEdit && <Button size="sm" variant="outline" onClick={() => setRateDialog(true)}>Enter rate</Button>}
          {canEdit && <Button size="sm" variant="outline" onClick={() => setImportOpen(true)}><FileUp className="mr-1 h-4 w-4" />Import</Button>}
          {canEdit && <Button size="sm" variant="outline" onClick={() => api.downloadUsdFile("/usd-billing/export?format=xlsx", "usd-invoices.xlsx").catch((e) => toast.error(e.message))}><Download className="mr-1 h-4 w-4" />Export</Button>}
          {canConfigure && <Button size="sm" variant="outline" onClick={() => setConfig(true)}><Settings2 className="mr-1 h-4 w-4" />LUT, SAC and bank</Button>}
          {canEdit && <Button size="sm" onClick={() => setRaise(true)}><Plus className="mr-1 h-4 w-4" />New USD quote / invoice</Button>}
        </div>
      </CardContent></Card>

      <div className="flex flex-wrap items-center gap-2">
        <div className="relative"><Search className="absolute left-2 top-2.5 h-3.5 w-3.5 text-muted-foreground" />
          <Input className="h-8 w-64 pl-7 text-xs" placeholder="Search number, client, case" value={search} onChange={(e) => setSearch(e.target.value)}
            onKeyDown={(e) => { if (e.key === "Enter") { setPage(1); setQuery(search) } }} /></div>
        <Button size="sm" variant={attention ? "default" : "outline"} onClick={() => { setPage(1); setAttention((a) => !a) }}>Needs attention (no case)</Button>
        <div className="flex gap-1">{TYPES.map(([v, l]) => <Button key={v} size="sm" variant={typeF === v ? "default" : "outline"} className="h-8 px-2 text-xs" onClick={() => { setPage(1); setTypeF(v) }}>{l}</Button>)}</div>
        <div className="flex gap-1">{STATUSES.map((s) => <Button key={s} size="sm" variant={statusF === s ? "default" : "outline"} className="h-8 px-2 text-xs" onClick={() => { setPage(1); setStatusF(s) }}>{s === "all" ? "Any status" : s}</Button>)}</div>
        <label className="flex items-center gap-1 text-xs text-muted-foreground"><input type="checkbox" checked={details} onChange={(e) => setDetails(e.target.checked)} />More columns</label>
        <span className="text-xs text-muted-foreground">{total} documents</span>
        {selected.size > 0 && (
          <div className="ml-auto flex flex-wrap items-center gap-1 rounded-md border border-border bg-muted/30 px-2 py-1 text-xs">
            <span className="mr-1 font-medium">{selected.size} selected</span>
            {canEdit && <><Button size="sm" variant="outline" className="h-7 px-2 text-xs" onClick={() => bulk("mark_sent", "Marked sent")}>Mark sent</Button>
              <Button size="sm" variant="outline" className="h-7 px-2 text-xs" onClick={() => bulk("mark_accepted", "Accepted")}>Accept</Button>
              <Button size="sm" variant="outline" className="h-7 px-2 text-xs" onClick={() => bulk("mark_rejected", "Rejected")}>Reject</Button>
              <Button size="sm" variant="outline" className="h-7 px-2 text-xs text-destructive" onClick={() => bulk("cancel", "Cancelled")}>Cancel</Button></>}
            {canPay && payIds.length > 0 && <Button size="sm" className="h-7 px-2 text-xs" onClick={() => setPayOpen(true)}>Mark {payIds.length} as paid</Button>}
          </div>
        )}
      </div>

      {loading ? <div className="flex justify-center py-10"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div> : records.length === 0 ? (
        <p className="rounded-md border border-dashed border-border p-8 text-center text-sm text-muted-foreground">No USD quotes or invoices yet. Foreign clients (client code with Y as the 4th character) are billed here, in USD, with no GST.</p>
      ) : (
        <div className="overflow-x-auto rounded-md border border-border">
          <table className="w-full min-w-[820px] text-sm">
            <thead className="bg-muted/40 text-left text-[11px] uppercase text-muted-foreground"><tr>
              {(canEdit || canPay) && <th className="w-8 p-3"><input type="checkbox" aria-label="Select all documents on this page" checked={allTicked}
                onChange={() => setSelected((s) => { const n = new Set(s); pageIds.forEach((id) => (allTicked ? n.delete(id) : n.add(id))); return n })} /></th>}
              <th className="p-3">Date</th><th className="p-3">No.</th><th className="p-3">Client</th><th className="p-3">Type</th><th className="p-3">Status</th><th className="p-3">Paid</th>
              {details && <><th className="p-3">Title</th><th className="p-3">Application no.</th><th className="p-3">Remarks</th><th className="p-3 text-right">Net revenue</th></>}
              <th className="p-3 text-right">Amount</th><th className="p-3 text-right">Balance</th><th className="p-3 text-right">Rate</th><th className="p-3 text-right">INR value</th><th className="p-3" /></tr></thead>
            <tbody>{records.map((r) => (
              <tr key={r.id} className="border-t border-border">
                {(canEdit || canPay) && <td className="p-3"><input type="checkbox" aria-label={`Select ${r.invoice_uin ?? r.id}`} disabled={!selectable(r)} checked={selected.has(r.id)} onChange={() => toggle(r.id)} /></td>}
                <td className="p-3 font-mono text-xs">{r.invoice_date}</td>
                <td className="p-3 font-mono text-xs">{r.invoice_uin ?? r.docket_number}</td>
                <td className="p-3 text-xs">{r.client?.client_code} {r.client?.legal_name ?? r.client?.company_name}</td>
                <td className="p-3 text-xs capitalize">{r.type}</td>
                <td className="p-3"><Badge variant="outline" className="text-[10px]">{r.status}</Badge></td>
                <td className="p-3 text-xs">{paidLabel(r)}</td>
                {details && <><td className="max-w-[180px] truncate p-3 text-xs" title={r.invention_title ?? ""}>{r.invention_title ?? "—"}</td><td className="p-3 text-xs">{r.patent_office_application_number ?? "—"}</td>
                  <td className="max-w-[160px] truncate p-3 text-xs" title={r.remarks ?? ""}>{r.remarks ?? "—"}</td><td className="p-3 text-right text-xs">{r.net_revenue != null ? money(r.net_revenue, r.currency) : "—"}</td></>}
                <td className="p-3 text-right font-medium">{money(r.invoice_amount, r.currency)}{!r.project_id && <span className="ml-1 text-[10px] text-amber-600" title="No matching case">no case</span>}</td>
                <td className="p-3 text-right text-xs">{r.type === "invoice" && r.balance_due != null ? money(r.balance_due, r.currency) : "—"}</td>
                <td className="p-3 text-right font-mono text-xs">{r.exchange_rate ? Number(r.exchange_rate).toFixed(4) : "—"}{r.rate_overridden && <span className="ml-1 text-[10px] text-amber-600">manual</span>}</td>
                <td className="p-3 text-right text-xs text-muted-foreground">{r.total_bcy ? inr(r.total_bcy) : "—"}</td>
                <td className="whitespace-nowrap p-3 text-right">
                  {canEdit && r.status !== "Cancelled" && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => setEditing(r)}>Edit</Button>}
                  {canEdit && r.status === "Draft" && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => setStatus(r, "Sent")}>Send</Button>}
                  {canEdit && r.status === "Sent" && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => setStatus(r, "Accepted")}>Accept</Button>}
                  {canEdit && r.type === "quote" && r.status !== "Cancelled" && !(r as unknown as { converted_invoice_id?: number | null }).converted_invoice_id && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => convert(r)}>Make invoice</Button>}
                  {canPay && payable(r) && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => setPaying(r)}>Mark paid</Button>}
                  {r.type === "invoice" && r.status !== "Draft" && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => setPaymentsFor(r)}>Payments</Button>}
                  {canEdit && r.status !== "Cancelled" && <Button size="sm" variant="ghost" className="h-7 px-2 text-xs text-destructive" onClick={() => cancel(r)}>Cancel</Button>}
                  <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => api.downloadUsdFile(`/usd-billing/documents/${r.id}/pdf`, "usd-document.pdf").catch((e) => toast.error(e.message))}>PDF</Button>
                  {canEdit && r.status !== "Draft" && r.status !== "Cancelled" && (
                    <Button size="sm" variant="ghost" className="h-7 px-2 text-xs" onClick={() => { if (window.confirm(`Email ${r.invoice_uin ?? r.docket_number} to the client's contacts?`)) api.emailUsdDocument(r.id).then((x) => toast.success(`Sent to ${x.sent_to.join(", ")}`)).catch((e) => toast.error(e.message)) }}>Email</Button>)}
                </td>
              </tr>))}</tbody>
          </table>
        </div>
      )}

      {lastPage > 1 && (
        <div className="flex items-center justify-end gap-2 text-xs">
          <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Previous</Button>
          <span>Page {page} of {lastPage}</span>
          <Button size="sm" variant="outline" disabled={page >= lastPage} onClick={() => setPage((p) => p + 1)}>Next</Button>
        </div>
      )}

      <DraftDialog ctx={ctx} onSaved={load} />
      <UsdInvoiceImport open={importOpen} onClose={() => setImportOpen(false)} onImported={() => { setSelected(new Set()); load() }} />
      {editing && <UsdEditDialog doc={editing} forexPct={ctx?.settings.forex_charge_pct ?? 0} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); load() }} />}
      {paying && <UsdPayDialog doc={paying} onClose={() => setPaying(null)} onDone={() => { setPaying(null); load() }} />}
      {paymentsFor && <UsdPaymentsDialog doc={paymentsFor} canPay={canPay} onClose={() => setPaymentsFor(null)} onChanged={load} />}
      <BulkPayDialog open={payOpen} ids={payIds} onClose={() => setPayOpen(false)} onDone={() => { setPayOpen(false); setSelected(new Set()); load() }} />
      <RaiseDialog open={raise} ctx={ctx} onClose={() => setRaise(false)} onSaved={() => { setRaise(false); load() }} />
      <RateDialog open={rateDialog} onClose={() => setRateDialog(false)} onSaved={() => { setRateDialog(false); load() }} />
      {canConfigure && <ConfigDialog open={config} ctx={ctx} onClose={() => setConfig(false)} onSaved={() => { setConfig(false); load() }} />}
    </div>
  )
}

function RaiseDialog({ open, ctx, onClose, onSaved }: { open: boolean; ctx: Context | null; onClose: () => void; onSaved: () => void }) {
  const [projects, setProjects] = useState<any[]>([])
  const [projectId, setProjectId] = useState("")
  const [type, setType] = useState<"quote" | "invoice">("quote")
  const [date, setDate] = useState(() => new Date().toISOString().slice(0, 10))
  const [pof, setPof] = useState("")
  const [svc, setSvc] = useState("")
  const [other, setOther] = useState("0")
  const [discount, setDiscount] = useState("0")
  const [manualRate, setManualRate] = useState("")
  const [reason, setReason] = useState("")
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    if (!open) return
    api.getProjects().then((list) => setProjects(list.filter((p: any) => String(p.docket_number ?? p.project_code ?? "").charAt(3).toUpperCase() === "Y"))).catch(() => setProjects([]))
  }, [open])
  const project = useMemo(() => projects.find((p) => String(p.id) === projectId), [projects, projectId])

  const pofN = parseFloat(pof) || 0, svcN = parseFloat(svc) || 0, otherN = parseFloat(other) || 0, discN = r2(svcN * ((parseFloat(discount) || 0) / 100))
  const pct = Number(ctx?.settings.forex_charge_pct ?? 0)
  const netSvc = svcN - discN
  const forex = r2((pofN + netSvc + otherN) * (pct / 100))
  const total = r2(pofN + netSvc + otherN + forex)
  const rate = manualRate ? parseFloat(manualRate) : ctx?.rate?.rate ?? 0
  const ready = !!project && date && pof !== "" && svc !== "" && rate > 0 && (!manualRate || reason.trim().length >= 3)

  const save = async () => {
    if (!project) return
    setSaving(true)
    try {
      await api.createPatentInvoiceIn({
        type, project_id: project.id, docket_number: project.docket_number, invoice_date: date,
        patent_office_fees: pofN, service_fees: svcN, other_expenses: otherN, discount_percentage: parseFloat(discount) || 0,
        client_name: project.client?.legal_name ?? project.client?.company_name ?? "", invention_title: project.project_name ?? "",
        ...(manualRate ? { exchange_rate: parseFloat(manualRate), rate_override_reason: reason } : {}),
      } as any)
      toast.success(type === "quote" ? "USD quote raised" : "USD invoice raised")
      onSaved()
    } catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }

  return (
    <Dialog open={open} onOpenChange={(v) => { if (!v) onClose() }}>
      <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
        <DialogHeader>
          <DialogTitle>New USD quote or invoice</DialogTitle>
          <DialogDescription>Export of services to a foreign client: billed in USD, no GST (supply under Letter of Undertaking).</DialogDescription>
        </DialogHeader>
        <div className="space-y-3">
          <div>
            <label className="mb-1 block text-xs font-medium">Case (foreign clients only)</label>
            <ProjectCombobox value={projectId} projects={projects} onSelect={setProjectId} />
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <div><label className="mb-1 block text-xs font-medium">Document</label>
              <select className="h-9 w-full rounded-md border border-border bg-background px-2 text-sm" value={type} onChange={(e) => setType(e.target.value as "quote" | "invoice")}>
                <option value="quote">Quote (proforma)</option><option value="invoice">Invoice</option></select></div>
            <TextField label="Date" type="date" value={date} onChange={setDate} />
            <TextField label="Government / patent office fees (USD)" type="number" value={pof} onChange={setPof} />
            <TextField label="Professional fees (USD)" type="number" value={svc} onChange={setSvc} />
            <TextField label="Other expenses (USD)" type="number" value={other} onChange={setOther} />
            <TextField label="Discount on professional fees (%)" type="number" value={discount} onChange={setDiscount} />
          </div>

          <div className="rounded-md border border-border p-3 text-sm">
            <Row label="Government fees" value={usd(pofN)} /><Row label="Professional fees" value={usd(svcN)} />
            {discN > 0 && <Row label="Discount" value={`- ${usd(discN)}`} />}<Row label="Other expenses" value={usd(otherN)} />
            <Row label={`Forex / bank conversion charges (${pct}%)`} value={usd(forex)} />
            <Row label="GST" value="Nil (zero-rated export under LUT)" />
            <div className="mt-1 flex justify-between border-t border-border pt-1 font-semibold"><span>Total</span><span>{usd(total)}</span></div>
            <p className="mt-1 text-xs text-muted-foreground">{rate > 0 ? `INR value ${inr(total * rate)} at ${rate.toFixed(4)}${ctx?.rate && !manualRate ? ` (${ctx.rate.rate_date}, ${ctx.rate.source})` : " (entered by hand)"}. The rate is frozen when the document is raised.` : "No exchange rate yet."}</p>
            <p className="mt-1 text-[11px] italic text-muted-foreground">Supply meant for export under Letter of Undertaking without payment of IGST{ctx?.settings.lut_number ? ` · LUT ${ctx.settings.lut_number}` : " · LUT number not set in Settings"} · Place of supply: {ctx?.settings.place_of_supply ?? "Outside India"}</p>
          </div>

          <details className="text-xs"><summary className="cursor-pointer text-muted-foreground">Use a different exchange rate</summary>
            <div className="mt-2 grid gap-2 sm:grid-cols-2">
              <TextField label="Rate (INR per USD)" type="number" value={manualRate} onChange={setManualRate} />
              <TextField label="Reason (required)" value={reason} onChange={setReason} />
            </div></details>
        </div>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="outline" disabled={saving} onClick={onClose}>Cancel</Button>
          <Button disabled={!ready || saving} onClick={save}>{saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Raise {type}</Button>
        </div>
      </DialogContent>
    </Dialog>
  )
}

function Row({ label, value }: { label: string; value: string }) {
  return <div className="flex justify-between py-0.5"><span className="text-muted-foreground">{label}</span><span>{value}</span></div>
}

function RateDialog({ open, onClose, onSaved }: { open: boolean; onClose: () => void; onSaved: () => void }) {
  const [rate, setRate] = useState("")
  const [note, setNote] = useState("")
  const [saving, setSaving] = useState(false)
  const save = async () => {
    setSaving(true)
    try { await api.request("/usd-billing/rate", { method: "POST", body: JSON.stringify({ rate: parseFloat(rate), note }) }); toast.success("Rate saved"); setRate(""); setNote(""); onSaved() }
    catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }
  return (
    <Dialog open={open} onOpenChange={(v) => { if (!v) onClose() }}>
      <DialogContent className="max-w-sm">
        <DialogHeader><DialogTitle>Enter today's USD rate</DialogTitle><DialogDescription>Used for documents raised from now, until the next daily rate arrives. Logged with your note.</DialogDescription></DialogHeader>
        <div className="space-y-3"><TextField label="INR per 1 USD" type="number" value={rate} onChange={setRate} /><TextField label="Note (required)" value={note} onChange={setNote} /></div>
        <div className="flex justify-end gap-2 pt-2"><Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button disabled={saving || !(parseFloat(rate) > 0) || note.trim().length < 3} onClick={save}>{saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Save</Button></div>
      </DialogContent>
    </Dialog>
  )
}

function ConfigDialog({ open, ctx, onClose, onSaved }: { open: boolean; ctx: Context | null; onClose: () => void; onSaved: () => void }) {
  const [s, setS] = useState<UsdSettings | null>(null)
  const [saving, setSaving] = useState(false)
  useEffect(() => { if (open && ctx) setS({ ...ctx.settings, bank: ctx.settings.bank ?? {} }) }, [open, ctx])
  if (!s) return null
  const bank = s.bank ?? {}
  const setBank = (key: string, value: string) => setS({ ...s, bank: { ...bank, [key]: value } })
  const save = async () => {
    setSaving(true)
    try { await api.request("/usd-billing/settings", { method: "PUT", body: JSON.stringify(s) }); toast.success("USD billing settings saved"); onSaved() }
    catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }
  return (
    <Dialog open={open} onOpenChange={(v) => { if (!v) onClose() }}>
      <DialogContent className="max-h-[90vh] max-w-xl overflow-y-auto">
        <DialogHeader><DialogTitle>USD billing settings</DialogTitle><DialogDescription>Printed on every USD quote and invoice. Confirm the SAC code and LUT wording with your chartered accountant.</DialogDescription></DialogHeader>
        <div className="grid gap-3 sm:grid-cols-2">
          <TextField label="Forex / bank conversion charge (%)" type="number" value={s.forex_charge_pct} onChange={(v) => setS({ ...s, forex_charge_pct: parseFloat(v) || 0 })} />
          <TextField label="SAC code" value={s.sac_code ?? ""} onChange={(v) => setS({ ...s, sac_code: v || null })} />
          <TextField label="LUT number" value={s.lut_number ?? ""} onChange={(v) => setS({ ...s, lut_number: v || null })} />
          <TextField label="LUT date" type="date" value={s.lut_date ?? ""} onChange={(v) => setS({ ...s, lut_date: v || null })} />
          <TextField label="Place of supply" value={s.place_of_supply ?? ""} onChange={(v) => setS({ ...s, place_of_supply: v || null })} />
          <TextField label="Alert if not realised after (days)" type="number" value={s.realisation_alert_days ?? ""} onChange={(v) => setS({ ...s, realisation_alert_days: v ? parseInt(v) : null })} />
        </div>
        <p className="mt-2 text-xs font-semibold uppercase text-muted-foreground">USD bank account (wire)</p>
        <div className="grid gap-3 sm:grid-cols-2">
          {([["account_name", "Account name"], ["bank_name", "Bank"], ["account_number", "Account number"], ["swift", "SWIFT / BIC"], ["iban", "IBAN (if any)"], ["branch", "Branch"]] as const).map(([k, label]) =>
            <TextField key={k} label={label} value={(bank as Record<string, string | undefined>)[k] ?? ""} onChange={(v) => setBank(k, v)} />)}
          <div className="sm:col-span-2"><TextField label="Bank address" value={bank.address ?? ""} onChange={(v) => setBank("address", v)} /></div>
        </div>
        <div className="flex justify-end gap-2 pt-2"><Button variant="outline" onClick={onClose}>Cancel</Button>
          <Button disabled={saving} onClick={save}>{saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Save</Button></div>
      </DialogContent>
    </Dialog>
  )
}
