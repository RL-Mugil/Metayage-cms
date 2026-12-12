import { useState } from "react"
import { useMutation, useQuery } from "@tanstack/react-query"
import { CheckCircle2, FileDown, Loader2, TriangleAlert } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { api } from "@/lib/api-client"
import { FormCard } from "@/components/ipo/form-card"
import { Section } from "@/components/ipo/form1-sections"
import { selectClass, TextField } from "@/components/ipo/party-fields"
import type { FilingEntity, FilingFormName, FilingOptions, FilingParty, FilingPrefill, ForeignApplication } from "@/types/ipo-forms"

interface FormInfo { name: FilingFormName; title: string; card: string; description: string }

const FORMS: FormInfo[] = [
  { name: "form3", title: "Form 3: statement and undertaking (section 8)", card: "Form 3: statement and undertaking (section 8)",
    description: "Lists the corresponding applications filed outside India. With none, the form states that no application was made outside India." },
  { name: "form5", title: "Form 5: declaration as to inventorship", card: "Form 5: declaration as to inventorship",
    description: "Names every inventor on the case with nationality and address. Boxes 3 and 4 are struck out unless ticked." },
  { name: "form9", title: "Form 9: request for early publication", card: "Form 9: request for early publication",
    description: "Request under section 11A(2) for early publication of the application." },
  { name: "form18", title: "Form 18: request for examination", card: "Form 18: request for examination",
    description: "Request for examination by the applicant, or the express request for a PCT national-phase case." },
  { name: "form18a", title: "Form 18A: request for expedited examination", card: "Form 18A: request for expedited examination",
    description: "Under rule 24C: the type of request and the ground (startup, or India as the searching/examining authority)." },
  { name: "form26", title: "Form 26: authorisation of a patent agent", card: "Form 26: authorisation of a patent agent",
    description: "The applicant authorises the agent(s) picked in Form 1. The applicant signs and dates it; it must be stamped." },
  { name: "form28", title: "Form 28: small entity / startup / educational institution", card: "Form 28: small entity / startup / educational institution",
    description: "Declaration of the entity status for reduced fees, with the proof listed." },
  { name: "form4", title: "Form 4: request for extension of time (renewal fee, rule 80(1A))", card: "Form 4: request for extension of time (rule 80(1A))",
    description: "Asks the Controller for up to 6 months more to pay a renewal fee that is overdue. The fee is charged per month of extension." },
  { name: "form15", title: "Form 15: application for restoration of a patent (section 60)", card: "Form 15: restoration of a patent (section 60)",
    description: "Asks the Controller to restore a patent that ceased for non-payment of a renewal fee, giving the circumstances. The restoration fees are in the First Schedule." },
]

/** Forms offered on a renewal / maintenance matter; every other matter gets the filing forms. */
const RENEWAL_FORM_NAMES: FilingFormName[] = ["form4", "form15"]

/**
 * Forms 3, 5, 9, 18, 18A, 26 and 28 on the case's Forms tab. Like Form 1, Generate opens a dialog that shows the
 * details being used, asks for what the portal cannot know, and downloads the DOCX from there.
 */
