import { useCallback, useEffect, useMemo, useState } from "react"
import { usePage } from "@inertiajs/react"
import { toast } from "sonner"
import { Loader2, TriangleAlert } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { Textarea } from "@/components/ui/textarea"
import { TextField, Field } from "@/components/ipo/party-fields"
import { SearchCombobox } from "@/components/search-combobox"
import { ClientCombobox, ComboInput, selectCls, type ClientPick } from "@/components/finance/document-pickers"
import { api } from "@/lib/api-client"
import type { DocumentPrefill, PatentInvoiceIn } from "@/lib/api-client"

const r2 = (n: number) => Math.round(n * 100) / 100
const usd = (n: number) => new Intl.NumberFormat("en-US", { style: "currency", currency: "USD" }).format(n)
const inr = (n: number) => new Intl.NumberFormat("en-IN", { style: "currency", currency: "INR", maximumFractionDigits: 0 }).format(n)
const TERMS = ["Due on sight", "50% advance"]
const todayIst = () => new Date(Date.now() + 5.5 * 3600_000).toISOString().slice(0, 10)

interface Staff { id: number; name: string }
interface CodeItem { code: string; label: string }

const BLANK = {
  type: "quote" as "quote" | "invoice", invoice_date: todayIst(), entered_by_id: "", client_reference: "", patent_office_code: "", invention_number: "", first_inventor_name: "", invention_title: "",
  patent_office_application_number: "", service_code: "", service_code_2: "", service_code_3: "", additional_information: "", patent_office_fees: "", service_fees: "", other_expenses: "0",
  discount_amount: "0", circle: "", client_manager_id: "", remarks: "", terms: "Due on sight", terms_other: "", payment_days: "",
}

/**
 * The firm's InvoiceTrakUSD form, as one form for a new USD quotation / invoice, an edit, and the one-tap on Projects.
 * Choosing a client fills what is known about the client; choosing a case fills the case, its inventors, the last quote's fees and
 * the rate. Everything stays editable. A stale or missing rate warns; it never blocks (a missing one asks for a rate typed by hand).
 */
