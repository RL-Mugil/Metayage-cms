import { useState } from "react"
import { usePage } from "@inertiajs/react"
import { toast } from "sonner"
import { Loader2, Hourglass } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card"
import { api } from "@/lib/api-client"

type Field = "extension_monthly" | "restoration" | "additional_restoration"
type Mode = "efiling" | "physical"
type Tier = "tier_a" | "tier_b"
type Fees = { mode: Mode } & Record<Tier, Record<Mode, Record<Field, number | null>>>

const EMPTY = { extension_monthly: null, restoration: null, additional_restoration: null }
const DEFAULT: Fees = { mode: "efiling", tier_a: { efiling: { ...EMPTY }, physical: { ...EMPTY } }, tier_b: { efiling: { ...EMPTY }, physical: { ...EMPTY } } }

const FIELDS: { key: Field; label: string; hint: string }[] = [
  { key: "extension_monthly", label: "Form 4 extension, per month", hint: "First Schedule item 4(i), rule 80(1A)" },
  { key: "restoration", label: "Form 15 restoration", hint: "item 21, section 60" },
  { key: "additional_restoration", label: "Additional restoration fee", hint: "item 22, section 61(3) and rule 86(1): confirm before use" },
]

/** Settings → Finance → Renewal late fees. Amounts the renewal Deadlines tab shows once a fee is overdue. */
export function RenewalLateFeesCard() {
  const { props } = usePage<{ systemSettings?: { renewal_late_fees?: Fees | null } }>()
  const [fees, setFees] = useState<Fees>(() => ({ ...DEFAULT, ...(props.systemSettings?.renewal_late_fees ?? {}) }))
  const [saving, setSaving] = useState(false)

  const set = (tier: Tier, mode: Mode, field: Field, value: string) =>
    setFees((current) => ({ ...current, [tier]: { ...current[tier], [mode]: { ...current[tier][mode], [field]: value === "" ? null : Number(value) } } }))

  const save = async () => {
    setSaving(true)
    try {
      setFees(await api.request<Fees>("/settings/renewal-late-fees", { method: "PUT", body: JSON.stringify(fees) }))
      toast.success("Renewal late fees saved")
    } catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-base"><Hourglass className="h-4 w-4 text-gold" />Renewal late fees (India)</CardTitle>
        <CardDescription>
          Official fees in INR from the First Schedule of the Patents Rules. Tier A is a natural person, startup, small entity or educational institution; Tier B is everyone else.
          The renewal Deadlines tab shows these once a fee is overdue.
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4 text-sm">
        <label className="flex items-center gap-2">
          <span className="font-medium">Filing mode used for the estimate</span>
          <select className="h-8 rounded-md border border-border bg-background px-2 text-xs" value={fees.mode} onChange={(e) => setFees({ ...fees, mode: e.target.value as Mode })}>
            <option value="efiling">E-filing</option><option value="physical">Physical filing</option>
          </select>
        </label>
        {(["tier_a", "tier_b"] as Tier[]).map((tier) => (
          <div key={tier} className="rounded-md border border-border p-3">
            <p className="mb-2 text-xs font-semibold uppercase text-muted-foreground">{tier === "tier_a" ? "Tier A: natural person / startup / small entity / educational" : "Tier B: all others"}</p>
            <div className="grid gap-3 sm:grid-cols-3">
              {FIELDS.map((f) => (
                <div key={f.key}>
                  <label className="mb-1 block text-xs font-medium">{f.label}</label>
                  {(["efiling", "physical"] as Mode[]).map((mode) => (
                    <div key={mode} className="mb-1 flex items-center gap-2">
                      <span className="w-14 text-[10px] text-muted-foreground">{mode === "efiling" ? "E-filing" : "Physical"}</span>
                      <input type="number" min={0} className="h-8 w-full rounded-md border border-border bg-background px-2 text-xs" value={fees[tier][mode][f.key] ?? ""}
                        onChange={(e) => set(tier, mode, f.key, e.target.value)} aria-label={`${f.label} ${mode}`} />
                    </div>
                  ))}
                  <p className="text-[10px] text-muted-foreground">{f.hint}</p>
                </div>
              ))}
            </div>
          </div>
        ))}
        <Button size="sm" disabled={saving} onClick={save}>{saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}Save late fees</Button>
      </CardContent>
    </Card>
  )
}
