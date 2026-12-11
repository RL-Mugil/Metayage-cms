import { useEffect, useState } from "react"
import { toast } from "sonner"
import { Loader2 } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { TextField } from "@/components/ipo/party-fields"
import { api } from "@/lib/api-client"
import type { PatentInvoiceIn } from "@/lib/api-client"
import type { UsdPayment } from "@/lib/api-client"

const r2 = (n: number) => Math.round(n * 100) / 100
export const money = (n: number | string | null | undefined, cur?: string | null) => { try { return new Intl.NumberFormat("en-US", { style: "currency", currency: cur || "USD" }).format(Number(n ?? 0)) } catch { return `${cur} ${Number(n ?? 0).toFixed(2)}` } }
const MODES = ["Bank transfer", "Wire (SWIFT)", "UPI", "Cheque", "Cash", "Card", "Other"]
const today = () => new Date().toISOString().slice(0, 10)

/** Edit a USD quote or invoice: the same fields the INR form has, in dollars, with no GST. Changing the rate needs a reason. */
export function UsdEditDialog({ doc, forexPct, onClose, onSaved }: { doc: PatentInvoiceIn; forexPct: number; onClose: () => void; onSaved: () => void }) {
  const [f, setF] = useState({
    invoice_date: (doc.invoice_date ?? "").slice(0, 10), patent_office_fees: String(doc.patent_office_fees ?? 0), service_fees: String(doc.service_fees ?? 0),
    other_expenses: String(doc.other_expenses ?? 0), discount_percentage: String(doc.discount_percentage ?? 0), remarks: doc.remarks ?? "", client_reference: doc.client_reference ?? "",
    invention_title: doc.invention_title ?? "", first_inventor_name: doc.first_inventor_name ?? "", patent_office_application_number: doc.patent_office_application_number ?? "",
    additional_information: doc.additional_information ?? "", attorney_fees: String(doc.attorney_fees ?? ""), consultant_fees: String(doc.consultant_fees ?? ""), referral_fees: String(doc.referral_fees ?? ""),
  })
  const [rate, setRate] = useState(String(doc.exchange_rate ?? ""))
  const [reason, setReason] = useState("")
  const [saving, setSaving] = useState(false)
  const set = (k: keyof typeof f) => (v: string) => setF((s) => ({ ...s, [k]: v }))
  const pof = parseFloat(f.patent_office_fees) || 0, svc = parseFloat(f.service_fees) || 0, oth = parseFloat(f.other_expenses) || 0
  const net = svc - r2(svc * ((parseFloat(f.discount_percentage) || 0) / 100))
  const forex = r2((pof + net + oth) * (Number(doc.forex_charge_pct ?? forexPct) / 100))
  const total = r2(pof + net + oth + forex)
  const rateChanged = Number(rate) > 0 && Number(rate) !== Number(doc.exchange_rate ?? 0)
  const num = (v: string) => (v.trim() === "" ? null : Number(v))

  const save = async () => {
    if (rateChanged && reason.trim().length < 3) { toast.error("Give a reason for changing the exchange rate."); return }
    setSaving(true)
    try {
      await api.updatePatentInvoiceIn(doc.id, {
        invoice_date: f.invoice_date, patent_office_fees: pof, service_fees: svc, other_expenses: oth, discount_percentage: parseFloat(f.discount_percentage) || 0,
        remarks: f.remarks || null, client_reference: f.client_reference || null, invention_title: f.invention_title || null, first_inventor_name: f.first_inventor_name || null,
        patent_office_application_number: f.patent_office_application_number || null, additional_information: f.additional_information || null,
        attorney_fees: num(f.attorney_fees), consultant_fees: num(f.consultant_fees), referral_fees: num(f.referral_fees),
        ...(rateChanged ? { exchange_rate: Number(rate), rate_override_reason: reason.trim() } : {}),
      } as unknown as Partial<PatentInvoiceIn>)
      toast.success("Saved.")
      onSaved()
    } catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
        <DialogHeader><DialogTitle>Edit {doc.type === "quote" ? "quotation" : "invoice"} {doc.invoice_uin ?? doc.docket_number}</DialogTitle>
          <DialogDescription>{doc.client_name ?? doc.client?.company_name} · {doc.status}. Amounts are in USD; there is no GST on an export of services.</DialogDescription></DialogHeader>
        <div className="grid grid-cols-2 gap-3">
          <TextField label="Date" type="date" value={f.invoice_date} onChange={set("invoice_date")} />
          <TextField label="Client reference" value={f.client_reference} onChange={set("client_reference")} />
          <TextField label="Official fee (USD)" type="number" value={f.patent_office_fees} onChange={set("patent_office_fees")} />
          <TextField label="Professional fee (USD)" type="number" value={f.service_fees} onChange={set("service_fees")} />
          <TextField label="Other expenses (USD)" type="number" value={f.other_expenses} onChange={set("other_expenses")} />
          <TextField label="Discount on professional fee (%)" type="number" value={f.discount_percentage} onChange={set("discount_percentage")} />
          <TextField label="Invention title" value={f.invention_title} onChange={set("invention_title")} />
          <TextField label="First inventor" value={f.first_inventor_name} onChange={set("first_inventor_name")} />
          <TextField label="Application number" value={f.patent_office_application_number} onChange={set("patent_office_application_number")} />
          <TextField label="Additional information" value={f.additional_information} onChange={set("additional_information")} />
          <TextField label="Remarks" value={f.remarks} onChange={set("remarks")} />
          <div />
          <TextField label="Attorney fees (internal)" type="number" value={f.attorney_fees} onChange={set("attorney_fees")} />
          <TextField label="Consultant fees (internal)" type="number" value={f.consultant_fees} onChange={set("consultant_fees")} />
          <TextField label="Referral fees (internal)" type="number" value={f.referral_fees} onChange={set("referral_fees")} />
          <div />
          <TextField label="Exchange rate (INR per USD)" type="number" value={rate} onChange={setRate} />
          {rateChanged ? <TextField label="Reason for changing the rate" value={reason} onChange={setReason} /> : <p className="self-end text-xs text-muted-foreground">Frozen at {doc.rate_date ?? "issue"}; change it only by agreement with the client.</p>}
        </div>
        <p className="text-sm">Forex charge {money(forex, "USD")} · <b>Total {money(total, "USD")}</b> · about ₹{(total * (Number(rate) || 0)).toLocaleString("en-IN", { maximumFractionDigits: 0 })}</p>
        <div className="flex justify-end gap-2">
          <Button variant="outline" disabled={saving} onClick={onClose}>Cancel</Button>
          <Button disabled={saving} onClick={save}>{saving && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Save</Button>
        </div>
      </DialogContent>
    </Dialog>
  )
}

/** Mark a USD invoice paid, in part or in full, with the rate the bank credited, bank charges and the FIRC/BRC details. */
export function UsdPayDialog({ doc, onClose, onDone }: { doc: PatentInvoiceIn; onClose: () => void; onDone: () => void }) {
  const balance = Number(doc.balance_due ?? 0)
  const [f, setF] = useState({ amount: String(balance), date: today(), mode: "Wire (SWIFT)", reference: "", receipt_rate: "", bank_charges: "", firc_number: "", firc_date: "", remittance_reference: "" })
  const [saving, setSaving] = useState(false)
  const set = (k: keyof typeof f) => (v: string) => setF((s) => ({ ...s, [k]: v }))
  const amount = parseFloat(f.amount) || 0
  const save = async () => {
    if (amount <= 0 || amount - balance > 0.009) { toast.error(`Enter an amount up to ${money(balance, doc.currency)}.`); return }
    setSaving(true)
    try {
      await api.markInvoicePaid(doc.id, {
        amount, date: f.date, mode: f.mode, ...(f.reference ? { reference: f.reference } : {}), ...(f.receipt_rate ? { receipt_rate: Number(f.receipt_rate) } : {}),
        ...(f.bank_charges ? { bank_charges: Number(f.bank_charges) } : {}), ...(f.firc_number ? { firc_number: f.firc_number } : {}), ...(f.firc_date ? { firc_date: f.firc_date } : {}),
        ...(f.remittance_reference ? { remittance_reference: f.remittance_reference } : {}),
      } as Parameters<typeof api.markInvoicePaid>[1])
      toast.success(amount >= balance - 0.009 ? "Marked as paid." : "Part payment recorded.")
      onDone()
    } catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-lg">
        <DialogHeader><DialogTitle>Mark {doc.invoice_uin ?? doc.docket_number} as paid</DialogTitle>
          <DialogDescription>Balance due {money(balance, doc.currency)}. Enter a smaller amount for a part payment.</DialogDescription></DialogHeader>
        <div className="grid grid-cols-2 gap-3">
          <TextField label={`Amount received (${doc.currency})`} type="number" value={f.amount} onChange={set("amount")} />
          <TextField label="Date received" type="date" value={f.date} onChange={set("date")} />
          <label className="text-xs">Mode<select className="mt-1 h-9 w-full rounded-md border border-border bg-background px-2 text-sm" value={f.mode} onChange={(e) => set("mode")(e.target.value)}>{MODES.map((m) => <option key={m}>{m}</option>)}</select></label>
          <TextField label="Reference" value={f.reference} onChange={set("reference")} />
          <TextField label="Rate the bank credited (INR per USD)" type="number" value={f.receipt_rate} onChange={set("receipt_rate")} />
          <TextField label="Bank charges deducted (USD)" type="number" value={f.bank_charges} onChange={set("bank_charges")} />
          <TextField label="FIRC / BRC number" value={f.firc_number} onChange={set("firc_number")} />
          <TextField label="FIRC / BRC date" type="date" value={f.firc_date} onChange={set("firc_date")} />
          <TextField label="Remittance reference" value={f.remittance_reference} onChange={set("remittance_reference")} />
        </div>
        <div className="flex justify-end gap-2">
          <Button variant="outline" disabled={saving} onClick={onClose}>Cancel</Button>
          <Button disabled={saving} onClick={save}>{saving && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Record payment</Button>
        </div>
      </DialogContent>
    </Dialog>
  )
}

/** The payments on a document: correct the FIRC details, or reverse a payment that was entered by mistake or bounced. */
export function UsdPaymentsDialog({ doc, canPay, onClose, onChanged }: { doc: PatentInvoiceIn; canPay: boolean; onClose: () => void; onChanged: () => void }) {
  const [rows, setRows] = useState<UsdPayment[] | null>(null)
  const [reversing, setReversing] = useState<number | null>(null)
  const [reason, setReason] = useState("")
  const [fircFor, setFircFor] = useState<number | null>(null)
  const [firc, setFirc] = useState({ firc_number: "", firc_date: "" })
  const load = () => api.getUsdPayments(doc.id).then(setRows).catch((e) => { toast.error((e as Error).message); setRows([]) })
  useEffect(() => { void load() }, [doc.id])
  const reverse = async (id: number) => {
    if (reason.trim().length < 5) { toast.error("Give a reason of at least 5 characters."); return }
    try { await api.reversePayment(id, reason.trim()); toast.success("Payment reversed."); setReversing(null); setReason(""); await load(); onChanged() } catch (e) { toast.error((e as Error).message) }
  }
  const saveFirc = async (id: number) => {
    if (!firc.firc_number || !firc.firc_date) { toast.error("Enter the FIRC number and date."); return }
    try { await api.updateUsdFirc(id, firc); toast.success("FIRC saved."); setFircFor(null); await load() } catch (e) { toast.error((e as Error).message) }
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-2xl">
        <DialogHeader><DialogTitle>Payments on {doc.invoice_uin ?? doc.docket_number}</DialogTitle>
          <DialogDescription>Total {money(doc.invoice_amount, doc.currency)} · balance {money(doc.balance_due, doc.currency)}</DialogDescription></DialogHeader>
        {rows === null ? <Loader2 className="mx-auto h-5 w-5 animate-spin" /> : rows.length === 0 ? <p className="py-4 text-center text-sm text-muted-foreground">No payments yet.</p> : (
          <div className="space-y-2">
            {rows.map((p) => (
              <div key={p.id} className={`rounded-md border border-border p-3 text-sm ${p.voided_at ? "opacity-60" : ""}`}>
                <div className={`flex flex-wrap items-center gap-x-4 gap-y-1 ${p.voided_at ? "line-through" : ""}`}>
                  <b>{money(p.amount, p.currency)}</b><span>{p.payment_date}</span><span>{p.payment_mode}</span>
                  <span>rate {Number(p.exchange_rate).toFixed(2)}</span>{p.bank_charges ? <span>charges {money(p.bank_charges, p.currency)}</span> : null}
                  {p.firc_number ? <span>FIRC {p.firc_number} ({p.firc_date})</span> : <span className="text-amber-600">no FIRC yet</span>}
                </div>
                {p.voided_at ? <p className="mt-1 text-xs text-destructive">Reversed: {p.void_reason}</p> : (
                  <div className="mt-2 flex flex-wrap items-center gap-2">
                    <Button size="sm" variant="outline" className="h-7 text-xs" onClick={() => { setFircFor(p.id); setFirc({ firc_number: p.firc_number ?? "", firc_date: p.firc_date ?? "" }) }}>Edit FIRC</Button>
                    {canPay && <Button size="sm" variant="outline" className="h-7 text-xs text-destructive" onClick={() => { setReversing(p.id); setReason("") }}>Reverse payment</Button>}
                  </div>
                )}
                {fircFor === p.id && (
                  <div className="mt-2 grid grid-cols-3 items-end gap-2">
                    <TextField label="FIRC / BRC number" value={firc.firc_number} onChange={(v) => setFirc((s) => ({ ...s, firc_number: v }))} />
                    <TextField label="Date" type="date" value={firc.firc_date} onChange={(v) => setFirc((s) => ({ ...s, firc_date: v }))} />
                    <Button size="sm" onClick={() => saveFirc(p.id)}>Save FIRC</Button>
                  </div>
                )}
                {reversing === p.id && (
                  <div className="mt-2 grid grid-cols-[1fr_auto] items-end gap-2">
                    <TextField label="Why is this payment being reversed?" value={reason} onChange={setReason} />
                    <Button size="sm" variant="destructive" onClick={() => reverse(p.id)}>Confirm reversal</Button>
                  </div>
                )}
              </div>
            ))}
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}