export function FilingForms({ projectId, renewal }: { projectId: number; renewal?: RenewalFormsGate | null }) {
  const { data, isLoading, error } = useQuery<FilingPrefill>({ queryKey: ["ipo-filing", projectId], queryFn: () => api.getFilingPrefill(projectId), retry: false })
  const [open, setOpen] = useState<FilingFormName | null>(null)
  const info = FORMS.find((form) => form.name === open) ?? null
  const offered = FORMS.filter((form) => (renewal ? RENEWAL_FORM_NAMES.includes(form.name) : !RENEWAL_FORM_NAMES.includes(form.name)))

  if (isLoading) return <div className="flex justify-center py-4"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div>
  if (error || !data) return <p className="text-xs text-destructive">{(error as Error | null)?.message ?? "Could not load the filing forms."}</p>

  return (
    <>
      {offered.map((form) => {
        const gate = renewal ? renewalGate(form.name, renewal) : null
        return (
          <FormCard key={form.name} name={form.card} description={form.description} status={gate ? <span className="flex items-center gap-1 text-muted-foreground">{gate.reason}</span> : <Status missing={data.missing[form.name]} />}>
            <Button size="sm" disabled={!!gate && !gate.open} onClick={() => setOpen(form.name)}><FileDown className="mr-2 h-4 w-4" />Generate</Button>
          </FormCard>
        )
      })}
      <Dialog open={open !== null} onOpenChange={(next) => { if (!next) setOpen(null) }}>
        <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
          {info && open && (
            <>
              <DialogHeader>
                <DialogTitle>{info.title}</DialogTitle>
                <DialogDescription>Check the details, fill in what is asked, then Generate DOCX.</DialogDescription>
              </DialogHeader>
              <FilingFormDialog key={open} projectId={projectId} form={open} data={data} onClose={() => setOpen(null)} />
            </>
          )}
        </DialogContent>
      </Dialog>
    </>
  )
}

/** What the renewal tab knows about the next unpaid renewal: gates Form 4 (after the due date) and Form 15 (after the extension period). */
export interface RenewalFormsGate { due_date: string | null; days: number | null; extension_ends_on: string | null; ceased: boolean; label: string | null }

function renewalGate(form: FilingFormName, r: RenewalFormsGate): { open: boolean; reason: string } {
  if (form === "form4") {
    return r.days !== null && r.days < 0 && !r.ceased
      ? { open: true, reason: `${r.label ?? "Renewal"} overdue: extension possible until ${r.extension_ends_on ?? "the end of the 6 months"}` }
      : { open: false, reason: r.ceased ? "The 6-month extension has ended" : "Available once a renewal fee is overdue" }
  }
  return r.ceased
    ? { open: true, reason: `The patent has ceased for ${r.label ?? "a renewal fee"}: restoration can be requested` }
    : { open: false, reason: "Available once the 6-month extension has ended" }
}

function Status({ missing }: { missing: string[] }) {
  if (missing.length === 0) return <span className="flex items-center gap-1 text-emerald-600"><CheckCircle2 className="h-3.5 w-3.5" />Ready</span>
  return <span className="flex items-center gap-1 text-amber-600"><TriangleAlert className="h-3.5 w-3.5" />{missing.length} item{missing.length === 1 ? "" : "s"} missing; open it to see which</span>
}

function Check({ checked, onChange, label }: { checked: boolean; onChange: (value: boolean) => void; label: string }) {
  return (
    <label className="flex items-center gap-2 text-xs">
      <input type="checkbox" checked={checked} onChange={(event) => onChange(event.target.checked)} />
      {label}
    </label>
  )
}

function PartyList({ parties }: { parties: FilingParty[] }) {
  if (parties.length === 0) return <p className="text-xs text-muted-foreground">None on the case.</p>
  return (
    <ul className="space-y-1 text-xs">
      {parties.map((party, index) => (
        <li key={index}><span className="font-medium">{party.name || "(no name)"}</span>{party.nationality && <span className="text-muted-foreground">, {party.nationality}</span>}
          <div className="text-muted-foreground">{party.address || "address missing"}</div></li>
      ))}
    </ul>
  )
}

