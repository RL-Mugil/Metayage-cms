export type IpoApplicationType = "ordinary" | "convention" | "pct_np" | "pph"
export type IpoSubType = "none" | "divisional" | "patent_of_addition"
export type IpoApplicantCategory = "natural_person" | "other_than_natural" | "educational" | "small_entity" | "startup" | "others"
export type IpoGender = "Male" | "Female" | "Others" | "Prefer not to disclose"

export interface IpoAddress {
  address_house?: string | null
  address_street?: string | null
  city?: string | null
  state?: string | null
  country?: string | null
  pincode?: string | null
}

export interface IpoCoApplicant extends IpoAddress {
  name: string
  natural_person?: boolean
  gender?: IpoGender | null
  age?: number | null
  nationality?: string | null
  country_of_residence?: string | null
  email?: string | null
  phone?: string | null
}

export interface IpoApplicationRef {
  application_number?: string | null
  filing_date?: string | null
}

export interface IpoConventionRow extends IpoApplicationRef {
  country?: string | null
  applicant_name?: string | null
  title?: string | null
}

export interface Form1Input {
  application_type: IpoApplicationType
  sub_type: IpoSubType
  title?: string | null
  applicant_category: IpoApplicantCategory
  co_applicants: IpoCoApplicant[]
  inventors_same_as_applicants: boolean
  agent_user_ids: number[]
  convention: IpoConventionRow[]
  pct: IpoApplicationRef
  original: IpoApplicationRef
  main: IpoApplicationRef
  declarations: string[]
  office?: string | null
}

/** Name and Form 1 particulars of an inventor, as sent when creating or editing one. */
export interface InventorInput extends IpoAddress {
  client_id?: number | null
  full_name: string
  gender?: IpoGender | null
  age?: number | string | null
  nationality?: string | null
  country_of_residence?: string | null
  email?: string | null
  phone?: string | null
  /** On create only: a client portal user picked as this inventor (keeps their login). */
  user_id?: number | null
  /** On create only: password for a new inventor-role login (the email is the login). */
  portal_password?: string | null
}

/** A firm-wide inventor record, reusable across cases. */
export interface InventorRecord extends InventorInput {
  id: number
  client_code?: string | null
  client_name?: string | null
  case_count?: number
  has_portal_access: boolean
  complete: boolean
}

export interface Form1Client extends IpoAddress {
  id: number
  client_code?: string | null
  client_type?: string | null
  legal_name?: string | null
  company_name?: string | null
  nationality?: string | null
  address?: string | null
  contact_email?: string | null
  phone?: string | null
  applicant_category?: IpoApplicantCategory | null
}

export interface IpoAgentOption {
  id: number
  name: string
  patent_agent_no: string
  mobile?: string | null
  has_signature?: boolean
}

export interface IpoServiceAddress {
  name: string | null
  address: string | null
  phone: string | null
  mobile: string | null
  fax: string | null
  email: string | null
}

export interface Form1Prefill {
  input: Form1Input
  client: Form1Client | null
  inventors: InventorRecord[]
  agent_options: IpoAgentOption[]
  service: IpoServiceAddress
  resolved_office: string | null
  office_source: "manual" | "state" | "none"
  offices: string[]
  declarations: Record<string, string>
  missing: string[]
}

/** An employee marked as Registered Patent Agent in HRMS (listed read-only in Settings). */
export interface IpoPatentAgent {
  id: number
  name: string
  patent_agent_no: string
  mobile: string | null
  employee_code: string | null
  designation: string | null
  /** A signature image is uploaded in HRMS → Employees → Edit. */
  has_signature: boolean
}

export interface IpoSettings {
  service: IpoServiceAddress
  agents: IpoPatentAgent[]
}

/** The shorter filing forms generated from the case's saved Form 1 details. */
export type FilingFormName = "form3" | "form5" | "form9" | "form18" | "form18a" | "form26" | "form28" | "form4" | "form15"

export type FilingEntity = "small_entity" | "startup" | "educational_institution"

/** One row of Form 3's table: a corresponding application filed outside India. */
export interface ForeignApplication {
  country: string | null
  application_date: string | null
  application_number: string | null
  status: string | null
  publication_date: string | null
  disposal_date: string | null
}

export interface FilingParty { name: string; nationality: string; address: string }

export interface FilingSummary {
  applicants: FilingParty[]
  inventors: FilingParty[]
  office: string | null
  service: string[]
}

export interface FilingPrefill {
  application_number: string | null
  /** ISO date (yyyy-mm-dd) for the date input. */
  filing_date: string | null
  title: string | null
  /** Form 15: the patent number and grant date (dd/mm/yyyy) from the case's application. */
  grant_number?: string | null
  grant_date?: string | null
  is_pct: boolean
  pct: { application_number: string | null; filing_date: string | null }
  /** Form 3: the convention (priority) applications saved in Form 1. */
  foreign_default: ForeignApplication[]
  /** Form 28: the entity kind matching the applicant category. */
  entity_default: FilingEntity
  foreign_applicant: boolean
  /** Names of the agents picked in Form 1 (Form 26 authorises them). */
  agents: string[]
  /** What the forms print from the portal, listed in the dialog. */
  summary: FilingSummary
  missing: Record<FilingFormName, string[]>
}

export interface FilingOptions {
  application_number?: string | null
  filing_date?: string | null
  /** Form 18: the PCT express request. */
  express?: boolean
  pct_country?: string | null
  /** Form 5, box 3 / box 4: kept (not struck out) when true. */
  convention_declaration?: boolean
  additional_inventors?: boolean
  /** Form 18A: which of the three requests applies. */
  variant?: "examine" | "pct" | "convert"
  request_number?: string | null
  startup?: boolean
  india_isa?: boolean
  /** Form 3 */
  foreign?: ForeignApplication[]
  assignee?: string | null
  /** Form 26 */
  matter?: string | null
  strike_revocation?: boolean
  strike_assent?: boolean
  /** Form 28 */
  entity?: FilingEntity
  patentee?: boolean
  patent_number?: string | null
  foreign_entity?: boolean
  proof?: string | null
  /** Form 4 (renewal extension, rule 80(1A)) */
  months?: number | null
  provision?: string | null
  reasons?: string | null
  /** Form 15 (restoration, section 60) */
  grant_date?: string | null
  renewal_year?: string | null
  due_on?: string | null
}
