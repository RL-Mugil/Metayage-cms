import { useState } from "react"
import { useMutation, useQuery } from "@tanstack/react-query"
import { CheckCircle2, FileDown, Loader2, TriangleAlert } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { api } from "@/lib/api-client"
import { FormCard } from "@/components/ipo/form-card"
import { selectClass, TextField } from "@/components/ipo/party-fields"
import type { FilingEntity, FilingFormName, FilingOptions, FilingPrefill, ForeignApplication } from "@/types/ipo-forms"

/**
 * Forms 3, 5, 9, 18, 18A, 26 and 28 for a case. The applicants, inventors, agent, office and PCT particulars come from the
 * Form 1 details; the application number and filing date come from the case and can be corrected here.
 */
export function FilingForms({ projectId }: { projectId: number }) {
  const { data, isLoading, error } = useQuery<FilingPrefill>({ queryKey: ["ipo-filing", projectId], queryFn: () => api.getFilingPrefill(projectId), retry: false })
  // null = use what the case has.
  const [number, setNumber] = useState<string | null>(null)
  const [date, setDate] = useState<string | null>(null)

  if (isLoading) return <div className="flex justify-center py-4"><Loader2 className="h-5 w-5 animate-spin text-gold" /></div>
  if (error || !data) return <p className="text-xs text-destructive">{(error as Error | null)?.message ?? "Could not load the filing forms."}</p>

  const base: FilingOptions = { application_number: (number ?? data.application_number ?? "") || null, filing_date: (date ?? data.filing_date ?? "") || null }

  return (
    <div className="space-y-3">
      <div className="grid gap-2 rounded-md border border-border p-3 sm:grid-cols-2">
        <TextField label="Application number (used on every form below)" value={number ?? data.application_number} onChange={setNumber} />
        <TextField label="Date of filing" type="date" value={date ?? data.filing_date} onChange={setDate} />
      </div>
      <Form3Card projectId={projectId} data={data} base={base} />
      <Form5Card projectId={projectId} data={data} base={base} />
      <Form9Card projectId={projectId} data={data} base={base} />
      <Form18Card projectId={projectId} data={data} base={base} />
      <Form18ACard projectId={projectId} data={data} base={base} />
      <Form26Card projectId={projectId} data={data} base={base} />
      <Form28Card projectId={projectId} data={data} base={base} />
    </div>
  )
}

interface CardProps { projectId: number; data: FilingPrefill; base: FilingOptions }

function Status({ missing }: { missing: string[] }) {
  if (missing.length === 0) return <span className="flex items-center gap-1 text-emerald-600"><CheckCircle2 className="h-3.5 w-3.5" />Ready</span>
  return (
    <details>
      <summary className="flex cursor-pointer items-center gap-1 text-amber-600"><TriangleAlert className="h-3.5 w-3.5" />{missing.length} item{missing.length === 1 ? "" : "s"} missing; boxes are left blank</summary>
      <ul className="mt-1 list-disc space-y-0.5 pl-5 text-muted-foreground">{missing.map((item) => <li key={item}>{item}</li>)}</ul>
    </details>
  )
}

function useGenerate(projectId: number, form: FilingFormName, label: string) {
  return useMutation({
    mutationFn: (options: FilingOptions) => api.generateFilingForm(projectId, form, options),
    onSuccess: () => toast.success(`${label} downloaded. Check it and fill in any blank boxes in Word.`),
    onError: (failure: Error) => toast.error(failure.message),
  })
}

function GenerateButton({ pending, onClick }: { pending: boolean; onClick: () => void }) {
  return (
    <Button size="sm" disabled={pending} onClick={onClick}>
      {pending ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : <FileDown className="mr-2 h-4 w-4" />}Generate
    </Button>
  )
}

function Check({ checked, onChange, label }: { checked: boolean; onChange: (value: boolean) => void; label: string }) {
  return (
    <label className="flex items-center gap-2 text-xs">
      <input type="checkbox" checked={checked} onChange={(event) => onChange(event.target.checked)} />
      {label}
    </label>
  )
}

function Form5Card({ projectId, data, base }: CardProps) {
  const [convention, setConvention] = useState(false)
  const [additional, setAdditional] = useState(false)
  const generate = useGenerate(projectId, "form5", "Form 5")
  return (
    <FormCard name="Form 5: declaration as to inventorship" description="Names every inventor on the case with nationality and address. Boxes 3 and 4 are struck out unless ticked."
      status={<Status missing={data.missing.form5} />}>
      <div className="space-y-1">
        <Check checked={convention} onChange={setConvention} label="Box 3: filed by the applicant in the convention country" />
        <Check checked={additional} onChange={setAdditional} label="Box 4: additional inventor(s) not in the application form" />
      </div>
      <GenerateButton pending={generate.isPending} onClick={() => generate.mutate({ ...base, convention_declaration: convention, additional_inventors: additional })} />
    </FormCard>
  )
}