/** The body of the dialog: details used, this form's inputs, missing items, Generate DOCX. */
function FilingFormDialog({ projectId, form, data, onClose }: { projectId: number; form: FilingFormName; data: FilingPrefill; onClose: () => void }) {
  const [number, setNumber] = useState<string | null>(null)   // null = what the case has
  const [date, setDate] = useState<string | null>(null)
  const [options, setOptions] = useState<FilingOptions>({})
  const patch = (next: Partial<FilingOptions>) => setOptions((current) => ({ ...current, ...next }))
  const missing = data.missing[form]

  const generate = useMutation({
    mutationFn: () => api.generateFilingForm(projectId, form, {
      ...options,
      application_number: (number ?? data.application_number ?? "") || null,
      filing_date: (date ?? data.filing_date ?? "") || null,
    }),
    onSuccess: () => toast.success("Downloaded. Check it and fill in any blank boxes in Word."),
    onError: (failure: Error) => toast.error(failure.message),
  })

  return (
    <div className="space-y-4">
      {missing.length > 0 && (
        <div className="rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
          <p className="mb-1 flex items-center gap-1.5 font-medium"><TriangleAlert className="h-4 w-4 text-amber-500" />Missing on the form ({missing.length})</p>
          <ul className="list-disc space-y-0.5 pl-5 text-xs text-muted-foreground">{missing.map((item) => <li key={item}>{item}</li>)}</ul>
          <p className="mt-1 text-xs text-muted-foreground">You can still generate; these boxes will be left blank.</p>
        </div>
      )}

      <Section title="Application">
        <div className="grid gap-2 sm:grid-cols-2">
          <TextField label="Application number" value={number ?? data.application_number} onChange={setNumber} />
          <TextField label="Date of filing" type="date" value={date ?? data.filing_date} onChange={setDate} />
        </div>
        <p className="text-xs text-muted-foreground">Title: {data.title || "not set"}</p>
      </Section>

      <Section title="Details used from the portal">
          <div className="space-y-2">
            <div><p className="mb-1 text-xs font-medium">Applicant(s)</p><PartyList parties={data.summary.applicants} /></div>
            {form === "form5" && <div><p className="mb-1 text-xs font-medium">Inventor(s)</p><PartyList parties={data.summary.inventors} /></div>}
            <p className="text-xs"><span className="font-medium">Signs / authorised:</span> <span className="text-muted-foreground">{data.agents.length > 0 ? data.agents.join("; ") : "no agent selected"}</span></p>
            <p className="text-xs"><span className="font-medium">Patent Office:</span> <span className="text-muted-foreground">{data.summary.office ?? "not known"}</span></p>
            {(form === "form18" || form === "form18a" || form === "form26") && (
              <p className="text-xs"><span className="font-medium">Address for service:</span> <span className="text-muted-foreground">{data.summary.service.join(", ") || "not set (Settings → IPO Forms)"}</span></p>
            )}
            <p className="text-xs text-muted-foreground">These come from Form 1, the client record and Settings → IPO Forms; change them there.</p>
          </div>
        </Section>

      {form === "form3" && <Form3Fields data={data} options={options} patch={patch} />}
      {form === "form5" && <Form5Fields options={options} patch={patch} />}
      {form === "form18" && <Form18Fields data={data} options={options} patch={patch} />}
      {form === "form18a" && <Form18AFields data={data} options={options} patch={patch} />}
      {form === "form26" && <Form26Fields options={options} patch={patch} />}
      {form === "form28" && <Form28Fields data={data} options={options} patch={patch} />}
      {form === "form4" && <Form4Fields options={options} patch={patch} />}
      {form === "form15" && <Form15Fields data={data} options={options} patch={patch} />}

      <div className="sticky bottom-0 flex items-center justify-end gap-2 border-t border-border bg-background py-3">
        <Button variant="outline" disabled={generate.isPending} onClick={onClose}>Close</Button>
        <Button disabled={generate.isPending} onClick={() => generate.mutate()}>
          {generate.isPending ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <FileDown className="mr-2 h-4 w-4" />}Generate DOCX
        </Button>
      </div>
    </div>
  )
}

interface FieldsProps { options: FilingOptions; patch: (next: Partial<FilingOptions>) => void }
interface DataFieldsProps extends FieldsProps { data: FilingPrefill }

const EMPTY_ROW: ForeignApplication = { country: null, application_date: null, application_number: null, status: null, publication_date: null, disposal_date: null }

