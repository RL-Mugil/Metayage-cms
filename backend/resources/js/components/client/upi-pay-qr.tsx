import { useState } from "react"
import { QRCodeSVG } from "qrcode.react"
import { Smartphone } from "lucide-react"

type Choice = "half" | "full" | "custom"

/** Builds a UPI deep link (NPCI spec). The amount is fixed so the payer's app cannot change it by accident. */
export function buildUpiUri(opts: { upiId: string; payeeName?: string | null; amount: number; note: string }): string {
  const params = new URLSearchParams({ pa: opts.upiId, cu: "INR", am: opts.amount.toFixed(2), tn: opts.note })
  if (opts.payeeName) params.set("pn", opts.payeeName)
  return `upi://pay?${params.toString().replace(/\+/g, "%20")}`
}

const inr = (n: number) => "₹" + n.toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 })

/**
 * Dynamic UPI QR for an outstanding balance. The payer picks 50% (advance), the full amount, or types a
 * custom flat amount (up to the balance), and the QR is regenerated with that amount. INR only: UPI cannot
 * carry foreign currency, so callers must not render it for other currencies.
 */
export function UpiPayQr({ upiId, payeeName, balance, reference, showAppLink = false }: { upiId: string; payeeName?: string | null; balance: number; reference: string; showAppLink?: boolean }) {
  const [choice, setChoice] = useState<Choice>("full")
  const [custom, setCustom] = useState("")
  if (!(balance > 0)) return null
  // Round the half to paise, and let the full option carry the remaining paise so nothing is lost to rounding.
  const half = Math.round(balance * 50) / 100
  const customValue = Math.round(parseFloat(custom) * 100) / 100
  const customError = choice !== "custom" ? null
    : custom.trim() === "" || !Number.isFinite(customValue) ? "Enter an amount."
    : customValue < 1 ? "Minimum is ₹1.00."
    : customValue > balance ? `Cannot exceed the outstanding ${inr(balance)}.`
    : null
  const amount = choice === "half" ? half : choice === "full" ? balance : customValue
  const note = choice === "half" ? `${reference} 50%` : choice === "custom" ? `${reference} part` : reference
  const uri = customError ? null : buildUpiUri({ upiId, payeeName, amount, note })
  const options: { key: Choice; label: string; value: string }[] = [
    { key: "half", label: "Pay 50%", value: inr(half) },
    { key: "full", label: "Pay full", value: inr(balance) },
    { key: "custom", label: "Custom", value: choice === "custom" && !customError ? inr(customValue) : "Enter amount" },
  ]
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-3 gap-2">
        {options.map((o) => (
          <button key={o.key} type="button" onClick={() => setChoice(o.key)} aria-pressed={choice === o.key}
            className={"rounded-md border px-2 py-2 text-left text-xs " + (choice === o.key ? "border-gold bg-gold/10 font-semibold" : "border-border text-muted-foreground hover:bg-muted")}>
            <span className="block">{o.label}</span>
            <span className="font-mono text-[13px]">{o.value}</span>
          </button>
        ))}
      </div>
      {choice === "custom" && (
        <div>
          <div className="flex items-center gap-2 rounded-md border border-border px-3 py-2 focus-within:border-gold">
            <span className="text-sm text-muted-foreground">₹</span>
            <input autoFocus type="number" inputMode="decimal" min="1" max={balance} step="0.01" value={custom} onChange={(e) => setCustom(e.target.value)} placeholder="Amount to pay now" aria-label="Custom amount in rupees" className="w-full bg-transparent font-mono text-sm outline-none" />
          </div>
          {customError && custom.trim() !== "" && <p className="mt-1 text-xs text-red-600">{customError}</p>}
        </div>
      )}
      <div className="flex flex-col items-center gap-2 rounded-md border border-border p-3">
        {uri ? <>
          <div className="rounded dark:bg-white dark:p-2"><QRCodeSVG value={uri} size={188} level="H" bgColor="transparent" fgColor="#0f172a" imageSettings={{ src: "/favicon.png", width: 40, height: 40, excavate: true }} /></div>
          <p className="text-xs text-muted-foreground">Scan with any UPI app to pay <span className="font-mono font-semibold text-foreground">{inr(amount)}</span></p>
        </> : <p className="py-16 text-xs text-muted-foreground">Enter an amount to generate the QR.</p>}
      </div>
      {showAppLink && uri && <a href={uri} className="flex items-center justify-center gap-2 rounded-md border border-gold/40 py-2 text-xs font-medium text-gold hover:bg-gold/10"><Smartphone className="h-4 w-4" /> Pay {inr(amount)} with a UPI app (on your phone)</a>}
    </div>
  )
}
