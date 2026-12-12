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