function Form3Fields({ data, options, patch }: DataFieldsProps) {
  const rows = options.foreign ?? data.foreign_default
  const set = (index: number, change: Partial<ForeignApplication>) => patch({ foreign: rows.map((row, i) => (i === index ? { ...row, ...change } : row)) })
  return (
    <Section title="Applications filed outside India (box 2)">
      <p className="text-xs text-muted-foreground">Rows start from the convention applications saved in Form 1. With no rows, the form states that no application was made outside India.</p>
      {rows.map((row, index) => (
        <div key={index} className="grid grid-cols-2 gap-2 rounded border border-border p-2">
          <TextField label="Country" value={row.country} onChange={(country) => set(index, { country })} />
          <TextField label="Application no." value={row.application_number} onChange={(application_number) => set(index, { application_number })} />
          <TextField label="Date of application" type="date" value={row.application_date} onChange={(application_date) => set(index, { application_date })} />
          <TextField label="Status of the application" value={row.status} onChange={(status) => set(index, { status })} />
          <TextField label="Date of publication" type="date" value={row.publication_date} onChange={(publication_date) => set(index, { publication_date })} />
          <TextField label="Date of disposal" type="date" value={row.disposal_date} onChange={(disposal_date) => set(index, { disposal_date })} />
          <button type="button" className="col-span-2 text-left text-xs text-destructive hover:underline" onClick={() => patch({ foreign: rows.filter((_, i) => i !== index) })}>Remove this application</button>
        </div>
      ))}
      <button type="button" className="text-xs font-medium text-gold hover:underline" onClick={() => patch({ foreign: [...rows, { ...EMPTY_ROW }] })}>+ Add a foreign application</button>
      <TextField label="Rights in the Indian application assigned to (box 3(i); blank strikes it out)" value={options.assignee ?? ""} onChange={(assignee) => patch({ assignee })} />
    </Section>
  )
}

function Form5Fields({ options, patch }: FieldsProps) {
  return (
    <Section title="Boxes that apply">
      <Check checked={!!options.convention_declaration} onChange={(convention_declaration) => patch({ convention_declaration })} label="Box 3: the Indian application is filed by the applicant in the convention country" />
      <Check checked={!!options.additional_inventors} onChange={(additional_inventors) => patch({ additional_inventors })} label="Box 4: statement by additional inventor(s) not mentioned in the application form" />
      <p className="text-xs text-muted-foreground">Boxes left unticked are printed and struck out, as the form directs.</p>
    </Section>
  )
}

function Form18Fields({ data, options, patch }: DataFieldsProps) {
  const express = options.express ?? data.is_pct
  return (
    <Section title="Type of request">
      <select className={selectClass} value={express ? "express" : "ordinary"} onChange={(event) => patch({ express: event.target.value === "express" })} aria-label="Type of request">
        <option value="ordinary">Request for examination by the applicant</option>
        <option value="express">Express request (PCT national phase, without waiting 31 months)</option>
      </select>
      {express && <TextField label="PCT application made in country" value={options.pct_country ?? ""} onChange={(pct_country) => patch({ pct_country })} />}
      <p className="text-xs text-muted-foreground">The other request and the "other interested person" statement are printed and struck out.</p>
    </Section>
  )
}

function Form18AFields({ data, options, patch }: DataFieldsProps) {
  const variant = options.variant ?? (data.is_pct ? "pct" : "examine")
  return (
    <Section title="Request and ground">
      <select className={selectClass} value={variant} onChange={(event) => patch({ variant: event.target.value as FilingOptions["variant"] })} aria-label="Type of request">
        <option value="examine">Expedited examination of the application</option>
        <option value="pct">PCT application, without waiting 31 months</option>
        <option value="convert">Convert an existing request for examination</option>
      </select>
      {variant === "pct" && <TextField label="PCT application made in country" value={options.pct_country ?? ""} onChange={(pct_country) => patch({ pct_country })} />}
      {variant === "convert" && <TextField label="Request for examination (RQ) number" value={options.request_number ?? ""} onChange={(request_number) => patch({ request_number })} />}
      <Check checked={!!options.startup} onChange={(startup) => patch({ startup })} label="Ground: the applicant is a startup" />
      <Check checked={!!options.india_isa} onChange={(india_isa) => patch({ india_isa })} label="Ground: India is the competent International Searching Authority / elected Examining Authority" />
    </Section>
  )
}

