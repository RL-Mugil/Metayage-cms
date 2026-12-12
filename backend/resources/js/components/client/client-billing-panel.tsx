import { useEffect, useRef, useState } from "react"
import { Link } from "@inertiajs/react"
import { AlertTriangle, ChevronLeft, ChevronRight, Copy, FileDown, Loader2, QrCode, Search, Upload } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { KpiStrip } from "@/components/modern/kpi-strip"
import { TableCard } from "@/components/modern/table-card"
import { Donut3D, inrShort } from "@/components/three/chart-3d"
import { api, type PaymentDetails, type ServiceInfo } from "@/lib/api-client"
import { UpiPayQr } from "@/components/client/upi-pay-qr"
import { ServiceLine } from "@/components/service-line"
import { Chart3DToggle, Collapsible3D, use3DChart } from "@/components/modern/collapsible-3d"

declare global {
  interface Window {
    Razorpay?: new (options: {
      key: string; amount: number; currency: string; name: string; description: string; order_id: string
      handler: (response: { razorpay_order_id: string; razorpay_payment_id: string; razorpay_signature: string }) => void
      modal?: { ondismiss?: () => void }
    }) => { open: () => void }
  }
}

export interface ClientBilling {
  client_id: number
  client_code: string
  currency?: "INR" | "USD"
  summary: { billed: number; received: number; tds: number; balance: number; quoted: number; total_receivable: number; unpaid_invoices: number; unpaid_count: number; overdue: number; advance: number }
  unpaid: { id: number; number: string; docket: string | null; title: string | null; date: string | null; due_date: string | null; days_overdue: number; amount: number; balance: number; currency: string; balance_inr: number; status: string; service?: ServiceInfo | null }[]
  proformas: { id: number; number: string; date: string | null; status: string; amount: number; net_due: number; title: string | null; docket?: string | null; service?: ServiceInfo | null }[]
}