export function UsdDocumentForm({ doc, presetClientId, presetProjectId, presetType, onClose, onSaved }: {
  doc?: PatentInvoiceIn | null; presetClientId?: number | null; presetProjectId?: number | null; presetType?: "invoice" | "quote"
  onClose: () => void; onSaved: (doc: PatentInvoiceIn) => void
}) {
  const editing = !!doc
  const sys = (usePage().props as unknown as { systemSettings?: { dropdown_service_codes?: CodeItem[] } }).systemSettings
  const codes = useMemo(() => (sys?.dropdown_service_codes ?? []).map((c) => ({ value: c.code, hint: c.label })), [sys])
  const [staff, setStaff] = useState<Staff[]>([])
  const [client, setClient] = useState<ClientPick | null>(null)
  const [pre, setPre] = useState<DocumentPrefill | null>(null)
  const [projectId, setProjectId] = useState("")
  const [f, setF] = useState(() => ({ ...BLANK, type: presetType ?? BLANK.type }))
  const [loading, setLoading] = useState(false)
  const [saving, setSaving] = useState(false)
  const [changeRate, setChangeRate] = useState(false)
  const [rate, setRate] = useState("")
  const [reason, setReason] = useState("")
  const set = (k: keyof typeof BLANK) => (v: string) => setF((s) => ({ ...s, [k]: v }))

  useEffect(() => { api.getStaffPickerUsers().then((u) => setStaff(u.map((x) => ({ id: x.id, name: x.name })))).catch(() => setStaff([])) }, [])

  const termsFor = (t: string | null | undefined) => {
    const v = (t ?? "").trim()
    return !v ? { terms: "Due on sight", terms_other: "", payment_days: "" } : TERMS.includes(v) ? { terms: v, terms_other: "", payment_days: "" } : { terms: "Other", terms_other: v, payment_days: (v.match(/(\d+)\s*days?/i)?.[1]) ?? "" }
  }

  /** Apply what the server knows. `fresh` replaces what is typed (a new client or case was chosen); otherwise only empty boxes are filled. */
  const apply = useCallback((p: DocumentPrefill, fresh: { client?: boolean; case?: boolean }) => {
    setPre(p)
    setF((s) => {
      const n = { ...s }
      const fill = (k: keyof typeof BLANK, v: string | number | null | undefined, force: boolean) => { if (v !== null && v !== undefined && v !== "" && (force || !n[k])) (n as Record<string, string>)[k] = String(v) }
      fill("entered_by_id", p.entered_by.id, false)
      if (fresh.client) Object.assign(n, termsFor(p.client.payment_terms))
      fill("circle", p.client.circle, !!fresh.client)
      fill("client_manager_id", p.client.account_manager_id, !!fresh.client)
      const c = p.case
      if (c) {
        fill("invention_number", c.invention_number, !!fresh.case); fill("patent_office_code", c.patent_office_code, !!fresh.case); fill("service_code", c.service_code, !!fresh.case)
        fill("invention_title", c.title, !!fresh.case); fill("first_inventor_name", c.first_inventor, !!fresh.case); fill("patent_office_application_number", c.application_number, !!fresh.case)
        fill("circle", c.circle, !!fresh.case); fill("client_manager_id", c.client_manager_id, !!fresh.case); fill("client_reference", c.client_reference, !!fresh.case)
        if (c.fees && fresh.case) {
          n.patent_office_fees = String(c.fees.patent_office_fees); n.service_fees = String(c.fees.service_fees); n.other_expenses = String(c.fees.other_expenses)
          n.discount_amount = String(r2(c.fees.service_fees * c.fees.discount_percentage / 100))
        }
      }
      return n
    })
  }, [])

  // Opening for a case (Projects one-tap) or for an existing document: load everything now.
  useEffect(() => {
    const cid = doc?.client_id ?? presetClientId
    if (!cid) return
    const pid = doc?.project_id ?? presetProjectId ?? null
    setLoading(true)
    api.getDocumentPrefill(cid, pid, doc?.type ?? presetType ?? "quote").then((p) => {
      setClient({ id: p.client.id, code: p.client.code, name: p.client.name })
      setProjectId(pid ? String(pid) : "")
      if (doc) { setPre(p) } else { apply(p, { client: true, case: true }) }
    }).catch((e) => toast.error((e as Error).message)).finally(() => setLoading(false))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  useEffect(() => {
    if (!doc) return
    setF({
      type: doc.type as "quote" | "invoice", invoice_date: (doc.invoice_date ?? "").slice(0, 10), entered_by_id: doc.entered_by_id ? String(doc.entered_by_id) : "", client_reference: doc.client_reference ?? "",
      patent_office_code: doc.patent_office_code ?? "", invention_number: doc.invention_number ?? "", first_inventor_name: doc.first_inventor_name ?? "", invention_title: doc.invention_title ?? "",
      patent_office_application_number: doc.patent_office_application_number ?? "", service_code: doc.service_code ?? "", service_code_2: doc.service_code_2 ?? "", service_code_3: doc.service_code_3 ?? "",
      additional_information: doc.additional_information ?? "", patent_office_fees: String(doc.patent_office_fees ?? 0), service_fees: String(doc.service_fees ?? 0), other_expenses: String(doc.other_expenses ?? 0),
      discount_amount: String(doc.discount_amount ?? 0), circle: doc.circle ?? "", client_manager_id: doc.client_manager_id ? String(doc.client_manager_id) : "", remarks: doc.remarks ?? "",
      ...termsFor(doc.payment_terms), payment_days: doc.payment_days != null ? String(doc.payment_days) : "",
    })
    setRate(String(doc.exchange_rate ?? ""))
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [doc?.id])

  const pickClient = (c: ClientPick) => {
    setClient(c); setProjectId(""); setLoading(true)
    api.getDocumentPrefill(c.id, null, f.type).then((p) => apply(p, { client: true })).catch((e) => toast.error((e as Error).message)).finally(() => setLoading(false))
  }
  const pickCase = (id: string) => {
    setProjectId(id)
    if (!id || !client) return
    setLoading(true)
    api.getDocumentPrefill(client.id, Number(id), f.type).then((p) => apply(p, { case: true })).catch((e) => toast.error((e as Error).message)).finally(() => setLoading(false))
  }

  const pof = parseFloat(f.patent_office_fees) || 0, svc = parseFloat(f.service_fees) || 0, oth = parseFloat(f.other_expenses) || 0
  const disc = Math.min(Math.max(parseFloat(f.discount_amount) || 0, 0), svc)
  const pct = Number(doc?.forex_charge_pct ?? pre?.defaults.forex_charge_pct ?? 0)
  const forex = r2((pof + (svc - disc) + oth) * (pct / 100))
  const total = r2(pof + (svc - disc) + oth + forex)
  const liveRate = pre?.rate ?? null
  const frozen = editing ? Number(doc?.exchange_rate ?? 0) : 0
  const noRate = !editing && !liveRate
  const manual = changeRate || noRate
  const usedRate = manual ? parseFloat(rate) || 0 : editing ? frozen : liveRate?.rate ?? 0
  const termsText = f.terms === "Other" ? f.terms_other.trim() : f.terms
  const ready = (editing || (!!projectId && !!client && f.circle !== "")) && !!f.invoice_date && f.patent_office_fees !== "" && f.service_fees !== "" && (!manual || (usedRate > 0 && reason.trim().length >= 3))
  const staffOpts = staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)
  const inventorOpts = (pre?.inventors ?? []).map((i) => ({ value: i.full_name }))

  const payload = () => ({
    invoice_date: f.invoice_date, entered_by_id: f.entered_by_id ? Number(f.entered_by_id) : null, client_reference: f.client_reference || null, patent_office_code: f.patent_office_code || null,
    invention_number: f.invention_number || null, first_inventor_name: f.first_inventor_name || null, invention_title: f.invention_title || null,
    patent_office_application_number: f.patent_office_application_number || null, service_code: f.service_code || null, service_code_2: f.service_code_2 || null, service_code_3: f.service_code_3 || null,
    additional_information: f.additional_information || null, patent_office_fees: pof, service_fees: svc, other_expenses: oth, discount_amount: disc, circle: f.circle || null,
    client_manager_id: f.client_manager_id ? Number(f.client_manager_id) : null, remarks: f.remarks || null, payment_terms: termsText || null,
    payment_days: f.terms === "Other" && f.payment_days !== "" ? Number(f.payment_days) : (f.terms === "Other" ? null : 0),
    ...(manual && usedRate > 0 ? { exchange_rate: usedRate, rate_override_reason: reason.trim() } : {}),
  })

  const save = async (issue: boolean) => {
    setSaving(true)
    try {
      let saved: PatentInvoiceIn
      if (doc) {
        saved = await api.updatePatentInvoiceIn(doc.id, payload() as unknown as Partial<PatentInvoiceIn>)
      } else {
        const p = pre?.projects.find((x) => String(x.id) === projectId)
        saved = await api.createPatentInvoiceIn({ type: f.type, project_id: Number(projectId), docket_number: p?.docket_number, client_name: client?.name, currency: "USD", ...payload() } as unknown as Partial<PatentInvoiceIn>)
      }
      if (issue && saved.status === "Draft") saved = await api.updatePatentInvoiceIn(saved.id, { status: "Sent" } as Partial<PatentInvoiceIn>)
      toast.success(issue ? "Issued." : "Saved as draft.")
      onSaved(saved)
    } catch (e) { toast.error((e as Error).message) } finally { setSaving(false) }
  }

  const label = editing ? `Edit ${doc?.type === "quote" ? "quotation" : "invoice"} ${doc?.invoice_uin ?? doc?.docket_number}` : "New USD quotation or invoice"
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[92vh] max-w-3xl overflow-y-auto">
        <DialogHeader><DialogTitle>{label}</DialogTitle>
          <DialogDescription>Export of services to a foreign client: billed in USD, no GST (supply under Letter of Undertaking). Choose a client and a case and the rest fills itself; change anything that is not right.</DialogDescription></DialogHeader>
        {loading && <p className="flex items-center gap-2 text-xs text-muted-foreground"><Loader2 className="h-3 w-3 animate-spin" />Filling in what we know…</p>}
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Client code / name *">
            {editing ? <div className="flex h-9 items-center rounded-md border border-input bg-muted/30 px-3 text-sm text-foreground">{client ? `${client.code} · ${client.name}` : doc?.client_name}</div> : <ClientCombobox value={client} onPick={pickClient} />}
          </Field>
          <Field label="Case (docket) *">
            {editing ? <div className="flex h-9 items-center rounded-md border border-input bg-muted/30 px-3 font-mono text-xs text-foreground">{doc?.docket_number}</div> :
              <SearchCombobox value={projectId} items={pre?.projects ?? []} onSelect={pickCase} getId={(p) => p.id} placeholder={client ? "Choose the case" : "Choose a client first"}
                filterItem={(p, q) => `${p.docket_number} ${p.project_name ?? ""}`.toLowerCase().includes(q)}
                renderOption={(p) => <><span className="font-mono text-xs">{p.docket_number}</span><span className="truncate text-xs text-muted-foreground">{p.project_name}</span></>} renderSelected={(p) => p.docket_number} />}
          </Field>
          {!editing && <Field label="Document"><select className={selectCls} value={f.type} onChange={(e) => set("type")(e.target.value)}><option value="quote">Quotation (proforma)</option><option value="invoice">Invoice</option></select></Field>}
          <TextField label="Date *" type="date" value={f.invoice_date} onChange={set("invoice_date")} />
          <Field label="Entered by"><select className={selectCls} value={f.entered_by_id} onChange={(e) => set("entered_by_id")(e.target.value)}><option value="">—</option>{staffOpts}</select></Field>
          <TextField label="Invention no" value={f.invention_number} onChange={set("invention_number")} />
          <TextField label="Client's reference" value={f.client_reference} onChange={set("client_reference")} />
          <TextField label="Patent office (WIPO code)" value={f.patent_office_code} onChange={set("patent_office_code")} />
          <Field label="First inventor"><ComboInput value={f.first_inventor_name} onChange={set("first_inventor_name")} options={inventorOpts} placeholder="Pick from this client's inventors or type" /></Field>
          <TextField label="Application no" value={f.patent_office_application_number} onChange={set("patent_office_application_number")} />
          <Field label="Title" className="sm:col-span-2"><Textarea rows={2} className="text-sm text-foreground" value={f.invention_title} onChange={(e) => set("invention_title")(e.target.value)} /></Field>
          <Field label="Main service code"><ComboInput value={f.service_code} onChange={set("service_code")} options={codes} /></Field>
          <Field label="Service code 2"><ComboInput value={f.service_code_2} onChange={set("service_code_2")} options={codes} /></Field>
          <Field label="Service code 3"><ComboInput value={f.service_code_3} onChange={set("service_code_3")} options={codes} /></Field>
          <Field label="Place of supply"><div className="flex h-9 items-center rounded-md border border-input bg-muted/30 px-3 text-sm text-foreground">{pre?.defaults.place_of_supply ?? "Outside India"}{pre?.client.country ? ` · ${pre.client.country}` : ""}</div></Field>
          <Field label="Additional info to client (mention any other-currency value)" className="sm:col-span-2"><Textarea rows={2} className="text-sm text-foreground" value={f.additional_information} onChange={(e) => set("additional_information")(e.target.value)} /></Field>
          <TextField label="Official / PO fee (USD) *" type="number" value={f.patent_office_fees} onChange={set("patent_office_fees")} />
          <TextField label="Service fee (USD) *" type="number" value={f.service_fees} onChange={set("service_fees")} />
          <TextField label="Expenses (USD)" type="number" value={f.other_expenses} onChange={set("other_expenses")} />
          <TextField label={`Discount (USD value${svc > 0 && disc > 0 ? `, ${r2(disc / svc * 100)}%` : ""})`} type="number" value={f.discount_amount} onChange={set("discount_amount")} />
          <Field label="Circle *"><select className={selectCls} value={f.circle} onChange={(e) => set("circle")(e.target.value)}><option value="">Choose…</option><option value="A">A</option><option value="B">B</option><option value="O">Others</option></select></Field>
          <Field label="Client manager"><select className={selectCls} value={f.client_manager_id} onChange={(e) => set("client_manager_id")(e.target.value)}><option value="">—</option>{staffOpts}</select></Field>
          <Field label="Payment terms *">
            <select className={selectCls} value={f.terms} onChange={(e) => set("terms")(e.target.value)}>{TERMS.map((t) => <option key={t}>{t}</option>)}<option value="Other">Other</option></select>
          </Field>
          {f.terms === "Other" && <><TextField label="Terms (text)" value={f.terms_other} onChange={set("terms_other")} placeholder="e.g. Net 30" /><TextField label="Due after (days)" type="number" value={f.payment_days} onChange={set("payment_days")} /></>}
          <Field label="Remarks" className="sm:col-span-2"><Textarea rows={2} className="text-sm text-foreground" value={f.remarks} onChange={(e) => set("remarks")(e.target.value)} /></Field>
        </div>

        <div className="rounded-md border border-border p-3 text-sm">
          <Row l="Official fees" v={usd(pof)} /><Row l="Professional fees" v={usd(svc)} />
          {disc > 0 && <Row l="Discount" v={`- ${usd(disc)}`} />}<Row l="Expenses" v={usd(oth)} />
          <Row l={`Forex / bank conversion charges (${pct}%)`} v={usd(forex)} /><Row l="GST" v="Nil (zero-rated export under LUT)" />
          <div className="mt-1 flex justify-between border-t border-border pt-1 font-semibold"><span>Total</span><span>{usd(total)}</span></div>
          <p className="mt-1 text-xs text-muted-foreground">
            {usedRate > 0 ? `INR value ${inr(total * usedRate)} at ${usedRate.toFixed(2)}${!manual && liveRate ? ` (${liveRate.rate_date}, ${liveRate.source})` : manual ? " (entered by hand)" : " (frozen when raised)"}.` : "No exchange rate on file: enter one below."}
            {" "}{editing ? "The rate stays as it was unless you change it." : "The rate is the latest published, rounded up, and is frozen when the document is raised."}
          </p>
          {!editing && liveRate?.stale && !manual && <p className="mt-1 flex items-center gap-1 text-xs text-amber-600"><TriangleAlert className="h-3 w-3" />This rate is more than a business day old ({liveRate.rate_date}). You can still raise the document, or enter today's rate.</p>}
          <div className="mt-2 flex items-center gap-3 text-xs">
            {!noRate && <button type="button" className="underline" onClick={() => { setChangeRate((v) => !v); setRate(editing ? String(frozen) : String(liveRate?.rate ?? "")) }}>{changeRate ? "Use the automatic rate" : "Change the exchange rate"}</button>}
          </div>
          {manual && <div className="mt-2 grid gap-2 sm:grid-cols-2"><TextField label="Rate (INR per USD)" type="number" value={rate} onChange={setRate} /><TextField label="Reason (required)" value={reason} onChange={setReason} /></div>}
        </div>

        <div className="flex flex-wrap justify-end gap-2 pt-2">
          <Button variant="outline" disabled={saving} onClick={onClose}>Cancel</Button>
          <Button variant="secondary" disabled={!ready || saving} onClick={() => save(false)}>{saving && <Loader2 className="mr-2 h-4 w-4 animate-spin" />}{editing ? "Save" : "Save as draft"}</Button>
          {(!editing || doc?.status === "Draft") && <Button disabled={!ready || saving} onClick={() => save(true)}>{editing ? "Save and issue" : `Issue ${f.type}`}</Button>}
        </div>
      </DialogContent>
    </Dialog>
  )
}

function Row({ l, v }: { l: string; v: string }) { return <div className="flex justify-between"><span className="text-muted-foreground">{l}</span><span>{v}</span></div> }