function Form26Fields({ options, patch }: FieldsProps) {
  return (
    <Section title="Matter or proceeding (box 3)">
      <TextField label="Leave blank for this patent application" value={options.matter ?? ""} onChange={(matter) => patch({ matter })} placeholder="e.g. opposition proceedings against patent no. …" />
      <Check checked={!!options.strike_revocation} onChange={(strike_revocation) => patch({ strike_revocation })} label="Strike out: I/We hereby revoke all previous authorisation" />
      <Check checked={!!options.strike_assent} onChange={(strike_assent) => patch({ strike_assent })} label="Strike out: I/We hereby assent to the action already taken" />
      <p className="text-xs text-muted-foreground">The date and signature are left blank for the applicant. The form must be stamped under the Indian Stamp Act, 1899.</p>
    </Section>
  )
}

function Form4Fields({ options, patch }: FieldsProps) {
  return (
    <Section title="Extension requested">
      <TextField label="Months of extension (1 to 6)" type="number" value={String(options.months ?? "")} onChange={(months) => patch({ months: months ? Number(months) : null })} />
      <TextField label="Section / rule" value={options.provision ?? "rule 80(1A)"} onChange={(provision) => patch({ provision })} />
      <TextField label="Patent number (blank: the application number)" value={options.patent_number ?? ""} onChange={(patent_number) => patch({ patent_number })} />
      <TextField label="Reasons for the request" value={options.reasons ?? ""} onChange={(reasons) => patch({ reasons })} />
      <p className="text-xs text-muted-foreground">The fee is charged per month of extension (First Schedule, item 4). Date and signature are left to complete in Word.</p>
    </Section>
  )
}

function Form15Fields({ data, options, patch }: DataFieldsProps) {
  return (
    <Section title="Restoration">
      <TextField label="Patent number" value={options.patent_number ?? data.grant_number ?? ""} onChange={(patent_number) => patch({ patent_number })} />
      <TextField label="Date of grant (dd/mm/yyyy)" value={options.grant_date ?? data.grant_date ?? ""} onChange={(grant_date) => patch({ grant_date })} />
      <TextField label="Renewal fee not paid: for the year" value={options.renewal_year ?? ""} onChange={(renewal_year) => patch({ renewal_year })} />
      <TextField label="Due on or before (dd/mm/yyyy)" value={options.due_on ?? ""} onChange={(due_on) => patch({ due_on })} />
      <TextField label="Circumstances that led to the failure to pay" value={options.reasons ?? ""} onChange={(reasons) => patch({ reasons })} />
      <p className="text-xs text-muted-foreground">Filing fee and the additional restoration fee are in the First Schedule (items 21 and 22).</p>
    </Section>
  )
}

const ENTITY_LABELS: Record<FilingEntity, string> = { small_entity: "Small entity (rule 2(fa))", startup: "Startup (rule 2(fb))", educational_institution: "Educational institution (rule 2(ca))" }

function Form28Fields({ data, options, patch }: DataFieldsProps) {
  const entity = options.entity ?? data.entity_default
  const foreign = options.foreign_entity ?? data.foreign_applicant
  return (
    <Section title="Entity status and proof">
      <select className={selectClass} value={entity} onChange={(event) => patch({ entity: event.target.value as FilingEntity })} aria-label="Entity">
        {(Object.keys(ENTITY_LABELS) as FilingEntity[]).map((key) => <option key={key} value={key}>{ENTITY_LABELS[key]}</option>)}
      </select>
      <Check checked={foreign} onChange={(foreign_entity) => patch({ foreign_entity })} label="Foreign entity (uses the 'any other document' line)" />
      <Check checked={!!options.patentee} onChange={(patentee) => patch({ patentee })} label="Patentee (a granted patent) instead of applicant" />
      {options.patentee && <TextField label="Patent number" value={options.patent_number ?? ""} onChange={(patent_number) => patch({ patent_number })} />}
      <TextField label="Proof submitted (e.g. Udyam registration no., DPIIT recognition no.)" value={options.proof ?? ""} onChange={(proof) => patch({ proof })} />
    </Section>
  )
}