const money = (v: number, c = "INR") => c === "USD" ? `$${Number(v).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : `${c === "INR" ? "₹" : `${c} `}${Number(v).toLocaleString("en-IN", { maximumFractionDigits: 2 })}`

export function useClientBilling(enabled = true) {
  const [data, setData] = useState<ClientBilling | null>(null)
  const [error, setError] = useState("")
  useEffect(() => { if (enabled) api.request<ClientBilling>("/my-billing").then(setData).catch((e) => setError((e as Error).message)) }, [enabled])
  return { data, error }
}

/**
 * The client's billing from the portal's own register (native invoices, proformas, payments):
 * total payable, unpaid invoices and proformas, and the statement. Shown first on the client's
 * Invoices & Payments page.
 */
export function ClientBillingPanel() {
  const { data, error } = useClientBilling()
  const [downloading, setDownloading] = useState<string | null>(null)
  const [paymentRow, setPaymentRow] = useState<{ id: number; document: string; balance: number; currency: string; kind: "invoice" | "proforma" } | null>(null)
  const [paymentDetails, setPaymentDetails] = useState<PaymentDetails | null>(null)
  const [sort, setSort] = useState<{ key: "document" | "date" | "amount" | "balance"; direction: "asc" | "desc" }>({ key: "date", direction: "desc" })
  const [payFilter, setPayFilter] = useState<"all" | "invoices" | "proformas" | "overdue">("all")
  const [search, setSearch] = useState("")
  const [chartOpen, toggleChart] = use3DChart()
  const [page, setPage] = useState(1)
  const PAGE_SIZE = 8

  useEffect(() => { api.getClientHub().then((hub) => setPaymentDetails(hub.payment_details)).catch(() => setPaymentDetails(null)) }, [])

  if (error) return <p className="text-sm text-red-600">{error}</p>
  if (!data) return <div className="flex h-32 items-center justify-center"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div>
  const s = data.summary
  const net = Number(s.total_receivable)
  const fmt = data.currency === "USD" ? "usd" as const : "inr" as const

  const rows = (() => {
    const source = [
      ...(payFilter === "proformas" ? [] : data.unpaid.map((i) => ({ kind: "invoice" as const, id: i.id, document: i.number, docket: i.docket, title: i.title, due: i.due_date, overdue: i.days_overdue, amount: i.amount, balance: i.balance, currency: i.currency, status: i.status, service: i.service ?? null }))),
      ...(payFilter === "invoices" ? [] : data.proformas.map((q) => ({ kind: "proforma" as const, id: q.id, document: q.number, docket: q.docket ?? null, title: q.title, due: q.date, overdue: 0, amount: q.amount, balance: q.net_due, currency: data.currency ?? "INR", status: q.status, service: q.service ?? null }))),
    ].filter((row) => payFilter !== "overdue" || row.overdue > 0)
      .filter((row) => {
        const q = search.trim().toLowerCase()
        return !q || [row.document, row.docket, row.title, row.status, row.service?.label, row.service?.code, row.kind === "invoice" ? "invoice" : "proforma"].some((v) => String(v ?? "").toLowerCase().includes(q))
      })
    return source.sort((a, b) => {
      const av = sort.key === "document" ? a.document : sort.key === "date" ? (a.due ?? "") : sort.key === "amount" ? a.amount : a.balance
      const bv = sort.key === "document" ? b.document : sort.key === "date" ? (b.due ?? "") : sort.key === "amount" ? b.amount : b.balance
      const result = typeof av === "number" && typeof bv === "number" ? av - bv : String(av).localeCompare(String(bv))
      return sort.direction === "asc" ? result : -result
    })
  })()

  const totalPages = Math.max(1, Math.ceil(rows.length / PAGE_SIZE))
  const visibleRows = rows.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE)
  const toggleSort = (key: typeof sort.key) => { setPage(1); setSort((current) => ({ key, direction: current.key === key && current.direction === "asc" ? "desc" : "asc" })) }
  const changeFilter = (filter: typeof payFilter) => { setPage(1); setPayFilter(filter) }
  const changeSearch = (value: string) => { setPage(1); setSearch(value) }
  const sortLabel = (key: typeof sort.key) => sort.key === key ? (sort.direction === "asc" ? " ↑" : " ↓") : ""

  const download = async (format: "pdf" | "xlsx") => {
    setDownloading(format)
    try { await api.downloadClientStatement(data.client_id, format, "client") } finally { setDownloading(null) }
  }

  return (
    <div className="flex h-full min-h-0 flex-col gap-3">
      <KpiStrip items={[
        { key: "payable", label: net < -0.009 ? "Balance credit with us" : "Total payable", value: Math.abs(net), format: fmt, color: net < -0.009 ? "#16a34a" : "#dc2626", onClick: () => changeFilter("all"), active: payFilter === "all" },
        { key: "invoices", label: `Unpaid invoices (${s.unpaid_count})`, value: s.unpaid_invoices, format: fmt, color: "#3b82f6", onClick: () => changeFilter("invoices"), active: payFilter === "invoices" },
        { key: "proformas", label: `Proformas to pay (${data.proformas.length})`, value: s.quoted, format: fmt, color: "#8b5cf6", onClick: () => changeFilter("proformas"), active: payFilter === "proformas" },
        { key: "overdue", label: "Overdue", value: s.overdue, format: fmt, color: "#f97316", onClick: () => changeFilter("overdue"), active: payFilter === "overdue" },
        { key: "credit", label: "Balance credit", value: Math.max(0, -Number(s.balance)), format: fmt, color: "#16a34a" },
        { key: "paid", label: "Paid to date", value: s.received, format: fmt, color: "#22c55e" },
      ]} />

      <div className="grid min-h-0 flex-1 gap-3 lg:grid-cols-[260px_minmax(0,1fr)]">
        <div className="glass card-3d min-h-0 rounded-2xl p-4">
          <div className="mb-2 flex items-center justify-between gap-2"><p className="text-xs font-semibold">What you owe</p><Chart3DToggle className="h-8 w-8" label="3D chart" open={chartOpen} onToggle={toggleChart} /></div>
          <Collapsible3D open={chartOpen}>
            <Donut3D label={net < -0.009 ? "Balance credit" : "Total payable"} total={Math.abs(net)} format={data.currency === "USD" ? ((v: number) => `$${Math.round(v).toLocaleString("en-US")}`) : inrShort} size={150}
              data={[{ code: "inv", name: "Unpaid invoices", value: s.unpaid_invoices, color: "#3b82f6" }, { code: "pro", name: "Proformas", value: s.quoted, color: "#8b5cf6" }]} />
          </Collapsible3D>
          {!chartOpen && <dl className="space-y-1.5 text-xs"><div className="flex justify-between"><dt className="text-muted-foreground">Total payable</dt><dd className="font-mono font-semibold">{money(Math.abs(net))}</dd></div><div className="flex justify-between"><dt className="text-muted-foreground">Unpaid invoices</dt><dd className="font-mono">{money(s.unpaid_invoices)}</dd></div><div className="flex justify-between"><dt className="text-muted-foreground">Proformas</dt><dd className="font-mono">{money(s.quoted)}</dd></div></dl>}
          <div className="mt-3 flex flex-wrap items-center gap-2">
            <span className="text-[11px] text-muted-foreground">Statement</span>
            {(["pdf", "xlsx"] as const).map((f) => (
              <button key={f} onClick={() => download(f)} disabled={downloading !== null}
                className="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-[11px] hover:bg-muted disabled:opacity-50">
                {downloading === f ? <Loader2 className="h-3 w-3 animate-spin" /> : <FileDown className="h-3 w-3" />}{f === "pdf" ? "PDF" : "Excel"}
              </button>
            ))}
            <Link href="/pending-payments?doc=invoices" className="ml-auto text-[11px] font-medium text-gold hover:underline">Pay / upload proof →</Link>
          </div>
        </div>

        <TableCard className="min-h-0" header={<div className="flex flex-wrap items-center justify-between gap-2"><p className="text-xs font-semibold">To pay: unpaid invoices and proformas</p><div className="flex items-center gap-2"><div className="relative"><Search className="pointer-events-none absolute left-2 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" /><input value={search} onChange={(e) => changeSearch(e.target.value)} placeholder="Search number, case, title…" aria-label="Search invoices and proformas" className="h-7 w-52 rounded-md border border-border bg-background/70 pl-7 pr-2 text-[11px] outline-none focus:border-gold/60" /></div>{(payFilter !== "all" || search) && <button className="text-[11px] text-gold hover:underline" onClick={() => { changeFilter("all"); changeSearch("") }}>Show all</button>}</div></div>} footer={rows.length > 0 ? <div className="flex items-center justify-between px-3 py-2 text-xs text-muted-foreground"><span>Showing {(page - 1) * PAGE_SIZE + 1}–{Math.min(page * PAGE_SIZE, rows.length)} of {rows.length}</span><div className="flex items-center gap-1"><button className="rounded border border-border p-1 disabled:opacity-40" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}><ChevronLeft className="h-3.5 w-3.5" /></button><span className="px-1">{page}/{totalPages}</span><button className="rounded border border-border p-1 disabled:opacity-40" disabled={page >= totalPages} onClick={() => setPage((p) => p + 1)}><ChevronRight className="h-3.5 w-3.5" /></button></div></div> : undefined}>
          <table className="w-full text-xs">
            <thead className="table-sticky-head text-[10px] uppercase tracking-wider text-muted-foreground">
              <tr><th className="px-3 py-2 text-left"><button onClick={() => toggleSort("document")}>Document{sortLabel("document")}</button></th><th className="px-3 py-2 text-left">Case</th><th className="px-3 py-2 text-left"><button onClick={() => toggleSort("date")}>Due{sortLabel("date")}</button></th><th className="px-3 py-2 text-right"><button onClick={() => toggleSort("amount")}>Amount{sortLabel("amount")}</button></th><th className="px-3 py-2 text-right"><button onClick={() => toggleSort("balance")}>To pay{sortLabel("balance")}</button></th></tr>
            </thead>
            <tbody className="table-rows-3d">
              {rows.length === 0 && <tr><td colSpan={5} className="py-8 text-center text-muted-foreground">{search ? "Nothing matches your search." : "Nothing to pay. Thank you."}</td></tr>}
              {visibleRows.map((r) => <tr key={`${r.kind}-${r.id}`} className="border-t border-border/60">
                <td className="px-3 py-2"><span className="font-mono font-semibold text-gold">{r.document}</span><span className={`ml-1.5 rounded px-1 text-[10px] ${r.kind === "invoice" ? "bg-blue-500/10 text-blue-600" : "bg-violet-500/10 text-violet-600"}`}>{r.kind === "invoice" ? "Invoice" : "Proforma"}</span></td>
                <td className="max-w-[280px] px-3 py-2 text-muted-foreground"><ServiceLine docket={r.docket ?? r.document} service={r.service} className="block truncate" /><span className="block truncate text-[11px]">{r.title ?? ""}</span></td>
                <td className="px-3 py-2 font-mono">{r.due ?? "—"}{r.overdue > 0 && <span className="ml-1 rounded-full bg-red-500/15 px-1.5 text-[10px] text-red-600">{r.overdue} d late</span>}</td>
                <td className="px-3 py-2 text-right font-mono">{money(r.amount, r.currency)}</td>
                <td className="px-3 py-2 text-right font-mono font-semibold"><div>{money(r.balance, r.currency)}</div>{r.balance > 0.009 && <Button size="sm" className="mt-1 h-6 bg-gold px-2 text-[10px] text-black hover:bg-gold/90" onClick={() => setPaymentRow({ id: r.id, document: r.document, balance: r.balance, currency: r.currency, kind: r.kind })}>Pay / proof</Button>}</td>
              </tr>)}
            </tbody>
          </table>
        </TableCard>
      </div>
      {paymentRow && <ClientPaymentDialog row={paymentRow} details={paymentDetails} onClose={() => setPaymentRow(null)} onDone={() => setPaymentRow(null)} />}
    </div>
  )
}

function ClientPaymentDialog({ row, details, onClose, onDone }: { row: { id: number; document: string; balance: number; currency: string; kind: "invoice" | "proforma" }; details: PaymentDetails | null; onClose: () => void; onDone: () => void }) {
  const fileRef = useRef<HTMLInputElement>(null)
  const [uploading, setUploading] = useState(false)
  const [paying, setPaying] = useState(false)
  const [method, setMethod] = useState<"upi" | "razorpay">("upi")
  const copy = (value: string) => { navigator.clipboard?.writeText(value).then(() => toast.success("Copied")).catch(() => {}) }
  const upload = async (file: File) => { setUploading(true); try { const doc: any = await api.uploadDocument(file, "Payment Proof"); const id = doc.id ?? doc.document?.id; if (!id) throw new Error("Upload did not return a document."); await api.submitRenewalProof(row.id, id); toast.success("Payment proof uploaded."); onDone() } catch (e) { toast.error((e as Error).message) } finally { setUploading(false) } }
  const payWithRazorpay = async () => {
    setPaying(true)
    try {
      if (!window.Razorpay) await new Promise<void>((resolve, reject) => { const script = document.createElement("script"); script.src = "https://checkout.razorpay.com/v1/checkout.js"; script.onload = () => resolve(); script.onerror = () => reject(new Error("Razorpay Checkout could not be loaded.")); document.body.appendChild(script) })
      const order = await api.createRazorpayOrder(row.id)
      toast.info("Checkout total: ₹" + order.checkout_amount.toLocaleString("en-IN", { minimumFractionDigits: 2 }) + " (invoice ₹" + order.invoice_amount.toLocaleString("en-IN", { minimumFractionDigits: 2 }) + " + Razorpay fee ₹" + order.fee_amount.toLocaleString("en-IN", { minimumFractionDigits: 2 }) + ")")
      /*
      toast.info(\`Checkout total: ₹\${order.checkout_amount.toLocaleString("en-IN", { minimumFractionDigits: 2 })} (invoice ₹\${order.invoice_amount.toLocaleString("en-IN", { minimumFractionDigits: 2 })} + Razorpay fee ₹\${order.fee_amount.toLocaleString("en-IN", { minimumFractionDigits: 2 })})\`)
      */
      if (!window.Razorpay) throw new Error("Razorpay Checkout is unavailable.")
      const checkout = new window.Razorpay({ key: order.key_id, amount: order.amount_paise, currency: order.currency, name: order.name, description: order.description, order_id: order.order_id,
        handler: async (response) => { try { await api.verifyRazorpayPayment(response); toast.success("Payment received."); onDone() } catch (e) { toast.error((e as Error).message) } finally { setPaying(false) } },
        modal: { ondismiss: () => setPaying(false) } })
      checkout.open()
    } catch (e) { toast.error((e as Error).message); setPaying(false) }
  }
  const usdBank = details?.usd_bank
  const values: [string, string | null][] = row.currency === "USD"
    ? [["Account name", usdBank?.account_name ?? null], ["Bank", usdBank?.bank_name ?? null], ["Account number", usdBank?.account_number ?? null], ["SWIFT / BIC", usdBank?.swift ?? null], ["IBAN", usdBank?.iban ?? null], ["Branch", usdBank?.branch ?? null], ["Bank address", usdBank?.address ?? null], ["Reference to quote", row.document]]
    : [["Account name", details?.account_name ?? null], ["Bank", details?.bank_name ?? null], ["Account number", details?.account_number ?? null], ["IFSC", details?.ifsc ?? null], ["UPI ID", details?.upi_id ?? null]]
  const razorpayAvailable = row.currency === "INR" && Boolean(details?.razorpay_enabled && details.razorpay_configured)
  if (true) return <Dialog open onOpenChange={(open) => !open && onClose()}><DialogContent className="max-w-md"><DialogHeader><DialogTitle>Pay {row.document} · {money(row.balance, row.currency)}</DialogTitle></DialogHeader><div className="space-y-3 text-sm">
    <div className="grid grid-cols-2 gap-1 rounded-lg bg-muted p-1"><button className={"rounded-md px-3 py-2 text-xs " + (method === "upi" ? "bg-background font-semibold shadow" : "")} onClick={() => setMethod("upi")}><QrCode className="mr-1 inline h-3.5 w-3.5" />UPI / bank transfer</button><button disabled={!razorpayAvailable} className={"rounded-md px-3 py-2 text-xs disabled:opacity-40 " + (method === "razorpay" ? "bg-background font-semibold shadow" : "")} onClick={() => setMethod("razorpay")}>Pay with Razorpay</button></div>
    {method === "upi" ? <><div className="rounded-md border border-border">{values.filter(([, value]) => value).map(([label, value]) => <div key={label} className="flex items-center justify-between border-t border-border px-3 py-2 first:border-0"><span className="text-xs text-muted-foreground">{label}</span><button className="flex items-center gap-1 font-mono text-xs hover:text-gold" onClick={() => copy(value!)}>{value}<Copy className="h-3 w-3" /></button></div>)}</div>{details?.upi_id && row.currency === "INR" ? <UpiPayQr upiId={details.upi_id} payeeName={details.account_name} balance={row.balance} reference={row.document} /> : details?.upi_qr_url && <div className="flex justify-center rounded-md border border-border p-3"><img src={details.upi_qr_url} alt="UPI QR code" className="h-44 w-44 object-contain" /></div>}<p className="text-xs text-muted-foreground">{row.currency === "USD" ? "Pay by international wire (SWIFT) in US dollars; bank charges on your side are yours to bear so the full amount reaches us. Then upload the remittance advice so we can confirm it." : "After paying, upload the receipt or bank screenshot so we can confirm it."}</p><input ref={fileRef} type="file" accept=".pdf,.png,.jpg,.jpeg" className="hidden" onChange={(event) => { const file = event.target.files?.[0]; if (file) void upload(file) }} /><Button className="w-full bg-gold text-black hover:bg-gold/90" disabled={uploading} onClick={() => fileRef.current?.click()}>{uploading ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Upload className="mr-2 h-4 w-4" />}Upload payment proof</Button></> : <><div className="rounded-md border border-red-200 bg-red-50 p-3 text-xs leading-5 text-red-700"><AlertTriangle className="mr-1 inline h-4 w-4" />Razorpay typically charges around 2% + GST per transaction for domestic payment methods. GST applies to Razorpay's fee, not the payment amount. Exact rates may vary by plan, payment mode, or contract.</div><p className="text-xs text-muted-foreground">You will be redirected to Razorpay secure checkout. The invoice is updated only after the payment is verified.</p><Button className="w-full bg-gold text-black hover:bg-gold/90" disabled={paying} onClick={() => void payWithRazorpay()}>{paying ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : null}{paying ? "Opening checkout..." : "Pay securely with Razorpay"}</Button></>}
  </div></DialogContent></Dialog>
  return <Dialog open onOpenChange={(open) => !open && onClose()}><DialogContent className="max-w-md"><DialogHeader><DialogTitle>Pay {row.document} · {row.currency === "INR" ? "₹" : `${row.currency} `}{row.balance.toLocaleString("en-IN")}</DialogTitle></DialogHeader><div className="space-y-3 text-sm"><div className="rounded-md border border-border">{values.filter(([, value]) => value).map(([label, value]) => <div key={label} className="flex items-center justify-between border-t border-border px-3 py-2 first:border-0"><span className="text-xs text-muted-foreground">{label}</span><button className="flex items-center gap-1 font-mono text-xs hover:text-gold" onClick={() => copy(value!)}>{value}<Copy className="h-3 w-3" /></button></div>)}</div><p className="text-xs text-muted-foreground">After paying, upload the receipt or bank screenshot so we can confirm it.</p><input ref={fileRef} type="file" accept=".pdf,.png,.jpg,.jpeg" className="hidden" onChange={(event) => { const file = event.target.files?.[0]; if (file) void upload(file) }} /><Button className="w-full bg-gold text-black hover:bg-gold/90" disabled={uploading} onClick={() => fileRef.current?.click()}>{uploading ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <Upload className="mr-2 h-4 w-4" />}Upload payment proof</Button></div></DialogContent></Dialog>
}
