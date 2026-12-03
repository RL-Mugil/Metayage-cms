import { useEffect, useRef, useState } from "react"
import { toast } from "sonner"
import { Loader2 } from "lucide-react"
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card"
import { Button } from "@/components/ui/button"
import { api, type PaymentDetails } from "@/lib/api-client"

type PaymentTextKey = "account_name" | "bank_name" | "account_number" | "ifsc" | "swift" | "branch" | "upi_id" | "note"
const FIELDS: { key: PaymentTextKey; label: string; placeholder?: string }[] = [
  { key: "account_name", label: "Account name" },
  { key: "bank_name", label: "Bank" },
  { key: "account_number", label: "Account number" },
  { key: "ifsc", label: "IFSC" },
  { key: "swift", label: "SWIFT (foreign clients)" },
  { key: "branch", label: "Branch" },
  { key: "upi_id", label: "UPI ID", placeholder: "firm@bank" },
  { key: "note", label: "Note shown to clients", placeholder: "e.g. Add the invoice number as the payment reference" },
]

/** The bank / UPI details clients see when they press Pay on an invoice. */
export function PaymentDetailsCard() {
  const [values, setValues] = useState<PaymentDetails | null>(null)
  const [saving, setSaving] = useState(false)
  const [uploadingQr, setUploadingQr] = useState(false)
  const qrRef = useRef<HTMLInputElement>(null)

  useEffect(() => { api.getPaymentDetails().then(setValues).catch(() => setValues(null)) }, [])

  const save = async () => {
    if (!values) return
    setSaving(true)
    try { setValues(await api.updatePaymentDetails(values)); toast.success("Payment details saved") }
    catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }

  const uploadQr = async (file: File) => {
    setUploadingQr(true)
    try { setValues(await api.uploadPaymentQr(file)); toast.success("UPI QR updated") }
    catch (e) { toast.error((e as Error).message) } finally { setUploadingQr(false) }
  }

  return (
    <Card className="border-border">
      <CardHeader>
        <CardTitle className="font-display text-base">Client payment details</CardTitle>
        <p className="text-xs text-muted-foreground">Shown to clients in the portal when they pay an invoice, with copy buttons and a UPI link.</p>
      </CardHeader>
      <CardContent>
        {!values ? <Loader2 className="h-4 w-4 animate-spin text-gold" /> : (
          <div className="grid gap-3 sm:grid-cols-2">
            {FIELDS.map((f) => (
              <label key={f.key} className={`text-xs ${f.key === "note" ? "sm:col-span-2" : ""}`}>
                <span className="text-muted-foreground">{f.label}</span>
                <input value={values[f.key] ?? ""} placeholder={f.placeholder} onChange={(e) => setValues({ ...values, [f.key]: e.target.value || null })}
                  className="mt-1 h-8 w-full rounded-md border border-border bg-background px-2 text-sm focus:outline-none focus:ring-1 focus:ring-gold" />
              </label>
            ))}
            <div className="rounded-lg border border-border p-3 sm:col-span-2">
              <p className="text-xs font-semibold">UPI QR code</p>
              <p className="mt-1 text-[11px] text-muted-foreground">Clients can scan this QR before uploading their payment proof.</p>
              <div className="mt-2 flex items-center gap-3">
                {values.upi_qr_url && <img src={values.upi_qr_url} alt="UPI QR" className="h-24 w-24 rounded border object-contain" />}
                <input ref={qrRef} type="file" accept=".png,.jpg,.jpeg,.webp" className="hidden" onChange={(e) => { const file = e.target.files?.[0]; if (file) void uploadQr(file) }} />
                <Button variant="outline" size="sm" onClick={() => qrRef.current?.click()} disabled={uploadingQr}>{uploadingQr && <Loader2 className="mr-2 h-3 w-3 animate-spin" />}Upload UPI QR</Button>
              </div>
            </div>
            <div className="rounded-lg border border-border p-3 sm:col-span-2">
              <p className="text-xs font-semibold">Razorpay Checkout</p>
              <p className="mt-1 text-[11px] text-muted-foreground">Only the public Key ID is exposed to clients. Secrets are encrypted and never returned to the browser.</p>
              <div className="mt-3 grid gap-3 sm:grid-cols-2">
                <label className="text-xs"><span className="text-muted-foreground">Enable Razorpay</span><select value={values.razorpay_enabled ? "yes" : "no"} onChange={(e) => setValues({ ...values, razorpay_enabled: e.target.value === "yes" })} className="mt-1 h-8 w-full rounded-md border border-border bg-background px-2 text-sm"><option value="no">Disabled</option><option value="yes">Enabled</option></select></label>
                <label className="text-xs"><span className="text-muted-foreground">Mode</span><select value={values.razorpay_mode} onChange={(e) => setValues({ ...values, razorpay_mode: e.target.value as "test" | "live" })} className="mt-1 h-8 w-full rounded-md border border-border bg-background px-2 text-sm"><option value="test">Test</option><option value="live">Live</option></select></label>
                <label className="text-xs"><span className="text-muted-foreground">Key ID</span><input value={values.razorpay_key_id ?? ""} onChange={(e) => setValues({ ...values, razorpay_key_id: e.target.value || null })} className="mt-1 h-8 w-full rounded-md border border-border bg-background px-2 text-sm" placeholder="rzp_test_..." /></label>
                <label className="text-xs"><span className="text-muted-foreground">Key secret</span><input type="password" value={values.razorpay_key_secret ?? ""} onChange={(e) => setValues({ ...values, razorpay_key_secret: e.target.value || null })} className="mt-1 h-8 w-full rounded-md border border-border bg-background px-2 text-sm" placeholder={values.razorpay_configured ? "Saved — leave blank to keep" : "Enter secret"} /></label>
                <label className="text-xs sm:col-span-2"><span className="text-muted-foreground">Webhook secret</span><input type="password" value={values.razorpay_webhook_secret ?? ""} onChange={(e) => setValues({ ...values, razorpay_webhook_secret: e.target.value || null })} className="mt-1 h-8 w-full rounded-md border border-border bg-background px-2 text-sm" placeholder="Set the same secret in Razorpay Webhooks" /></label>
              </div>
            </div>
            <div className="sm:col-span-2">
              <Button onClick={save} disabled={saving} className="bg-gold text-black hover:bg-gold/90">{saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Save payment details</Button>
            </div>
          </div>
        )}
      </CardContent>
    </Card>
  )
}
