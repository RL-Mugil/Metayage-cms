export interface WorkspacePerson {
  id: number
  name: string
  email?: string | null
}

export interface WorkspaceClient {
  id: number
  company_name?: string | null
  legal_name?: string | null
  client_code?: string | null
  contact_email?: string | null
}

export interface WorkspaceProject {
  id: number
  project_code: string
  docket_number?: string | null
  invention_family_id?: number | null
  invention_number?: string | null
  project_name: string
  invention_title?: string | null
  technology_field?: string | null
  project_type?: string | null
  case_type?: string | null
  patent_office_code?: string | null
  service_code?: string | null
  application_number?: string | null
  legal_status?: string | null
  status: string
  urgency?: string | null
  priority_date?: string | null
  filing_date?: string | null
  hard_deadline?: string | null
  notes?: string | null
  client?: WorkspaceClient | null
  partner?: WorkspacePerson | null
  manager?: WorkspacePerson | null
  secondary_manager?: WorkspacePerson | null
  patent_engineer?: WorkspacePerson | null
}

export interface WorkspaceFamily {
  id: number
  invention_number: string
  title: string
  earliest_priority_date?: string | null
  status: string
  client?: WorkspaceClient | null
}

export interface WorkspaceRenewalInvoice {
  id: number
  invoice_uin: string
  patent_office_fees?: number | string | null
  payment_status?: string | null
  payment_confirmed_at?: string | null
}

export interface WorkspaceRenewal {
  id: number
  renewal_year: number
  /** US maintenance fee rows: "Maintenance fee (3.5 years)" and its payment window. */
  label?: string | null
  window_opens_on?: string | null
  grace_ends_on?: string | null
  display_label?: string
  due_date: string
  status: string
  paid_at?: string | null
  invoice?: WorkspaceRenewalInvoice | null
}

export interface WorkspaceApplication {
  id: number
  application_number?: string | null
  application_type?: string | null
  title?: string | null
  priority_date?: string | null
  filing_date?: string | null
  publication_date?: string | null
  rfe_filed_date?: string | null
  fer_reply_date?: string | null
  grant_number?: string | null
  grant_date?: string | null
  certificate_issue_date?: string | null
  post_grant_journal_date?: string | null
  legal_status: string
  jurisdiction: string
  renewals?: WorkspaceRenewal[]
}

export interface WorkspaceStage {
  id: number
  stage_name: string
  status: string
  sequence_order: number
  due_date?: string | null
  actual_start_at?: string | null
  actual_end_at?: string | null
  /** Own start, else the previous stage's completion (chain). */
  effective_start_at?: string | null
  start_from_previous?: boolean
  /** Where the date came from: "manual" (recorded) or "auto" (logged when the stage moved). */
  start_source?: string | null
  end_source?: string | null
  working_days?: number | null
  owner?: WorkspacePerson | null
}

/** One line of the work-stage log (Lifecycle tab). */
export interface StageEvent {
  id: number
  project_stage_id: number | null
  stage_name: string
  event: "started" | "completed"
  event_date: string
  source: string
  source_label: string
  notes?: string | null
  created_by?: string | null
  created_at?: string | null
}

/** A date the case already knows, offered for back-logging. */
export interface StageDateSuggestion {
  stage_id: number
  event: "started" | "completed"
  date: string
  reason: string
}

export interface WorkspaceLifecycleTemplate {
  id: number
  jurisdiction: string
  service_code: string
  name: string
  version: string
  effective_from: string
}

export interface WorkspaceTransition {
  id: number
  to_service_code: string
  required_event_type?: string | null
  required_application_status?: string | null
  description: string
  eligible: boolean
  blocker?: string | null
}

export interface WorkspaceDeadline {
  id: number
  title: string
  legal_basis?: string | null
  due_date: string
  extended_due_date?: string | null
  status: string
  source_type: string
  rule_code?: string | null
  rule_version?: string | null
  review_status: string
  calculation_trace?: Record<string, string | null> | null
}

export interface WorkspaceTask {
  id: number
  title: string
  status: string
  priority: string
  due_date?: string | null
  estimated_hours?: number | null
  actual_hours?: number | null
  billable: boolean
  assignee?: WorkspacePerson | null
}