function Form9Card({ projectId, data, base }: CardProps) {
  const generate = useGenerate(projectId, "form9", "Form 9")
  return (
    <FormCard name="Form 9: request for early publication" description="Request under section 11A(2) for early publication of the application."
      status={<Status missing={data.missing.form9} />}>
      <GenerateButton pending={generate.isPending} onClick={() => generate.mutate(base)} />
    </FormCard>
  )
}

function Form18Card({ projectId, data, base }: CardProps) {
  const [express, setExpress] = useState<boolean | null>(null)
  const [country, setCountry] = useState("")
  const isExpress = express ?? data.is_pct
  const generate = useGenerate(projectId, "form18", "Form 18")
  return (
    <FormCard name="Form 18: request for examination" description="Request for examination by the applicant. A PCT national-phase case can use the express request (no wait for 31 months). The interested-person box is struck out."
      status={<Status missing={data.missing.form18} />}>
      <div className="space-y-1">
        <select className={selectClass} value={isExpress ? "express" : "ordinary"} onChange={(event) => setExpress(event.target.value === "express")} aria-label="Type of request">
          <option value="ordinary">Request for examination</option>
          <option value="express">Express request (PCT national phase)</option>
        </select>
        {isExpress && <TextField label="PCT application made in country" value={country} onChange={setCountry} />}
      </div>
      <GenerateButton pending={generate.isPending} onClick={() => generate.mutate({ ...base, express: isExpress, pct_country: country || null })} />
    </FormCard>
  )
}

function Form18ACard({ projectId, data, base }: CardProps) {
  const [variant, setVariant] = useState<FilingOptions["variant"] | null>(null)
  const [country, setCountry] = useState("")
  const [requestNumber, setRequestNumber] = useState("")
  const [startup, setStartup] = useState(false)
  const [isa, setIsa] = useState(false)
  const chosen = variant ?? (data.is_pct ? "pct" : "examine")
  const generate = useGenerate(projectId, "form18a", "Form 18A")
  return (
    <FormCard name="Form 18A: request for expedited examination" description="Under rule 24C. Pick which request applies and tick the ground (startup, or India as the searching/examining authority); the others are struck out."
      status={<Status missing={data.missing.form18a} />}>
      <div className="space-y-1">
        <select className={selectClass} value={chosen} onChange={(event) => setVariant(event.target.value as FilingOptions["variant"])} aria-label="Type of request">
          <option value="examine">Expedited examination of the application</option>
          <option value="pct">PCT application, without waiting 31 months</option>
          <option value="convert">Convert an existing request for examination</option>
        </select>
        {chosen === "pct" && <TextField label="PCT application made in country" value={country} onChange={setCountry} />}
        {chosen === "convert" && <TextField label="Request for examination (RQ) number" value={requestNumber} onChange={setRequestNumber} />}
        <Check checked={startup} onChange={setStartup} label="Ground: the applicant is a startup" />
        <Check checked={isa} onChange={setIsa} label="Ground: India is the searching / examining authority" />
      </div>
      <GenerateButton pending={generate.isPending} onClick={() => generate.mutate({ ...base, variant: chosen, pct_country: country || null, request_number: requestNumber || null, startup, india_isa: isa })} />
    </FormCard>
  )
}

const EMPTY_ROW: ForeignApplication = { country: null, application_date: null, application_number: null, status: null, publication_date: null, disposal_date: null }

function Form3Card({ projectId, data, base }: CardProps) {
  const [rows, setRows] = useState<ForeignApplication[] | null>(null)
  const [assignee, setAssignee] = useState("")
  const current = rows ?? data.foreign_default
  const generate = useGenerate(projectId, "form3", "Form 3")
  const set = (index: number, patch: Partial<ForeignApplication>) => setRows(current.map((row, i) => (i === index ? { ...row, ...patch } : row)))
  return (
    <FormCard name="Form 3: statement and undertaking (section 8)" description="Lists the corresponding applications filed outside India. With no rows, the form states that none was made. Rows start from the convention applications saved in Form 1."
      status={<Status missing={data.missing.form3} />}>
      <div className="w-full space-y-2 sm:w-[28rem]">
        {current.map((row, index) => (
          <div key={index} className="grid grid-cols-2 gap-1 rounded border border-border p-2">
            <TextField label="Country" value={row.country} onChange={(country) => set(index, { country })} />
            <TextField label="Application no." value={row.application_number} onChange={(application_number) => set(index, { application_number })} />
            <TextField label="Date of application" type="date" value={row.application_date} onChange={(application_date) => set(index, { application_date })} />
            <TextField label="Status" value={row.status} onChange={(status) => set(index, { status })} />
            <TextField label="Date of publication" type="date" value={row.publication_date} onChange={(publication_date) => set(index, { publication_date })} />
            <TextField label="Date of disposal" type="date" value={row.disposal_date} onChange={(disposal_date) => set(index, { disposal_date })} />
            <button type="button" className="col-span-2 text-left text-xs text-destructive hover:underline" onClick={() => setRows(current.filter((_, i) => i !== index))}>Remove this application</button>
          </div>
        ))}
        <button type="button" className="text-xs font-medium text-gold hover:underline" onClick={() => setRows([...current, { ...EMPTY_ROW }])}>+ Add a foreign application</button>
        <TextField label="Rights assigned to (leave blank to strike out 3(i))" value={assignee} onChange={setAssignee} />
      </div>
      <GenerateButton pending={generate.isPending} onClick={() => generate.mutate({ ...base, foreign: current, assignee: assignee || null })} />
    </FormCard>
  )
}

function Form26Card({ projectId, data, base }: CardProps) {
  const [matter, setMatter] = useState("")
  const [strikeRevocation, setStrikeRevocation] = useState(false)
  const [strikeAssent, setStrikeAssent] = useState(false)
  const generate = useGenerate(projectId, "form26", "Form 26")
  return (
    <FormCard name="Form 26: authorisation of a patent agent" description="The applicant authorises the agent(s) picked in Form 1 to act in this matter. The applicant signs and dates it, so those boxes are left blank. It must be stamped under the Indian Stamp Act."
      status={<Status missing={data.missing.form26} />}>
      <div className="w-full space-y-1 sm:w-80">
        <p className="text-xs text-muted-foreground">Authorised: {data.agents.length > 0 ? data.agents.join("; ") : "none selected"}</p>
        <TextField label="Matter or proceeding (blank = this application)" value={matter} onChange={setMatter} />
        <Check checked={strikeRevocation} onChange={setStrikeRevocation} label="Strike out: revoke all previous authorisation" />
        <Check checked={strikeAssent} onChange={setStrikeAssent} label="Strike out: assent to the action already taken" />
      </div>
      <GenerateButton pending={generate.isPending} onClick={() => generate.mutate({ ...base, matter: matter || null, strike_revocation: strikeRevocation, strike_assent: strikeAssent })} />
    </FormCard>
  )
}

const ENTITY_LABELS: Record<FilingEntity, string> = { small_entity: "Small entity (rule 2(fa))", startup: "Startup (rule 2(fb))", educational_institution: "Educational institution (rule 2(ca))" }

function Form28Card({ projectId, data, base }: CardProps) {
  const [entity, setEntity] = useState<FilingEntity | null>(null)
  const [patentee, setPatentee] = useState(false)
  const [patentNumber, setPatentNumber] = useState("")
  const [foreign, setForeign] = useState<boolean | null>(null)
  const [proof, setProof] = useState("")
  const chosen = entity ?? data.entity_default
  const isForeign = foreign ?? data.foreign_applicant
  const generate = useGenerate(projectId, "form28", "Form 28")
  return (
    <FormCard name="Form 28: small entity / startup / educational institution" description="Declaration of the entity status for reduced fees, with the proof listed. Only the chosen entity and the Indian or foreign proof line are left unstruck."
      status={<Status missing={data.missing.form28} />}>
      <div className="w-full space-y-1 sm:w-80">
        <select className={selectClass} value={chosen} onChange={(event) => setEntity(event.target.value as FilingEntity)} aria-label="Entity">
          {(Object.keys(ENTITY_LABELS) as FilingEntity[]).map((key) => <option key={key} value={key}>{ENTITY_LABELS[key]}</option>)}
        </select>
        <Check checked={isForeign} onChange={setForeign} label="Foreign entity (uses the 'any other document' line)" />
        <Check checked={patentee} onChange={setPatentee} label="Patentee (a granted patent) instead of applicant" />
        {patentee && <TextField label="Patent number" value={patentNumber} onChange={setPatentNumber} />}
        <TextField label="Proof submitted (e.g. Udyam no., DPIIT no.)" value={proof} onChange={setProof} />
      </div>
      <GenerateButton pending={generate.isPending} onClick={() => generate.mutate({ ...base, entity: chosen, foreign_entity: isForeign, patentee, patent_number: patentNumber || null, proof: proof || null })} />
    </FormCard>
  )
}