export interface WorkspaceDocument {
  id: number
  file_name: string
  file_type?: string | null
  file_size: number
  category: string
  storage_path?: string | null
  current_version: number
  status: string
  updated_at: string
  uploader?: WorkspacePerson | null
}

export interface RelatedMatter {
  id: number
  project_code: string
  docket_number?: string | null
  project_name: string
  service_code?: string | null
  patent_office_code?: string | null
  application_number?: string | null
  status: string
  priority_date?: string | null
  filing_date?: string | null
}

export interface WorkspaceInvoice {
  id: number
  invoice_code: string
  status: string
  currency: string
  total_amount: number | string
  balance_due: number | string
  created_at: string
  due_date?: string | null
}

export interface WorkspaceLedger {
  id: number
  document_type: string
  document_reference: string
  debit: number | string
  credit: number | string
  balance: number | string
  created_at: string
}

export interface WorkspaceAudit {
  id: number
  action: string
  metadata?: Record<string, unknown> | null
  created_at: string
  user?: WorkspacePerson | null
}

export interface WorkspaceTimelineItem {
  type: "stage" | "event" | "document" | "audit"
  title: string
  status?: string | null
  occurred_at: string
}

export interface RenewalScheduleRow {
  id: number
  year: number
  label: string
  due_date: string | null
  window_opens_on: string | null
  grace_ends_on: string | null
  status: string
  paid_at: string | null
  days: number | null
  estimate: { amount: number; currency: string } | null
  invoice: { id: number; invoice_uin: string | null; payment_status: string | null } | null
  payment_state: string
  payment_state_label: string
  due_date_locked: boolean
  computed_due_date: string | null
  decision: { decision: "renew" | "lapse" | "ask"; note: string | null; at: string | null } | null
  payment: { amount: string | null; currency: string | null; govt_fee: string | null; professional_fee: string | null; reference: string | null; notes: string | null; recorded: boolean } | null
  late: { months_late: number; extension_ends_on: string | null; in_extension: boolean; ceased: boolean; restoration_ends_on: string | null; monthly_fee: number | null; restoration_fee?: number | null; additional_restoration_fee?: number | null } | null
}

/** Renewal-fee tracking for a REN/RNF engagement (null on every other matter). */
export interface RenewalTracking {
  schedule: RenewalScheduleRow[]
  is_india: boolean
  /** Years this office charges (null = no rule on file, any year may be added by hand). */
  valid_years?: number[] | null
  awaiting_client: number
  due_30: number
  due_90: number
  paid: number
  total: number
  overdue: number
  next: RenewalScheduleRow | null
  last_paid_at: string | null
  patent_expires_on: string | null
}

export interface MatterWorkspace {
  project: WorkspaceProject
  application?: WorkspaceApplication | null
  family?: WorkspaceFamily | null
  family_engagements: RelatedMatter[]
  lifecycle_template?: WorkspaceLifecycleTemplate | null
  docket_reviewer?: WorkspacePerson | null
  allowed_transitions: WorkspaceTransition[]
  stages: WorkspaceStage[]
  deadlines: WorkspaceDeadline[]
  renewal?: RenewalTracking | null
  deadline_summary: {
    overdue: number
    next_7_days: number
    next_30_days: number
    next_90_days: number
    unreviewed: number
    nearest_due_date?: string | null
  }
  events: Array<{ id: number; event_type: string; event_date: string; notes?: string | null; creator?: WorkspacePerson | null }>
  tasks: WorkspaceTask[]
  documents: WorkspaceDocument[]
  related_matters: RelatedMatter[]
  elevations: Array<{ id: number; from_docket?: string | null; to_docket?: string | null; from_service_code?: string | null; to_service_code?: string | null; elevated_at?: string | null; note?: string | null }>
  financials?: {
    invoices: WorkspaceInvoice[]
    ledger: WorkspaceLedger[]
    summary: { total_invoiced: number; total_received: number; total_pending: number }
  } | null
  audit: WorkspaceAudit[]
  chat_unread?: number
  timeline: WorkspaceTimelineItem[]
  capabilities: {
    can_update: boolean
    can_manage_docket: boolean
    can_view_financials: boolean
    can_view_audit: boolean
    can_prepare_ipo_forms?: boolean
  }
}

export interface MatterWorkspaceResponse {
  data: MatterWorkspace
}
