import type {
  User, Client, ClientContact, Project, Task, Invoice, InvoiceItem,
  Employee, Attendance, LeaveRequest, LeaveBalance, PayrollRun, Payslip, LopAdjustment,
  SalaryComponent, ReimbursementType, ExpenseClaim,
  Notification, ReportResponse, AIResponse, AIProviders, ClaudeConnection, DashboardMetrics,
  PaginatedResponse, SearchResult, Quotation, AuditLog, PatentInvoiceIn, ProjectTab,
  CodeRow, CodeRenameImpact, CodeRenameResult, CodeMergeAvailable, CodeMergeImpact, CodeMergeResult,
} from '@/types'
import type { MatterWorkspace, MatterWorkspaceResponse, StageDateSuggestion, StageEvent } from '@/types/matter-workspace'
import type { ZohoQuotePreview } from '@/types/zoho'
import type { BuiltinRule, CalendarPreview, CalendarSimulationRow, DeadlineRule, DeadlineRuleInput, LifecycleTemplate, OfficeHoliday, RenewalCalendarInput, RenewalCalendarRow, CustomEventType, CustomStatus, RestageRow, RuleSimulation, StatusesData, ServiceTransition, TransitionInput, TransitionsData, StageListInfo, StageListRow, RulesMeta, TemplateInput, TemplatesMeta } from '@/types/rules-editor'
import type { TrademarkDetails, TrademarkInput } from '@/types/trademark'
import type { FilingFormName, FilingOptions, FilingPrefill, Form1Input, Form1Prefill, InventorInput, InventorRecord, IpoAddress, IpoServiceAddress, IpoSettings } from '@/types/ipo-forms'

/**
 * Quote-first billing: raising a tax invoice before the client has paid is allowed only with a
 * reason (logged). When the server says so, ask for the reason and try once more with it.
 */
async function withQuoteFirstReason<T>(call: (reason?: string) => Promise<T>): Promise<T> {
  try {
    return await call()
  } catch (error) {
    const message = error instanceof Error ? error.message : ''
    if (!message.startsWith('Quote-first billing')) throw error
    const reason = window.prompt(`${message}

Reason for invoicing before payment (at least 10 characters):`)
    if (!reason || reason.trim().length < 10) throw new Error('Not invoiced: a reason of at least 10 characters is needed to invoice before payment.')
    return call(reason.trim())
  }
}

/** Financial Suite KPI cards (follow the register's filters) and 12 months for the 3D chart. */
export interface FinancialStats {
  total_billed: number; total_received: number; total_outstanding: number; total_waived: number
  overdue_count: number; draft_count: number; paid_count: number
  quotes_unpaid_count?: number; quotes_unpaid_value?: number; filtered?: boolean
  monthly?: { month: string; key: string; billed: number; received: number; outstanding: number; quoted: number }[]
}

/** One collected problem on the Error Log screen (ops_incidents). */
export interface OpsIncidentRow {
  id: number; source: 'app' | 'frontend' | 'monitor' | string; scope: string | null; title: string
  meaning: string; impact: string; action: string; technical: string | null
  occurrences: number; first_seen_at: string; last_seen_at: string; status: 'open' | 'resolved'; resolved_at: string | null
}
export interface OpsIncidentSummary { open: number; open_frontend: number; seen_last_24h: number; occurrences_last_24h: number; resolved_last_7d: number }

export function getCsrfToken(): string {
  if (typeof document === 'undefined') return ''
  const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/)
  return match ? decodeURIComponent(match[1]) : ''
}

export class ReportDownloadError extends Error {
  readonly status: number
  readonly retryAfter: number | null

  constructor(message: string, status: number, retryAfter: number | null = null) {
    super(message)
    this.name = "ReportDownloadError"
    this.status = status
    this.retryAfter = retryAfter
  }
}

async function reportDownloadError(response: Response, fallback: string): Promise<ReportDownloadError> {
  const body = await response.json().catch(() => ({})) as { message?: unknown; retry_after?: unknown }
  const headerSeconds = Number(response.headers.get("Retry-After") ?? 0)
  const bodySeconds = Number(body.retry_after ?? 0)
  const retryAfter = Number.isFinite(bodySeconds) && bodySeconds > 0
    ? Math.ceil(bodySeconds)
    : Number.isFinite(headerSeconds) && headerSeconds > 0 ? Math.ceil(headerSeconds) : null
  const message = typeof body.message === "string" ? body.message : fallback
  return new ReportDownloadError(message, response.status, retryAfter)
}

/** POSTs to an IPO form generator and saves the returned DOCX under the server's filename. */
async function downloadIpoForm(endpoint: string, body: unknown, fallbackName: string): Promise<void> {
  const response = await fetch(`/api${endpoint}`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document, application/json',
      'X-XSRF-TOKEN': getCsrfToken(),
    },
    credentials: 'same-origin',
    body: JSON.stringify(body),
  })
  if (!response.ok) {
    const data = await response.json().catch(() => ({})) as { message?: string; errors?: Record<string, string[]> }
    const fieldError = data.errors ? Object.values(data.errors)[0]?.[0] : undefined
    throw new Error(fieldError || data.message || `Form generation failed (${response.status})`)
  }
  const disposition = response.headers.get('Content-Disposition') ?? ''
  const name = /filename="?([^";]+)"?/i.exec(disposition)?.[1] ?? fallbackName
  const url = URL.createObjectURL(await response.blob())
  const link = document.createElement('a')
  link.href = url
  link.download = name
  link.click()
  URL.revokeObjectURL(url)
}

export type { User, Client, Project, Task, Invoice, Employee, PaginatedResponse, SearchResult, Quotation, AuditLog, PatentInvoiceIn, ProjectTab, CodeRow, CodeRenameImpact, CodeRenameResult, CodeMergeAvailable, CodeMergeImpact, CodeMergeResult }

export type LegalSlug = 'privacy' | 'terms'
export interface MaintenanceState { enabled: boolean; title: string; tagline: string; message: string; contact: string }
export interface SiteAdminState {
  badge: string
  maintenance: MaintenanceState
  pages: Record<LegalSlug, { html: string; customized: boolean; updated_at: string | null }>
}

export interface ReminderProfile {
  id: number
  name: string
  frequency: 'daily' | 'weekly' | 'monthly'
  timezone: string
  send_time: string
  horizon_days: number
  recipients: string[]
  filters: Record<string, string | number | boolean | null>
  columns: string[]
  color_bands: { red: number; amber: number }
  send_empty: boolean
  email_enabled: boolean
  in_app_enabled: boolean
  critical_alerts_enabled: boolean
  active: boolean
}

export interface DocketWorklistItem {
  id: number
  title: string
  statutory_due_date: string
  operational_due_date: string
  days_remaining: number
  band: 'overdue' | 'red' | 'amber' | 'green'
  risk_level: string
  review_status: string
  rule_code: string | null
  record: { id: number; code: string; type: string; title: string } | null
  project: { id: number; docket_number: string; name: string } | null
  client: { id: number; code: string; name: string } | null
}

export interface ZohoBooksCase {
  project_id: number
  docket_number: string
  source: 'uin' | 'docket'
}

export interface ZohoBooksRecord {
  number: string | null
  date: string | null
  status: string | null
  total: number
  balance: number | null
  url: string | null
  application_no: string | null
  patent_office: string | null
  case: ZohoBooksCase | null
}

export interface ZohoClientSummary {
  outstanding_balance: number
  opening_balance: number
  total_receivables: number
  opening_balances: Array<{ id: number; customer_name: string | null; balance_date: string | null; amount: number; balance: number; currency: string; source: string }>
  invoices: ZohoBooksRecord[]
  estimates: ZohoBooksRecord[]
}

export interface ZohoOpeningBalanceRow {
  id: number; zoho_contact_id: string; client_id: number | null; customer_name: string | null; client_code: string | null;
  balance_date: string | null; amount: number; balance: number; currency: string; source: string; synced_at: string | null;
}

export interface ZohoAuditMonitoring {
  scope: string
  budget: {
    used: number; limit: number; remaining: number; nightly_limit: number
    pools: Record<string, { used: number; limit: number; remaining: number }>
    evening_used: number; addon_limit: number; addon_used: number
  }
  cycle: { started_at: string | null; completed_at: string | null; pause_reason: string | null; evening_eligible_date: string | null } | null
  pending_snapshots: number
  progress: Array<{ resource: string; next_page: number; started_at: string | null; completed_at: string | null }>
  recent_runs: Array<{ id: number; status: string; summary: string | null; created_at: string }>
}

export interface ZohoControlPanel {
  scope: string
  plan_mode: string
  polling_interval_minutes: number
  budget: ZohoAuditMonitoring['budget']
  last_successful_poll: string | null
  waiting: { quote_exports: number; webhook_events: number; stale_records: number }
  duplicate_prevention_checks: number
  conflicts: Array<{ id: number; subject_type: string; subject_id: number | null; metadata: Record<string, unknown> | null; created_at: string }>
  portal_events: Array<{ id: number; action: string; subject_type: string; subject_id: number | null; metadata: Record<string, unknown> | null; created_at: string }>
  poll_events: Array<{ id: number; event_type: string; status: string; summary: string | null; payload: unknown; created_at: string }>
  quote_exports: Array<{ id: number; source_type: string; source_id: number; client_id: number | null; project_id: number | null; reference: string; estimate_id: string | null; state: string; updated_at: string }>
  stale_sla_records: number
}

export interface ZohoAllRow {
  can_refresh: boolean
  duplicate_number: boolean
  id: number
  type: 'invoice' | 'quote'
  number: string | null
  client: string | null
  client_code: string | null
  project_id: number | null
  docket_number: string | null
  project_name: string | null
  date: string | null
  due_date: string | null
  status: string | null
  total: number
  balance: number | null
  currency: string
  url: string | null
  match_source: 'uin' | 'docket' | 'uin_prefix' | 'client_uin' | 'app_number' | 'manual' | 'export' | null
  synced_at: string | null
}

export interface FinancialAnalyticsSource {
  invoice_count: number; quote_count: number; billed: number; collected: number; outstanding: number;
  opening_balance: number; total_receivables: number;
  collection_rate: number; overdue_count: number; converted_quote_count: number; conversion_rate: number;
  monthly: Array<{ month: string; billed: number; collected: number }>;
}
export interface FinancialAnalytics {
  currency: 'INR'; generated_at: string;
  portal: FinancialAnalyticsSource; zoho: FinancialAnalyticsSource;
  quotes?: { unpaid_count: number; unpaid_value: number }
  receivables?: { invoices: number; quotes: number; opening: number; total: number }
  ageing?: { key: string; band: string; invoices: number; quotes: number }[]
  costs?: { unbilled: number; to_review: number; unassigned: number } | null
  comparison: { portal_invoice_count: number; zoho_invoice_count: number; linked_zoho_invoice_count: number; unlinked_zoho_invoice_count: number; portal_billed: number; zoho_billed: number; billed_difference: number; portal_outstanding: number; zoho_outstanding: number; zoho_opening_balance: number; zoho_total_receivables: number; outstanding_difference: number };
}

/** A client's portal login (Client Portal page, client panel Users tab). Access is fixed by designation. */
export type PortalDesignation = "Manager" | "CFO" | "CTO" | "Accounts Person" | "Inventor" | "Other"
export interface PortalUser {
  id: number
  name: string
  email: string
  phone: string | null
  role: string
  designation: PortalDesignation | string | null
  /** The designation record (ready-made or the client's own) and the access its boxes give. */
  designation_id?: number | null
  permissions?: string[]
  access: string
  is_primary: boolean
  status: string
  created_at: string | null
  /** Already linked to one of the client's inventor records. */
  is_inventor?: boolean
}
export interface NewPortalUser {
  name: string
  email: string
  phone?: string
  designation: PortalDesignation
  /** A designation by id (ready-made or the client's own); overrides the name. */
  designation_id?: number | null
  password: string
  /** An Inventor login's Form 1 particulars (address required); also saved to the Inventors tab. */
  inventor?: Omit<InventorInput, 'client_id' | 'full_name' | 'email' | 'phone'>
}

/** One uploaded Zoho export file: what is new / changed / identical in the portal. */
export interface ZohoExportReport {
  file: string
  kind: 'invoices' | 'quotes' | 'payments' | 'creditnotes' | 'contacts' | 'bills' | 'expenses'
  documents: number
  new: number
  changed: number
  identical: number
  changes: Array<{ number: string; what: string[] }>
  cross_check: Array<{ number: string; zoho_office_fee: number; portal_office_fee: number; zoho_service_fee: number; portal_service_fee: number }>
  totals: { total: number; balance: number }
  /** Records the portal has that this export does not (removed only for a full export, when plausible). */
  missing?: number
  missing_sample?: string[]
  /** Invoices / quotes dated after the export's newest record: kept, since the file predates them. */
  newer_than_export?: number
  export_latest_date?: string | null
  removable?: boolean
  removed?: number
  /** Contacts: customers with no portal client linked (shown only). */
  unlinked?: number
  /** Bills / expenses: costs not tied to a case, and overhead lines left out. */
  unassigned?: number
  skipped_overhead?: number
}
export type ZohoExportLastImport = Partial<Record<ZohoExportReport['kind'], { at: string; by: string; file: string; documents: number }>>
export interface UsdImportReport {
  format: 'form' | 'register'
  rows: number
  new: number
  changed: number
  identical: number
  case_unmatched: number
  applied: boolean
  skipped: { line: string; number: string | null; reason: string }[]
  skipped_count: number
  blocked: { line: string; number: string; reason: string }[]
  blocked_count: number
  unmatched: { line: string; number: string; client: string }[]
  by_currency: Record<string, { count: number; total: number }>
  rate_missing: number
  rates_added: number
}
export interface UsdImportPreview { token: string; file: string; report: UsdImportReport }

export interface ZohoExportResult {
  reports: ZohoExportReport[]
  last_import?: ZohoExportLastImport
  reconciliation: {
    invoices?: { export: { count: number; billed: number; outstanding: number; collected: number }; portal: { count: number; billed: number; outstanding: number; collected: number } }
    quotes?: { export: { count: number; total: number }; portal: { count: number; total: number } }
  }
}

export interface DashboardFinance {
  billed: number
  collected: number
  outstanding: number
  /** Paid (invoices + open quotes) against invoices billed + open quotes. */
  rate: number
  rate_detail?: { invoiced: number; quoted: number; base: number; paid_invoices: number; paid_quotes: number; paid: number; rate: number }
  ageing: Array<{ key: string; label: string; amount: number; count: number }>
  monthly: Array<{ month: string; key: string; billed: number; collected: number; prev_billed: number }>
  recent: Array<{ id: number; source: string; number: string | null; client: string | null; client_id: number | null; date: string | null; due_date: string | null; amount: number; outstanding: number; state: string; overdue: boolean }>
  top_clients: Array<{ client_id: number; name: string; client_code: string | null; outstanding: number; invoices: number }>
  forecast: Array<{ month: string; key: string; invoices: number; renewals: number }>
  breakdown: { services: Array<{ code: string; billed: number }>; offices: Array<{ code: string; billed: number }> }
  funnel: Array<{ stage: string; count: number; amount: number }>
  unbilled: { count: number; items: Array<{ id: number; docket_number: string; project_name: string | null; service_code: string | null; status: string; client: string | null }> }
}

export interface CaseHealth { score: number; level: "good" | "watch" | "risk"; reasons: string[] }
export interface CaseInsightsData {
  health: CaseHealth | null
  journey: {
    stages: Array<{ id: number; name: string; status: string; started: string | null; ended: string | null; due: string | null }>
    milestones: Array<{ label: string; date: string }>
    upcoming: Array<{ id: number; title: string; date: string }>
  }
  checklist: Array<{ key: string; label: string; present: boolean }>
}
export interface PortfolioInsights {
  health: Record<number, CaseHealth>
  stuck: Array<{ id: number; docket_number: string | null; project_name: string | null; client: string | null; stage: string; days: number; target: number; over: number }>
  changes: Array<{ at: string; kind: "stage" | "deadline" | "invoice" | "payment"; text: string; project_id: number | null; docket_number: string | null }>
}

export interface IpAssetProgress {
  percent: number; milestone: string; milestone_label: string; next_label: string | null
  elapsed_days: number | null; typical_days: number | null; timeline_percent: number | null
  milestones: { key: string; label: string; percent: number; reached: boolean }[]
}
export interface IpAssetEntry {
  project_id: number; office: string; invention_number: string | null; title: string | null; docket_number: string | null
  filing_date: string | null; figure_url: string | null; has_showcase: boolean
  grant_number?: string | null; grant_date?: string | null
  stage?: string | null; progress?: IpAssetProgress
}
export interface IpAssetsResponse { granted: IpAssetEntry[]; in_progress: IpAssetEntry[] }
export interface IpAssetShowcase {
  figure_url: string | null; abstract: string | null; applications: string | null; advantages: string | null; uniqueness: string | null; claims: string | null
  published: boolean; ai_drafted_at: string | null
  figures: { id: number; url: string; caption: string | null }[]
}
export interface IpAssetDetail {
  project_id: number; invention_number: string | null; title: string | null; office: string; technology_field: string | null
  offices: { office: string; status: string; grant_number: string | null; grant_date: string | null; project_id: number }[]
  showcase: IpAssetShowcase | null
}

export interface PaymentDetails {
  account_name: string | null; bank_name: string | null; account_number: string | null; ifsc: string | null
  swift: string | null; branch: string | null; upi_id: string | null; note: string | null
  upi_qr_url: string | null; razorpay_enabled: boolean; razorpay_mode: 'test' | 'live'
  razorpay_key_id: string | null; razorpay_key_secret?: string | null; razorpay_webhook_secret?: string | null
  razorpay_configured: boolean; razorpay_fee_notice: string
  usd_bank?: { account_name?: string; bank_name?: string; account_number?: string; swift?: string; iban?: string; branch?: string; address?: string; note?: string } | null
}
/** What a service code means, in plain words (App\Support\ServiceExplainer). */
export interface ServiceInfo { code: string; label: string; what: string; why: string | null; office: string | null }

export interface ClientHubData {
  client: { id: number; name: string; client_code: string | null }
  approvals: Array<{ id: number; kind: string | null; title: string; description: string | null; project_id: number | null; docket_number: string | null; submitted: string | null; service?: ServiceInfo | null }>
  quotes: Array<{ id: number; number: string | null; project_id: number | null; date: string | null; amount: number; currency: string; title?: string | null; service?: ServiceInfo | null }>
  renewals: Array<{
    id: number | null; renewal_id: number; docket_number: string | null; project_name: string | null; application_number: string | null
    patent_office_code: string | null; label: string; renewal_year: number; due_date: string; days: number
    estimate: { amount: number; currency: string } | null; grace_ends_on: string | null; title: string | null; years_left: number | null
    decision: "renew" | "lapse" | "ask" | null; decision_note: string | null; decided_at: string | null; service?: ServiceInfo | null
  }>
  invoices: Array<{ id: number; number: string | null; project_id: number | null; outstanding: number; due_date: string | null; overdue: boolean; status: string; currency: string; payment_status: string | null; service?: ServiceInfo | null }>
  counts: { approvals: number; quotes: number; renewals: number; invoices: number }
  payment_details: PaymentDetails
  can_decide: boolean
  can_renew?: boolean
}

export interface TeamInsights {
  workload: Array<{ user_id: number; name: string; pcm: number; scm: number; pr: number; total: number; overdue: number }>
  heatmap: { start: string; days: Record<string, number>; overdue: number }
  leaderboard: Array<{ user_id: number; name: string; stages: number; deadlines: number; score: number }> | null
}
export interface ClientTipRow { id: number; client_id: number; rule: string; window_days: number; title: string; body: string; status: string; created_at: string; client?: { company_name?: string | null; legal_name?: string | null; client_code?: string | null } }
export interface CapacityWeek { week_start: string; capacity_hours: number; task_hours: number; deadline_hours: number; demand_hours: number; utilization: number; leave_days: number }
export interface CapacityPerson { user_id: number; name: string; role: string | null; overloaded: boolean; weeks: CapacityWeek[] }
export interface CapacityData { people: CapacityPerson[]; weeks: string[]; team: { capacity_hours: number; demand_hours: number; utilization: number; people_short: number; weeks: number }; overload_over: number; computed_at: string | null }
export interface SkillDef { id: number; category: string; code: string; name: string }
export interface PersonSkillRow { skill_id: number; name: string; category: string; level: number; source: 'self' | 'manager' | 'derived'; verified: boolean }
export interface MySkillsData { skills: PersonSkillRow[]; evidence: { skill_id: number; name: string; category: string; matters: number; hours: string; last_worked_on: string | null }[] }
export interface SkillPerson { type: 'user' | 'contractor'; id: number; name: string; role: string; skills: PersonSkillRow[] }
export interface SkillPeopleData { people: SkillPerson[]; consultants: SkillPerson[] }
export interface ForecastItem { invoice_id: number; invoice_uin: string | null; invoice_date: string | null; client_id: number; client_code: string | null; company_name: string | null; legal_name: string | null; amount_inr: string; due_on: string; predicted_date: string; slow_date: string; probability_late: string; confidence: string; basis: string; sample_size: number; promise_broken: boolean | number; priority: string }
export interface CollectionsForecastData { items: ForecastItem[]; inflow: Record<string, number>; totals: { open_amount: number; overdue_amount: number; likely_late_amount: number; broken_promises: number }; computed_at: string | null }
export interface ClientHealthRow { client_id: number; client_code: string | null; company_name: string | null; legal_name: string | null; score: number; previous_score: number | null; components: Record<string, number | null>; at_risk: boolean | number; growth_opportunity: boolean | number; reasons: string[]; computed_at: string }
export interface ClientHealthData { data: ClientHealthRow[]; summary: { at_risk: number; growth: number; scored: number }; weights: Record<string, number>; computed_at: string | null }
export interface TurnaroundRow { office: string; service_code: string; stage: string; samples: number; median_days: string; p25_days: string; p75_days: string; p90_days: string; planned_days: string | null }
export interface TurnaroundData { data: TurnaroundRow[]; min_samples: number; window_months: number; computed_at: string | null; quality: { completed_stages: number; usable_stages: number; usable_pct: number } }
export interface SavedViewRow { id: number; name: string; filters: Record<string, unknown> }
export type NotificationChannelChoice = 'in_app' | 'email' | 'both' | 'digest' | 'off'
export interface QuietHours { enabled: boolean; start: string; end: string }
export interface NotificationChannelPrefs { categories: Record<string, string>; channels: Record<string, NotificationChannelChoice>; quiet_hours: QuietHours; timezone: string }

/** Six-month KPI trend lines (oldest first). */
export interface DashboardTrends {
  months: string[]
  opened: number[]
  collected: number[]
  billed: number[]
  quoted: number[]
}

/** Settings → System → Open access switches (App\Support\DataAccess). */
export interface OpenAccess { clients: boolean; cases: boolean; portal: boolean; updated_by?: string | null; updated_at?: string | null }

export interface BulkResult {
  ok: number
  failed: number
  results: { id: number; ok: boolean; label?: string; error?: string }[]
}

export interface ServiceChangePreview {
  from_service: string
  from_docket: string
  docket: string | null
  docket_error: string | null
  workflow: string
  stages: { name: string; status: string }[]
  lands_on: string | null
}

export interface SalarySheetRow {
  id: number; code: string; name: string; designation: string | null
  base_pay: number; hra: number
  pending: { id: number; new_base_pay: number; new_hra: number | null; effective_period: string } | null
  amounts: Record<string, number>; gross: number; ctc: number
}
export interface SalarySheet { month: string; columns: { code: string; name: string; category: string }[]; rows: SalarySheetRow[] }
export interface EmployeeSalary {
  base_pay: number; hra: number; as_of: string
  revisions: { id: number; previous_base_pay: number; new_base_pay: number; new_hra: number | null; effective_period: string; status: string; reason: string | null; requested_by: string | null; approved_by: string | null }[]
}

export interface ManualPayslipInput {
  period: string
  lop_days?: number | null
  tds?: number | null
  health_insurance?: number | null
  other_deductions?: number | null
  /** One-off earnings paid on this payslip; they count in gross. */
  conveyance_allowance?: number | null
  festive_bonus?: number | null
}

export interface ManualPayslipPreview {
  period: string
  fields: Record<string, number | string | null>
  components: { code: string; name: string; category: string; amount: number }[]
  loan_deduction: number
  existing: { payslip_id: number; run_id: number; run_type: string; run_status: string } | null
}

/** What the invoice / quotation form can fill once a client (and then a case) is chosen. */
export interface DocumentPrefill {
  client: { id: number; code: string; name: string; circle: string | null; payment_terms: string | null; account_manager_id: number | null; account_manager_name: string | null; state_of_supply: string | null; country: string | null; is_usd: boolean }
  projects: { id: number; docket_number: string; project_name: string | null; invention_number: string | null; patent_office_code: string | null; service_code: string | null }[]
  case: {
    project_id: number; docket_number: string; invention_number: string | null; patent_office_code: string | null; service_code: string | null; title: string | null; first_inventor: string | null
    application_number: string | null; circle: string | null; client_manager_id: number | null; client_reference: string | null
    fees: { patent_office_fees: number; service_fees: number; other_expenses: number; discount_percentage: number; from: string } | null
  } | null
  inventors: { id: number; full_name: string }[]
  entered_by: { id: number; name: string }
  rate: { rate: number; raw_rate: number; rate_date: string; source: string; stale: boolean; manual: boolean } | null
  defaults: { forex_charge_pct: number; lut_number: string | null; sac_code: string | null; place_of_supply: string | null }
}

export interface UsdPayment {
  id: number; payment_date: string; amount: number | string; currency: string; exchange_rate: number | string; amount_bcy: number | string
  payment_mode: string | null; reference: string | null; firc_number: string | null; firc_date: string | null; remittance_reference: string | null
  bank_charges: number | string | null; voided_at: string | null; void_reason: string | null
}

export const api = {
  async request<T>(endpoint: string, options: RequestInit = {}): Promise<T> {
    const method = (options.method || 'GET').toUpperCase()
    const headers: Record<string, string> = {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...(options.headers as Record<string, string> || {}),
    }
    if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
      headers['X-XSRF-TOKEN'] = getCsrfToken()
    }
    const response = await fetch(`/api${endpoint}`, {
      ...options, headers, credentials: 'same-origin',
    })
    if (!response.ok) {
      if (response.status === 401) {
        const body = await response.clone().json().catch(() => ({})) as { reason?: string }
        window.location.href = body.reason === 'idle' ? '/login?reason=idle' : '/login'
        return null as unknown as T
      }
      if (response.status === 503) {
        const body = await response.clone().json().catch(() => ({})) as { maintenance?: boolean }
        // Maintenance mode was switched on while this tab was open: reload to show the maintenance page.
        if (body.maintenance) { window.location.reload(); return null as unknown as T }
      }
      const errData = await response.json().catch(() => ({}))
      // Laravel validation errors carry a generic "message" ("The given data was
      // invalid.") plus a field-keyed "errors" map with the actual specific text —
      // prefer the specific message when present so e.g. business-rule conflicts
      // (duplicate tab codes, wrong current password, ...) are visible to the user.
      const fieldErrors = (errData as { errors?: Record<string, string[]> }).errors
      const firstFieldError = fieldErrors ? Object.values(fieldErrors)[0]?.[0] : undefined
      throw new Error(firstFieldError || (errData as { message?: string }).message || `Request failed: ${response.status}`)
    }
    return response.json()
  },

  // ── Global search ──
  async globalSearch(q: string): Promise<{ results: SearchResult[]; total: number }> {
    return this.request(`/search?q=${encodeURIComponent(q)}`)
  },

  // ── Users ──
  async getUsers(): Promise<User[]> { return this.request('/users') },
  /** Firm staff only (Client Manager and similar pickers), never client or inventor logins. */
  async getStaffPickerUsers(): Promise<User[]> { return this.request('/users?staff=1') },

  // ── Dashboard ──
  /** Dashboard → Financial tab: totals, ageing, 12 months, recent invoices, top clients (portal register). */
  async getDashboardFinance(): Promise<DashboardFinance> {
    return this.request('/dashboard/finance')
  },
  /** Open docket deadlines in a dashboard risk bucket. */
  async getDashboardDeadlines(bucket: 'overdue' | 'next_7_days' | 'unreviewed' | 'critical' | 'day', date?: string, owner?: 'us' | 'client'): Promise<any[]> {
    return this.request(`/dashboard/deadlines?bucket=${bucket}${date ? `&date=${date}` : ''}${owner ? `&owner=${owner}` : ''}`)
  },
  async getTeamInsights(): Promise<TeamInsights> { return this.request('/dashboard/team') },
  async getTeamCases(userId: number): Promise<Array<{ id: number; docket_number: string | null; project_name: string | null; client: string | null; status: string; hard_deadline: string | null; as: string }>> {
    return this.request(`/dashboard/team/${userId}/cases`)
  },
  async getSavedViews(page: string): Promise<SavedViewRow[]> { return this.request(`/saved-views?page=${page}`) },
  async saveView(page: string, name: string, filters: Record<string, unknown>): Promise<SavedViewRow> {
    return this.request('/saved-views', { method: 'POST', body: JSON.stringify({ page, name, filters }) })
  },
  async deleteSavedView(id: number): Promise<{ ok: boolean }> { return this.request(`/saved-views/${id}`, { method: 'DELETE' }) },
  async getNotificationChannels(): Promise<NotificationChannelPrefs> { return this.request('/settings/notification-channels') },
  async updateNotificationChannels(change: { channels?: Record<string, string>; quiet_hours?: Partial<QuietHours> }): Promise<NotificationChannelPrefs> {
    return this.request('/settings/notification-channels', { method: 'PUT', body: JSON.stringify(change) })
  },
  async getDashboardQuoted(): Promise<any[]> { return this.request('/dashboard/drill/quoted') },
  async getDashboardTrends(): Promise<DashboardTrends> { return this.request('/dashboard/trends') },
  // ── Client hub (client users see their own client; staff pass clientId) ──
  async getClientHub(clientId?: number | null): Promise<ClientHubData> {
    return this.request(`/client-hub${clientId ? `?client_id=${clientId}` : ''}`)
  },
  async decideRenewal(scheduleId: number, decision: 'renew' | 'lapse' | 'ask', note?: string, clientId?: number | null): Promise<{ id: number; decision: string }> {
    return this.request(`/client-hub/renewals/${scheduleId}/decision${clientId ? `?client_id=${clientId}` : ''}`, { method: 'POST', body: JSON.stringify({ decision, note: note || null }) })
  },
  async askAboutItem(data: { kind: string; ref: string; project_id?: number; message: string }, clientId?: number | null): Promise<{ thread_id: number }> {
    return this.request(`/client-hub/comment${clientId ? `?client_id=${clientId}` : ''}`, { method: 'POST', body: JSON.stringify(data) })
  },
  async downloadClientScorecard(month: string, clientId?: number | null): Promise<void> {
    const q = new URLSearchParams({ month, ...(clientId ? { client_id: String(clientId) } : {}) })
    const response = await fetch(`/api/client-hub/scorecard?${q}`, { headers: { Accept: 'application/pdf' }, credentials: 'same-origin' })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Monthly report download failed')
    }
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')
    link.href = url
    link.download = `Monthly-Report-${month}.pdf`
    link.click()
    URL.revokeObjectURL(url)
  },
  /** Client statement (ledger) as PDF / Excel: "client" view to send, or "internal" with quotes. */
  async downloadClientStatement(clientId: number, format: 'pdf' | 'xlsx', view: 'plain' | 'client' | 'internal'): Promise<void> {
    const q = new URLSearchParams({ format, view })
    const response = await fetch(`/api/clients/${clientId}/statement?${q}`, { headers: { Accept: format === 'pdf' ? 'application/pdf' : 'application/octet-stream' }, credentials: 'same-origin' })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Statement download failed')
    }
    const name = /filename="([^"]+)"/.exec(response.headers.get('Content-Disposition') ?? '')?.[1] ?? `Statement.${format}`
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')
    link.href = url
    link.download = name
    link.click()
    URL.revokeObjectURL(url)
  },
  async getPaymentDetails(): Promise<PaymentDetails> { return this.request('/settings/payment-details') },
  async updatePaymentDetails(data: PaymentDetails): Promise<PaymentDetails> {
    return this.request('/settings/payment-details', { method: 'PUT', body: JSON.stringify(data) })
  },
  async uploadPaymentQr(file: File): Promise<PaymentDetails> {
    const formData = new FormData(); formData.append('qr', file)
    const response = await fetch('/api/settings/payment-details/qr', { method: 'POST', headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' }, credentials: 'same-origin', body: formData })
    if (!response.ok) { const body = await response.json().catch(() => ({})) as { message?: string }; throw new Error(body.message || 'QR upload failed') }
    return response.json() as Promise<PaymentDetails>
  },
  async getIpAssets(clientId?: number): Promise<IpAssetsResponse> { return this.request(`/ip-assets${clientId ? `?client_id=${clientId}` : ""}`) },
  async getIpAsset(projectId: number): Promise<IpAssetDetail> { return this.request(`/ip-assets/${projectId}`) },
  async updateIpAsset(projectId: number, data: Partial<Pick<IpAssetShowcase, "abstract" | "applications" | "advantages" | "uniqueness" | "claims" | "published">>): Promise<IpAssetDetail> {
    return this.request(`/ip-assets/${projectId}`, { method: "PUT", body: JSON.stringify(data) })
  },
  async uploadIpAssetFigure(projectId: number, file: File): Promise<IpAssetDetail> {
    const formData = new FormData(); formData.append("figure", file)
    const response = await fetch(`/api/ip-assets/${projectId}/figure`, { method: "POST", headers: { "X-XSRF-TOKEN": getCsrfToken(), Accept: "application/json" }, credentials: "same-origin", body: formData })
    if (!response.ok) { const body = await response.json().catch(() => ({})) as { message?: string }; throw new Error(body.message || "Figure upload failed") }
    return response.json() as Promise<IpAssetDetail>
  },
  async removeIpAssetFigure(projectId: number): Promise<IpAssetDetail> { return this.request(`/ip-assets/${projectId}/figure`, { method: "DELETE" }) },
  async addIpAssetImages(projectId: number, files: File[], caption?: string): Promise<IpAssetDetail> {
    const formData = new FormData(); files.forEach((f) => formData.append("figures[]", f)); if (caption) formData.append("caption", caption)
    const response = await fetch(`/api/ip-assets/${projectId}/gallery`, { method: "POST", headers: { "X-XSRF-TOKEN": getCsrfToken(), Accept: "application/json" }, credentials: "same-origin", body: formData })
    if (!response.ok) { const body = await response.json().catch(() => ({})) as { message?: string }; throw new Error(body.message || "Image upload failed") }
    return response.json() as Promise<IpAssetDetail>
  },
  async deleteIpAssetImage(projectId: number, imageId: number): Promise<IpAssetDetail> { return this.request(`/ip-assets/${projectId}/gallery/${imageId}`, { method: "DELETE" }) },
  async getRazorpayConfig(): Promise<PaymentDetails & { razorpay: { enabled: boolean; mode: 'test' | 'live'; key_id: string | null; fee_notice: string } }> {
    return this.request('/payments/razorpay/config')
  },
  async createRazorpayOrder(invoiceId: number): Promise<{ order_id: string; amount_paise: number; currency: string; key_id: string; name: string; description: string; fee_notice: string; invoice_amount: number; fee_amount: number; checkout_amount: number }> {
    return this.request('/payments/razorpay/orders/' + invoiceId, { method: 'POST' })
  },
  async verifyRazorpayPayment(data: { razorpay_order_id: string; razorpay_payment_id: string; razorpay_signature: string }): Promise<{ ok: boolean; message: string }> {
    return this.request('/payments/razorpay/verify', { method: 'POST', body: JSON.stringify(data) })
  },
  async getPortfolioInsights(params: Record<string, string | number | undefined> = {}): Promise<PortfolioInsights> {
    const q = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined && v !== '').map(([k, v]) => [k, String(v)]))
    return this.request(`/patent-portfolio/insights${q.toString() ? `?${q}` : ''}`)
  },
  /** Firm-wide switches (weekly digest, leaderboard); only a super admin can change them. */
  async getSwitches(): Promise<Record<string, boolean> & { idle_timeout_minutes?: number }> { return this.request('/settings/switches') },
  async updateSwitches(data: Record<string, boolean | number>): Promise<Record<string, boolean> & { idle_timeout_minutes?: number }> {
    return this.request('/settings/switches', { method: 'PUT', body: JSON.stringify(data) })
  },
  async getDashboardCollected(month?: string): Promise<any[]> {
    return this.request(`/dashboard/drill/collected${month ? `?month=${month}` : ''}`)
  },
  async getDashboardMetrics(roleFilter?: string): Promise<DashboardMetrics> {
    const q = roleFilter && roleFilter !== 'all' ? `?role_filter=${roleFilter}` : ''
    return this.request(`/dashboard/metrics${q}`)
  },

  // ── Clients ──
  async getClientStats(): Promise<{ total: number; active: number; inactive: number; prospect: number; b2b: number; b2c: number; export: number; unregistered: number }> {
    return this.request('/clients/stats')
  },
  async getProjectStats(roleFilter?: string, tab?: string, section?: 'projects' | 'renewals'): Promise<{ total: number; open: number; in_progress: number; on_hold: number; overdue: number }> {
    const params = new URLSearchParams()
    if (roleFilter && roleFilter !== 'all') params.set('role_filter', roleFilter)
    if (tab) params.set('tab', tab)
    if (section) params.set('section', section)
    const q = params.toString()
    return this.request(`/projects/stats${q ? `?${q}` : ''}`)
  },
  // ── Work-stage log (case Lifecycle tab) ──
  async getStageEvents(projectId: number | string): Promise<{ events: StageEvent[]; suggestions: StageDateSuggestion[]; can_record: boolean }> {
    return this.request(`/projects/${projectId}/stage-events`)
  },
  async recordStageEvent(projectId: number | string, data: { stage_id: number; event: 'started' | 'completed'; event_date: string; notes?: string | null }): Promise<{ ok: boolean }> {
    return this.request(`/projects/${projectId}/stage-events`, { method: 'POST', body: JSON.stringify(data) })
  },
  async backlogStageDates(projectId: number | string, rows: Array<{ stage_id: number; completed_on?: string | null; started_on?: string | null }>): Promise<{ ok: boolean; dates: number }> {
    return this.request(`/projects/${projectId}/stage-events/bulk`, { method: 'PUT', body: JSON.stringify({ rows }) })
  },
  async deleteStageEvent(eventId: number): Promise<{ ok: boolean }> {
    return this.request(`/stage-events/${eventId}`, { method: 'DELETE' })
  },
  async getMatterWorkspace(projectId: number | string): Promise<MatterWorkspace> {
    const response = await this.request<MatterWorkspaceResponse>(`/projects/${projectId}/workspace`)
    return response.data
  },
  async verifyClientEntity(id: number | string): Promise<{
    gstin?: { status: string; message: string; matches?: { name: string; address: string }; fetched?: { name: string | null; address: string | null } }
    cin?: { status: string; message: string; matches?: { name: string; address: string }; fetched?: { name: string | null; address: string | null } }
  }> {
    return this.request(`/clients/${id}/verify-entity`, { method: 'POST' })
  },
  async getClients(params?: string | URLSearchParams): Promise<PaginatedResponse<Client>> {
    let query = '';
    if (params instanceof URLSearchParams) {
      query = '?' + params.toString();
    } else if (typeof params === 'string') {
      query = `?search=${encodeURIComponent(params)}`;
    }
    return this.request(`/clients${query}`);
  },
  async getAllClients(search?: string): Promise<Client[]> {
    const perPage = 2000
    let page = 1
    let allClients: Client[] = []

    while (true) {
      const params = new URLSearchParams({
        per_page: String(perPage),
        page: String(page),
      })
      if (search) params.set('search', search)

      const response = await this.getClients(params)
      allClients = allClients.concat(response.data ?? [])

      if (!response.has_more || page >= response.last_page) break
      page += 1
    }

    return allClients
  },
  async getClient(id: number | string): Promise<Client> { return this.request(`/clients/${id}`) },
  async createClient(data: Partial<Client>): Promise<Client> {
    return this.request('/clients', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateClient(id: number | string, data: Partial<Client>): Promise<Client> {
    return this.request(`/clients/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteClient(id: number | string): Promise<{ message: string }> {
    return this.request(`/clients/${id}`, { method: 'DELETE' })
  },
  async importClients(formData: FormData): Promise<{ imported: number; skipped: number; errors: string[] } | { requires_confirmation: true; duplicates: { line: number; name: string; reason: string }[] }> {
    const response = await fetch('/api/clients/import', {
      method: 'POST',
      headers: { 'Accept': 'application/json', 'X-XSRF-TOKEN': getCsrfToken() },
      body: formData,
      credentials: 'same-origin',
    })
    if (!response.ok) {
      if (response.status === 401) { window.location.href = '/login'; return null as any }
      const errData = await response.json().catch(() => ({}))
      throw new Error((errData as { message?: string }).message || `Import failed: ${response.status}`)
    }
    return response.json()
  },
  async addClientContact(id: number | string, data: Partial<ClientContact>): Promise<ClientContact> {
    return this.request(`/clients/${id}/contacts`, { method: 'POST', body: JSON.stringify(data) })
  },

  // ── Cases / Projects ──
  async getProjects(search?: string, roleFilter?: string): Promise<Project[]> {
    const params = new URLSearchParams({ per_page: '500' })
    if (search) params.set('search', search)
    if (roleFilter && roleFilter !== 'all') params.set('role_filter', roleFilter)
    const res = await this.request<PaginatedResponse<Project> | Project[]>(`/projects?${params.toString()}`)
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Project>).data ?? [])
  },
  async getProjectsPaged(params?: URLSearchParams): Promise<PaginatedResponse<Project>> {
    const query = params ? '?' + params.toString() : ''
    return this.request(`/projects${query}`)
  },
  // Unpaginated (capped at 20000), same filters as getProjectsPaged — for "export everything
  // matching the current view" rather than just the visible page.
  async getProjectsExport(params?: URLSearchParams): Promise<Project[]> {
    const p = new URLSearchParams(params)
    p.set('export', '1')
    const res = await this.request<{ data: Project[] }>(`/projects?${p.toString()}`)
    return res.data ?? []
  },
  async getProject(id: number | string): Promise<Project> { return this.request(`/projects/${id}`) },
  async createProject(data: Partial<Project>): Promise<Project> {
    return this.request('/projects', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateProject(id: number | string, data: Partial<Project>): Promise<Project> {
    return this.request(`/projects/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteProject(id: number | string): Promise<{ message: string }> {
    return this.request(`/projects/${id}`, { method: 'DELETE' })
  },
  async updateProjectStage(id: number | string, stageName: string): Promise<Project> {
    return this.request(`/projects/${id}/stage`, { method: 'POST', body: JSON.stringify({ stage_name: stageName }) })
  },
  async createFamilyEngagement(familyId: number | string, data: {
    source_project_id: number
    patent_office_code: string
    service_code: string
    application_number?: string
    complete_source?: boolean
    filing_date?: string
    note?: string
  }): Promise<{ message: string; project: Project }> {
    return this.request(`/invention-families/${familyId}/engagements`, { method: 'POST', body: JSON.stringify(data) })
  },

  // ── Trademark mark details + logo ──
  async getProjectTrademark(projectId: number | string): Promise<TrademarkDetails | null> {
    const res = await this.request<{ data: TrademarkDetails | null }>(`/projects/${projectId}/trademark`)
    return res.data
  },
  async updateProjectTrademark(projectId: number | string, data: TrademarkInput): Promise<TrademarkDetails> {
    const res = await this.request<{ data: TrademarkDetails }>(`/projects/${projectId}/trademark`, { method: 'PUT', body: JSON.stringify(data) })
    return res.data
  },
  async uploadTrademarkMark(projectId: number | string, file: File): Promise<TrademarkDetails> {
    const formData = new FormData()
    formData.append('image', file)
    const response = await fetch(`/api/projects/${projectId}/trademark/mark-image`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Logo upload failed')
    }
    return ((await response.json()) as { data: TrademarkDetails }).data
  },
  // ── Registered Patent Agent signature (HRMS → Employees → Edit; PNG/JPG up to 2 MB) ──
  /** Object URL of the stored signature, or null when none is uploaded (caller revokes it). */
  async agentSignatureObjectUrl(employeeId: number): Promise<string | null> {
    const response = await fetch(`/api/hrms/employees/${employeeId}/agent-signature`, { credentials: 'same-origin', headers: { Accept: 'image/*' } })
    if (response.status === 404) return null
    if (!response.ok) throw new Error('Could not load the signature')
    return URL.createObjectURL(await response.blob())
  },
  async uploadAgentSignature(employeeId: number, file: File): Promise<{ has_signature: boolean }> {
    const formData = new FormData()
    formData.append('signature', file)
    const response = await fetch(`/api/hrms/employees/${employeeId}/agent-signature`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      const errors = (err as { errors?: Record<string, string[]> }).errors
      throw new Error(errors?.signature?.[0] || (err as { message?: string }).message || 'Signature upload failed')
    }
    return (await response.json()) as { has_signature: boolean }
  },
  /** Zoho Books export files (Invoice / Quote / Customer Payment CSV): preview, nothing written. */
  async getZohoExportStatus(): Promise<{ last_import: ZohoExportLastImport }> {
    return this.request('/finance/zoho-export/status')
  },
  async previewZohoExport(files: File[]): Promise<ZohoExportResult & { token: string }> {
    const formData = new FormData()
    files.forEach((file) => formData.append('files[]', file))
    const response = await fetch('/api/finance/zoho-export/preview', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      const errors = (err as { errors?: Record<string, string[]> }).errors
      throw new Error(Object.values(errors ?? {})[0]?.[0] || (err as { message?: string }).message || 'Could not read the export files')
    }
    return (await response.json()) as ZohoExportResult & { token: string }
  },
  async importZohoExport(token: string, removeMissing = false): Promise<ZohoExportResult> {
    return this.request('/finance/zoho-export/import', { method: 'POST', body: JSON.stringify({ token, remove_missing: removeMissing }) })
  },
  async deleteAgentSignature(employeeId: number): Promise<{ has_signature: boolean }> {
    return this.request(`/hrms/employees/${employeeId}/agent-signature`, { method: 'DELETE' })
  },
  /** Object URL for an access-checked document (caller must URL.revokeObjectURL it). */
  async documentObjectUrl(path: string): Promise<string> {
    const response = await fetch(`/api/documents/view?path=${encodeURIComponent(path)}`, { credentials: 'same-origin' })
    if (!response.ok) throw new Error('Could not load file')
    return URL.createObjectURL(await response.blob())
  },

  // ── Docketing engine ──
  async getProjectDocket(projectId: number | string): Promise<any> {
    return this.request(`/projects/${projectId}/docket`)
  },
  async recordDocketEvent(projectId: number | string, data: { event_type: string; event_date: string; notes?: string }): Promise<any> {
    return this.request(`/projects/${projectId}/docket/events`, { method: 'POST', body: JSON.stringify(data) })
  },
  // Dedicated endpoint (not a plain docket event) — marks the renewal schedule Paid through
  // the given year, anchors later years to the payment date, advances the renewal pipeline
  // stages, and may auto-create the REN/RNF successor engagement on first use.
  async recordRenewalPaid(projectId: number | string, data: { paid_through_year: number; paid_date: string; notes?: string }): Promise<any> {
    return this.request(`/projects/${projectId}/docket/renewal-paid`, { method: 'POST', body: JSON.stringify(data) })
  },
  // A Grant/Refusal-order or stage-gated document upload prompt was skipped — tracks it as
  // a Task + daily reminder + in-app notification until a matching Document is uploaded.
  async requireDocument(projectId: number | string, data: { category: string; context_label: string }): Promise<{ ok: boolean }> {
    return this.request(`/projects/${projectId}/require-document`, { method: 'POST', body: JSON.stringify(data) })
  },
  async updateDocketEvent(eventId: number | string, data: { event_type: string; event_date: string; notes?: string | null }): Promise<any> {
    return this.request(`/docket/events/${eventId}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteDocketEvent(eventId: number | string): Promise<{ message: string }> {
    return this.request(`/docket/events/${eventId}`, { method: 'DELETE' })
  },
  async createDocketDeadline(projectId: number | string, data: { title: string; due_date: string; extended_due_date?: string | null; legal_basis?: string | null; notes?: string | null; risk_level: 'Low' | 'Medium' | 'High' | 'Critical' }): Promise<any> {
    return this.request(`/projects/${projectId}/docket/deadlines`, { method: 'POST', body: JSON.stringify(data) })
  },
  async updateDocketDeadline(deadlineId: number | string, data: { title?: string; due_date?: string; extended_due_date?: string | null; legal_basis?: string | null; notes?: string | null; risk_level?: 'Low' | 'Medium' | 'High' | 'Critical'; status?: string }): Promise<any> {
    return this.request(`/docket/deadlines/${deadlineId}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async deleteDocketDeadline(deadlineId: number | string): Promise<{ message: string }> {
    return this.request(`/docket/deadlines/${deadlineId}`, { method: 'DELETE' })
  },
  async getDeadlineRules(): Promise<any[]> {
    return this.request('/docket/rules')
  },
  async updateDeadlineRule(ruleId: number | string, status: 'Approved' | 'Retired'): Promise<any> {
    return this.request(`/docket/rules/${ruleId}`, { method: 'PATCH', body: JSON.stringify({ status }) })
  },
  async updateRenewal(renewalId: number | string, status: string): Promise<any> {
    return this.request(`/docket/renewals/${renewalId}`, { method: 'PATCH', body: JSON.stringify({ status }) })
  },
  // Manual renewal-year entry for cases outside the IN S.53 auto-generation path (e.g. non-IN jurisdictions).
  async addRenewal(projectId: number | string, data: { renewal_year: number; due_date: string }): Promise<any> {
    return this.request(`/projects/${projectId}/docket/renewals`, { method: 'POST', body: JSON.stringify(data) })
  },
  // Fields the IPO-style status view needs that nothing else auto-generates.
  async updateApplicationStatusFields(projectId: number | string, data: { application_type?: string | null; fer_reply_date?: string | null; certificate_issue_date?: string | null; post_grant_journal_date?: string | null; grant_number?: string | null }): Promise<any> {
    return this.request(`/projects/${projectId}/docket/application`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  // ── Renewal approve → invoice → proof → confirm loop (PatentInvoiceIn-backed) ──
  /** Quote-first billing: a payment arrived → create the tax invoice in Zoho and apply the payment. */
  async invoiceQuoteFromPayment(quoteId: number, zohoPaymentId: string): Promise<{ earmarked: number; invoice_id: string; applied: boolean; message: string }> {
    return withQuoteFirstReason((reason) => this.request(`/quotes/${quoteId}/invoice-from-payment`, { method: 'POST',
      body: JSON.stringify({ zoho_payment_id: zohoPaymentId, ...(reason ? { override_reason: reason } : {}) }) }))
  },
  async getPaymentsReceived(params?: URLSearchParams): Promise<any> {
    return this.request(`/payments-received${params ? `?${params.toString()}` : ''}`)
  },
  async getAdvanceQuotes(clientId: number): Promise<{ id: number; number: string; date: string | null; status: string; amount: number; advance_linked: number; net_due: number; title: string | null }[]> {
    return this.request(`/payments-received/quotes?client_id=${clientId}`)
  },
  async linkAdvanceToQuote(paymentId: string, data: { quote_id: number; amount: number; note?: string }): Promise<unknown> {
    return this.request(`/payments-received/${encodeURIComponent(paymentId)}/links`, { method: 'POST', body: JSON.stringify(data) })
  },
  async unlinkAdvance(linkId: number): Promise<unknown> {
    return this.request(`/advance-links/${linkId}`, { method: 'DELETE' })
  },
  async getPendingPayments(params?: URLSearchParams): Promise<any> {
    const q = params ? `?${params.toString()}` : ''
    return this.request(`/pending-payments${q}`)
  },
  async approveRenewal(projectId: number | string, years: number): Promise<any> {
    return this.request(`/projects/${projectId}/renewals/approve`, { method: 'POST', body: JSON.stringify({ years }) })
  },
  async submitRenewalProof(invoiceId: number | string, documentId: number): Promise<any> {
    return this.request(`/pending-payments/${invoiceId}/proof`, { method: 'POST', body: JSON.stringify({ document_id: documentId }) })
  },
  async confirmRenewalReceipt(invoiceId: number | string): Promise<any> {
    return this.request(`/pending-payments/${invoiceId}/confirm`, { method: 'POST' })
  },
  async postRenewalStatusNote(invoiceId: number | string, note: string): Promise<any> {
    return this.request(`/pending-payments/${invoiceId}/status-note`, { method: 'POST', body: JSON.stringify({ status_note: note }) })
  },
  // Approves an auto-generated renewal quote (90-day-prior estimate) — marks it Accepted,
  // does NOT create an invoice; staff raise the real invoice separately.
  // ── Settling invoices (Pending Payments) ──
  async markInvoicePaid(id: number, data: { amount: number; date: string; mode: string; reference?: string; receipt_rate?: number; firc_number?: string; firc_date?: string; bank_charges?: number }): Promise<{ ok: boolean }> {
    return this.request(`/pending-payments/${id}/mark-paid`, { method: 'POST', body: JSON.stringify(data) })
  },
  async markInvoicesPaidBulk(data: { ids: number[]; date: string; mode: string; reference?: string }): Promise<{ paid: { id: number; number: string | null; amount: number }[]; skipped: { id: number; number: string | null; reason: string }[] }> {
    return this.request('/pending-payments/mark-paid-bulk', { method: 'POST', body: JSON.stringify(data) })
  },
  async previewUsdImport(file: File): Promise<UsdImportPreview> {
    const formData = new FormData()
    formData.append('file', file)
    const response = await fetch('/api/usd-billing/import/preview', {
      method: 'POST', headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' }, credentials: 'same-origin', body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      const errors = (err as { errors?: Record<string, string[]> }).errors
      throw new Error(Object.values(errors ?? {})[0]?.[0] || (err as { message?: string }).message || 'Could not read the file')
    }
    return (await response.json()) as UsdImportPreview
  },
  async runUsdImport(token: string): Promise<{ file: string; report: UsdImportReport }> {
    return this.request('/usd-billing/import', { method: 'POST', body: JSON.stringify({ token }) })
  },
  async downloadUsdFile(path: string, fallbackName: string): Promise<void> {
    const response = await fetch(`/api${path}`, { credentials: 'same-origin', headers: { Accept: 'application/octet-stream' } })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Download failed')
    }
    const name = /filename="?([^";]+)"?/.exec(response.headers.get('Content-Disposition') ?? '')?.[1] ?? fallbackName
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')
    link.href = url
    link.download = name
    link.click()
    URL.revokeObjectURL(url)
  },
  async searchImpersonationUsers(q: string): Promise<{ id: number; name: string; email: string; role: string }[]> {
    return this.request(`/impersonation/users?q=${encodeURIComponent(q)}`)
  },
  async getUsdPayments(id: number): Promise<UsdPayment[]> {
    return this.request(`/usd-billing/documents/${id}/payments`)
  },
  async reversePayment(paymentId: number, reason: string): Promise<{ ok: boolean }> {
    return this.request(`/pending-payments/payments/${paymentId}/reverse`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  async updateUsdFirc(paymentId: number, data: { firc_number: string; firc_date: string; remittance_reference?: string; bank_charges?: number }): Promise<UsdPayment> {
    return this.request(`/usd-billing/payments/${paymentId}/firc`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async getDocumentPrefill(clientId: number, projectId?: number | null, type?: 'invoice' | 'quote'): Promise<DocumentPrefill> {
    const q = new URLSearchParams({ client_id: String(clientId) })
    if (projectId) q.set('project_id', String(projectId))
    if (type) q.set('type', type)
    return this.request(`/finance/document-prefill?${q}`)
  },
  async emailUsdDocument(id: number): Promise<{ sent_to: string[] }> {
    return this.request(`/usd-billing/documents/${id}/send`, { method: 'POST', body: JSON.stringify({}) })
  },
  async requestWaiver(id: number, amount: number, reason: string): Promise<{ ok: boolean }> {
    return this.request(`/pending-payments/${id}/waiver`, { method: 'POST', body: JSON.stringify({ amount, reason }) })
  },
  async decideWaiver(id: number, approve: boolean, note?: string): Promise<{ ok: boolean }> {
    return this.request(`/pending-payments/${id}/waiver/decision`, { method: 'POST', body: JSON.stringify({ approve, note }) })
  },
  async retryZohoWriteback(id: number): Promise<{ ok: boolean }> {
    return this.request(`/pending-payments/${id}/zoho-retry`, { method: 'POST' })
  },
  /** Signed letterhead export (Excel / CSV / PDF) of Payment Collection or Financial Summary; downloads the file. */
  async downloadPaymentReport(data: { type: string; file: 'xlsx' | 'csv' | 'pdf'; client_code?: string; date?: string; from_date?: string; to_date?: string; pin?: string; idempotencyKey?: string }): Promise<void> {
    const response = await fetch('/api/reports/download', {
      method: 'POST', credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': getCsrfToken(),
        ...(data.idempotencyKey ? { 'Idempotency-Key': data.idempotencyKey } : {}),
      },
      body: JSON.stringify(data),
    })
    if (!response.ok) {
      throw await reportDownloadError(response, 'Export failed')
    }
    const name = /filename="?([^";]+)"?/.exec(response.headers.get('content-disposition') ?? '')?.[1] ?? `report.${data.file}`
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')
    link.href = url
    link.download = name
    link.click()
    URL.revokeObjectURL(url)
  },
  /** Download a saved Payment Collection / Financial Summary again (server-rendered; keeps its signature, or signs it now with a PIN). */
  async downloadReportHistory(id: number, file: 'xlsx' | 'csv' | 'pdf', pin?: string, idempotencyKey?: string): Promise<void> {
    const response = await fetch(`/api/reports/history/${id}/download`, {
      method: 'POST', credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': getCsrfToken(),
        ...(idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {}),
      },
      body: JSON.stringify({ file, pin }),
    })
    if (!response.ok) {
      throw await reportDownloadError(response, 'Download failed')
    }
    const name = /filename="?([^";]+)"?/.exec(response.headers.get('content-disposition') ?? '')?.[1] ?? `report.${file}`
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')
    link.href = url
    link.download = name
    link.click()
    URL.revokeObjectURL(url)
  },
  async verifyReport(code: string): Promise<{ valid: boolean; report: string; format: string; filters: Record<string, string | null>; signed_by: string; signer_role: string; signed_at: string; rows: number }> {
    return this.request(`/reports/verify/${encodeURIComponent(code)}`)
  },
  async approveRenewalQuote(invoiceId: number | string): Promise<any> {
    return this.request(`/pending-payments/${invoiceId}/approve-quote`, { method: 'POST' })
  },
  // ── Inventors (firm-wide records, reused across cases) ──
  /** A client's inventors (all, or filtered by search), or a search across other clients / the firm. */
  async searchInventors(options: { clientId?: number | null; search?: string; otherClients?: boolean }): Promise<InventorRecord[]> {
    const params = new URLSearchParams()
    if (options.clientId) params.set('client_id', String(options.clientId))
    if (options.search) params.set('search', options.search)
    if (options.otherClients) params.set('other_clients', '1')
    return this.request(`/inventors?${params.toString()}`)
  },
  async deleteInventor(id: number): Promise<{ ok: boolean }> {
    return this.request(`/inventors/${id}`, { method: 'DELETE' })
  },
  async createInventor(data: InventorInput): Promise<InventorRecord> {
    return this.request('/inventors', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateInventor(id: number, data: InventorInput): Promise<InventorRecord> {
    return this.request(`/inventors/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async grantInventorPortal(id: number, data: { password: string; email?: string }): Promise<{ ok: boolean }> {
    return this.request(`/inventors/${id}/portal-access`, { method: 'POST', body: JSON.stringify(data) })
  },
  async getProjectInventors(projectId: number | string): Promise<InventorRecord[]> {
    return this.request(`/projects/${projectId}/inventors`)
  },
  async setProjectInventors(projectId: number | string, inventorIds: number[]): Promise<InventorRecord[]> {
    return this.request(`/projects/${projectId}/inventors`, { method: 'PUT', body: JSON.stringify({ inventor_ids: inventorIds }) })
  },
  // ── IPO filing forms ──
  async getForm1(projectId: number | string): Promise<Form1Prefill> {
    return this.request(`/projects/${projectId}/ipo-forms/form1`)
  },
  async saveForm1(projectId: number | string, input: Form1Input): Promise<Form1Prefill> {
    return this.request(`/projects/${projectId}/ipo-forms/form1`, { method: 'PUT', body: JSON.stringify(input) })
  },
  async generateForm1(projectId: number | string, input: Form1Input): Promise<void> {
    return downloadIpoForm(`/projects/${projectId}/ipo-forms/form1/generate`, input, 'Form1.docx')
  },
  async generateForm2(projectId: number | string, specification: 'provisional' | 'complete'): Promise<void> {
    return downloadIpoForm(`/projects/${projectId}/ipo-forms/form2/generate`, { specification }, 'Form2.docx')
  },
  async getFilingPrefill(projectId: number | string): Promise<FilingPrefill> {
    return this.request(`/projects/${projectId}/ipo-forms/filing`)
  },
  // ── Renewal fee rows: manual due date, payment, instruction ─────────────────
  async setRenewalDueDate(id: number, due_date: string, reason: string): Promise<unknown> {
    return this.request(`/docket/renewals/${id}/due-date`, { method: 'PATCH', body: JSON.stringify({ due_date, reason }) })
  },
  async unlockRenewalDueDate(id: number): Promise<unknown> {
    return this.request(`/docket/renewals/${id}/unlock`, { method: 'POST' })
  },
  async markRenewalPaid(id: number, data: { paid_date: string; amount?: number | null; currency?: string | null; govt_fee?: number | null; professional_fee?: number | null; reference?: string | null; notes?: string | null }): Promise<unknown> {
    return this.request(`/docket/renewals/${id}/paid`, { method: 'POST', body: JSON.stringify(data) })
  },
  async markRenewalUnpaid(id: number, reason: string): Promise<unknown> {
    return this.request(`/docket/renewals/${id}/unpaid`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  async recordRenewalDecision(id: number, decision: 'renew' | 'lapse' | 'ask', note?: string | null): Promise<unknown> {
    return this.request(`/docket/renewals/${id}/decision`, { method: 'POST', body: JSON.stringify({ decision, note: note || null }) })
  },
  async bulkMarkRenewalsPaid(items: Array<{ id: number; paid_date: string; reference?: string | null }>): Promise<{ paid: number }> {
    return this.request('/renewals/bulk-paid', { method: 'POST', body: JSON.stringify({ items }) })
  },
  async generateFilingForm(projectId: number | string, form: FilingFormName, options: FilingOptions): Promise<void> {
    return downloadIpoForm(`/projects/${projectId}/ipo-forms/${form}/generate`, options, `${form}.docx`)
  },
  async updateIpoApplicant(projectId: number | string, data: IpoAddress & { nationality?: string | null; contact_email?: string | null; phone?: string | null }): Promise<{ ok: boolean }> {
    return this.request(`/projects/${projectId}/ipo-forms/applicant`, { method: 'PUT', body: JSON.stringify(data) })
  },
  // ── Rules & Workflows editor ────────────────────────────────────────────────
  async rulesMeta(): Promise<RulesMeta> {
    return this.request('/rules-editor/rules/meta')
  },
  async listDeadlineRules(params: { office?: string; service?: string; status?: string } = {}): Promise<DeadlineRule[]> {
    const q = new URLSearchParams()
    Object.entries(params).forEach(([k, v]) => { if (v) q.set(k, v) })
    return this.request(`/rules-editor/rules${q.toString() ? `?${q}` : ''}`)
  },
  async builtinRules(office: string): Promise<BuiltinRule[]> {
    return this.request(`/rules-editor/rules/builtin?office=${encodeURIComponent(office)}`)
  },
  async createDeadlineRule(data: DeadlineRuleInput): Promise<DeadlineRule> {
    return this.request('/rules-editor/rules', { method: 'POST', body: JSON.stringify(data) })
  },
  async saveDeadlineRule(id: number, data: DeadlineRuleInput): Promise<DeadlineRule> {
    return this.request(`/rules-editor/rules/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteDeadlineRule(id: number): Promise<void> {
    await this.request(`/rules-editor/rules/${id}`, { method: 'DELETE' })
  },
  async copyDeadlineRule(id: number, version: string, effectiveFrom: string): Promise<DeadlineRule> {
    return this.request(`/docket/rules/${id}/copy`, { method: 'POST', body: JSON.stringify({ version, effective_from: effectiveFrom }) })
  },
  async setDeadlineRuleStatus(id: number, status: 'Approved' | 'Retired'): Promise<DeadlineRule> {
    return this.request(`/docket/rules/${id}`, { method: 'PATCH', body: JSON.stringify({ status }) })
  },
  async simulateDeadlineRule(id: number, anchorDate: string): Promise<RuleSimulation> {
    return this.request(`/docket/rules/${id}/simulate`, { method: 'POST', body: JSON.stringify({ anchor_date: anchorDate }) })
  },
  async listHolidays(office?: string): Promise<OfficeHoliday[]> {
    return this.request(`/rules-editor/holidays${office ? `?office=${encodeURIComponent(office)}` : ''}`)
  },
  async addHoliday(data: { office: string; holiday_date: string; name: string }): Promise<OfficeHoliday> {
    return this.request('/rules-editor/holidays', { method: 'POST', body: JSON.stringify(data) })
  },
  async deleteHoliday(id: number): Promise<void> {
    await this.request(`/rules-editor/holidays/${id}`, { method: 'DELETE' })
  },
  async templatesMeta(): Promise<TemplatesMeta> {
    return this.request('/rules-editor/templates/meta')
  },
  async listTemplates(office?: string): Promise<LifecycleTemplate[]> {
    return this.request(`/rules-editor/templates${office ? `?office=${encodeURIComponent(office)}` : ''}`)
  },
  async createTemplate(data: TemplateInput): Promise<LifecycleTemplate> {
    return this.request('/rules-editor/templates', { method: 'POST', body: JSON.stringify(data) })
  },
  async saveTemplate(id: number, data: Pick<TemplateInput, 'name' | 'notes' | 'stages'>): Promise<LifecycleTemplate> {
    return this.request(`/rules-editor/templates/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteTemplate(id: number): Promise<void> {
    await this.request(`/rules-editor/templates/${id}`, { method: 'DELETE' })
  },
  async approveTemplate(id: number, moveExistingCases = false): Promise<LifecycleTemplate & { moved?: number; migration_version?: string | null; project_ids?: number[] }> {
    return this.request(`/rules-editor/templates/${id}/approve`, { method: 'POST', body: JSON.stringify({ move_existing_cases: moveExistingCases }) })
  },
  async restagePreview(id: number): Promise<RestageRow[]> {
    return this.request(`/rules-editor/templates/${id}/restage`)
  },
  async restageApply(id: number, projectIds: number[]): Promise<{ moved: number; migration_version: string }> {
    return this.request(`/rules-editor/templates/${id}/restage`, { method: 'POST', body: JSON.stringify({ project_ids: projectIds }) })
  },
  async restageRevert(migrationVersion: string, projectIds: number[]): Promise<{ reverted: number }> {
    return this.request('/rules-editor/restage/revert', { method: 'POST', body: JSON.stringify({ migration_version: migrationVersion, project_ids: projectIds }) })
  },
  async listTransitions(office: string): Promise<TransitionsData> {
    return this.request(`/rules-editor/transitions${office ? `?office=${encodeURIComponent(office)}` : ''}`)
  },
  async createTransition(data: TransitionInput): Promise<ServiceTransition> {
    return this.request('/rules-editor/transitions', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateTransition(id: number, data: TransitionInput): Promise<ServiceTransition> {
    return this.request(`/rules-editor/transitions/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteTransition(id: number): Promise<{ deleted: boolean }> {
    return this.request(`/rules-editor/transitions/${id}`, { method: 'DELETE' })
  },
  async getLifecycleNodeCodes(): Promise<{ codes: Record<string, string[]> }> {
    return this.request('/lifecycle-node-codes')
  },
  async saveLifecycleNodeCodes(codes: Record<string, string[]>): Promise<{ codes: Record<string, string[]> }> {
    return this.request('/lifecycle-node-codes', { method: 'PUT', body: JSON.stringify({ codes }) })
  },
  async getCaseStatuses(): Promise<StatusesData> {
    return this.request('/rules-editor/statuses')
  },
  async saveCaseStatuses(custom: CustomStatus[]): Promise<{ statuses: StatusesData['statuses'] }> {
    return this.request('/rules-editor/statuses', { method: 'PUT', body: JSON.stringify({ custom }) })
  },
  async getEventTypes(): Promise<{ custom: CustomEventType[]; built_in_count: number }> {
    return this.request('/rules-editor/event-types')
  },
  async saveEventTypes(custom: CustomEventType[]): Promise<{ custom: CustomEventType[] }> {
    return this.request('/rules-editor/event-types', { method: 'PUT', body: JSON.stringify({ custom }) })
  },
  async getVocabulary(): Promise<{ statuses: { name: string; finished: boolean; outcome: boolean; colour: string }[]; event_types: Record<string, string>; offices: { code: string; label: string }[]; services: { code: string; label: string }[] }> {
    return this.request('/vocabulary')
  },
  async getStageList(projectId: number): Promise<StageListInfo> {
    return this.request(`/projects/${projectId}/stage-list`)
  },
  async saveStageList(projectId: number, scope: "case" | "all", rows: StageListRow[]): Promise<{ version: string; cases: number; stage_names: string[] }> {
    return this.request(`/projects/${projectId}/stage-list`, { method: "PUT", body: JSON.stringify({ scope, rows }) })
  },
  async undoStageList(projectId: number, version: string): Promise<{ reverted: number }> {
    return this.request(`/projects/${projectId}/stage-list/undo`, { method: "POST", body: JSON.stringify({ version }) })
  },
  async listCalendars(): Promise<RenewalCalendarRow[]> {
    return this.request('/rules-editor/calendars')
  },
  async createCalendar(data: RenewalCalendarInput & { office: string }): Promise<RenewalCalendarRow> {
    return this.request('/rules-editor/calendars', { method: 'POST', body: JSON.stringify(data) })
  },
  async saveCalendar(id: number, data: RenewalCalendarInput): Promise<RenewalCalendarRow> {
    return this.request(`/rules-editor/calendars/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async approveCalendar(id: number): Promise<RenewalCalendarRow> {
    return this.request(`/rules-editor/calendars/${id}/approve`, { method: 'POST' })
  },
  async discardCalendar(id: number): Promise<void> {
    await this.request(`/rules-editor/calendars/${id}`, { method: 'DELETE' })
  },
  async simulateCalendar(id: number, filingDate: string): Promise<CalendarSimulationRow[]> {
    return this.request(`/rules-editor/calendars/${id}/simulate`, { method: 'POST', body: JSON.stringify({ filing_date: filingDate }) })
  },
  async previewCalendar(id: number): Promise<CalendarPreview> {
    return this.request(`/rules-editor/calendars/${id}/preview`)
  },
  async regenerateCalendar(id: number, dryRun: boolean): Promise<{ applications: number; applied: boolean }> {
    return this.request(`/rules-editor/calendars/${id}/regenerate`, { method: 'POST', body: JSON.stringify({ dry_run: dryRun }) })
  },
  async getIpoSettings(): Promise<IpoSettings> {
    return this.request('/settings/ipo')
  },
  async updateIpoService(data: IpoServiceAddress): Promise<IpoSettings> {
    return this.request('/settings/ipo/service', { method: 'PUT', body: JSON.stringify(data) })
  },
  async getUpcomingDeadlines(days = 90): Promise<any[]> {
    return this.request(`/docket/upcoming?days=${days}`)
  },

  // ── Tasks ──
  async getTasksPaged(params?: URLSearchParams): Promise<PaginatedResponse<Task>> {
    return this.request(`/tasks${params ? `?${params.toString()}` : ''}`)
  },
  async getTasks(status?: string): Promise<Task[]> {
    // per_page: the server pages at 25 by default, which silently cut every caller of this to the first 25 tasks.
    const res = await this.request<PaginatedResponse<Task> | Task[]>(`/tasks?per_page=500${status ? `&status=${encodeURIComponent(status)}` : ''}`)
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Task>).data ?? [])
  },
  async createTask(data: Partial<Task>): Promise<Task> {
    return this.request('/tasks', { method: 'POST', body: JSON.stringify(data) })
  },
  /** A client acts on a task that is theirs: submit documents and/or mark their part done (the firm then reviews). */
  async clientTaskAction(id: number, data: { action: 'upload' | 'done'; document_ids?: number[]; note?: string }): Promise<import('@/components/client/client-task-panel').ClientTask> {
    return this.request(`/tasks/${id}/client-action`, { method: 'POST', body: JSON.stringify(data) })
  },
  async updateTask(id: number | string, data: Partial<Task>): Promise<Task> {
    return this.request(`/tasks/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteTask(id: number | string): Promise<{ message: string }> {
    return this.request(`/tasks/${id}`, { method: 'DELETE' })
  },
  async logTimeEntry(data: {
    project_id: number; task_id?: number | null
    duration_hours: number; entry_date: string; description: string; billable?: boolean
  }): Promise<{ id: number }> {
    return this.request('/tasks/time-entries', { method: 'POST', body: JSON.stringify(data) })
  },

  // ── HRMS ──
  async getHRMSStats(): Promise<{ total: number; active: number; on_leave: number; departments: number }> {
    return this.request('/hrms/stats')
  },
  /** Every matching employee (pickers, payroll, reminders); the HRMS directory pages with getEmployeesPaged. */
  async getEmployees(params?: Record<string, string | number | boolean>): Promise<Employee[]> {
    const query = '?' + new URLSearchParams({ per_page: '2000', ...(params ?? {}) } as Record<string, string>).toString()
    const res = await this.request<PaginatedResponse<Employee> | Employee[]>(`/hrms/employees${query}`)
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Employee>).data ?? [])
  },
  async getEmployeesPaged(params?: URLSearchParams): Promise<PaginatedResponse<Employee>> {
    const query = params ? '?' + params.toString() : ''
    return this.request(`/hrms/employees${query}`)
  },
  async createEmployee(data: Partial<Employee>): Promise<Employee> {
    return this.request('/hrms/employees', { method: 'POST', body: JSON.stringify(data) })
  },
  async inviteTeamMember(data: { name: string; email: string }): Promise<{ ok: boolean; message: string; user: User }> {
    return this.request('/hrms/invitations', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateEmployee(id: number | string, data: Partial<Employee>): Promise<Employee> {
    return this.request(`/hrms/employees/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async verifyEmployeePan(id: number | string): Promise<{
    status: string
    name_on_record: string | null
    dob_on_record?: string | null
    message: string
    matches?: { name: string; dob: string }
    fetched?: { name: string | null; dob: string | null }
  }> {
    return this.request(`/employees/${id}/verify-pan`, { method: 'POST' })
  },
  async startDigiLockerConsent(id: number | string, documentType: 'AADHAAR' | 'PAN'): Promise<{ consent_url: string }> {
    return this.request(`/employees/${id}/digilocker/consent`, { method: 'POST', body: JSON.stringify({ document_type: documentType }) })
  },
  async startMyDigiLockerConsent(): Promise<{ consent_url: string }> {
    return this.request('/me/digilocker/consent', { method: 'POST', body: JSON.stringify({ document_type: 'AADHAAR' }) })
  },
  async getMyDigiLockerStatus(): Promise<{
    has_employee_record: boolean
    has_aadhaar?: boolean
    aadhaar_verification_status?: string
    fetched?: { name: string | null; dob: string | null; address: string | null }
  }> {
    return this.request('/me/digilocker/status')
  },
  async deleteEmployee(id: number | string): Promise<{ message: string }> {
    return this.request(`/hrms/employees/${id}`, { method: 'DELETE' })
  },
  async updatePortalAccess(id: number | string, enabled: boolean): Promise<{ enabled: boolean; status: string }> {
    return this.request(`/hrms/employees/${id}/portal-access`, { method: 'PUT', body: JSON.stringify({ enabled }) })
  },
  async resetEmployeeToday(id: number | string): Promise<{ message: string }> {
    return this.request(`/hrms/employees/${id}/reset-today`, { method: 'POST' })
  },
  async getAttendance(): Promise<Attendance[]> { return this.request('/hrms/attendance') },
  async clockIn(locationGps?: string): Promise<Attendance> {
    return this.request('/hrms/clock-in', { method: 'POST', body: JSON.stringify({ location_gps: locationGps }) })
  },
  async clockOut(): Promise<Attendance> {
    return this.request('/hrms/clock-out', { method: 'POST' })
  },
  async getAttendanceSettings(): Promise<{ max_sessions_per_day: number; work_start_time: string; work_end_time: string; lunch_start: string; lunch_end: string; standard_hours_minutes: number }> {
    return this.request('/hrms/attendance/settings')
  },
  async updateAttendanceSettings(data: { max_sessions_per_day?: number; work_start_time?: string; work_end_time?: string; lunch_start?: string; lunch_end?: string; standard_hours_minutes?: number }): Promise<{ message: string; settings: object }> {
    return this.request('/hrms/attendance/settings', { method: 'PUT', body: JSON.stringify(data) })
  },
  async getAdminAttendance(params?: URLSearchParams): Promise<{ data: object[]; total: number }> {
    const query = params ? '?' + params.toString() : ''
    return this.request(`/hrms/admin-attendance${query}`)
  },
  async createAdminAttendance(data: object): Promise<object> {
    return this.request('/hrms/admin-attendance', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateAdminAttendance(id: number, data: object): Promise<object> {
    return this.request(`/hrms/admin-attendance/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteAdminAttendance(id: number): Promise<{ message: string }> {
    return this.request(`/hrms/admin-attendance/${id}`, { method: 'DELETE' })
  },
  async getAttendanceReport(month: number, year: number): Promise<object> {
    return this.request(`/hrms/attendance/report?month=${month}&year=${year}`)
  },
  async getLeaves(): Promise<{ requests: LeaveRequest[]; balances: LeaveBalance | null; is_approver: boolean }> {
    return this.request('/leaves')
  },
  async applyLeave(data: { leave_type: string; from_date: string; to_date: string; reason?: string }): Promise<LeaveRequest> {
    return this.request('/leaves', { method: 'POST', body: JSON.stringify(data) })
  },

  // ── Financial ──
  async getFinancialStats(params?: URLSearchParams): Promise<FinancialStats> {
    const query = params && params.toString() ? `?${params.toString()}` : ''
    return this.request(`/financial/stats${query}`)
  },
  async getFinancialAnalytics(): Promise<FinancialAnalytics> { return this.request('/financial/analytics') },
  async getInvoices(params?: URLSearchParams): Promise<Invoice[]> {
    const query = params ? '?' + params.toString() : ''
    const res = await this.request<PaginatedResponse<Invoice> | Invoice[]>(`/financial/invoices${query}`)
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Invoice>).data ?? [])
  },
  /** Invoices behind a Financial Suite KPI card (portal register): params kind=billed|received|outstanding|overdue. */
  async getFinancialKpiList(params: URLSearchParams): Promise<{ data: any[]; total: number }> {
    return this.request(`/financial/kpi-list?${params.toString()}`)
  },
  async getInvoicesPaged(params?: URLSearchParams): Promise<PaginatedResponse<Invoice>> {
    const query = params ? '?' + params.toString() : ''
    return this.request(`/financial/invoices${query}`)
  },
  async createInvoice(data: Partial<Invoice> & { items?: Partial<InvoiceItem>[] }): Promise<Invoice> {
    return this.request('/financial/invoices', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateInvoice(id: number | string, data: Partial<Invoice>): Promise<Invoice> {
    return this.request(`/financial/invoices/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteInvoice(id: number | string): Promise<{ message: string }> {
    return this.request(`/financial/invoices/${id}`, { method: 'DELETE' })
  },
  async getQuotations(params?: URLSearchParams): Promise<PaginatedResponse<Quotation>> {
    const query = params ? '?' + params.toString() : ''
    return this.request(`/financial/quotations${query}`)
  },
  async createQuotation(data: Partial<Quotation>): Promise<Quotation> {
    return this.request('/financial/quotations', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateQuotation(id: number | string, data: Partial<Quotation>): Promise<Quotation> {
    return this.request(`/financial/quotations/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteQuotation(id: number | string): Promise<{ message: string }> {
    return this.request(`/financial/quotations/${id}`, { method: 'DELETE' })
  },
  async convertQuotationToInvoice(id: number | string): Promise<Invoice> {
    return this.request(`/financial/quotations/${id}/convert`, { method: 'POST' })
  },
  async batchUpdateInvoices(ids: number[], action: string, extra?: Record<string, unknown>): Promise<{ updated: number; skipped: number; errors: string[] }> {
    return this.request('/financial/invoices/batch', { method: 'POST', body: JSON.stringify({ ids, action, ...extra }) })
  },
  async getAuditLogs(params?: URLSearchParams): Promise<PaginatedResponse<AuditLog>> {
    const query = params ? '?' + params.toString() : ''
    return this.request(`/audit-logs${query}`)
  },
  async getCapacity(): Promise<CapacityData> { return this.request('/analytics/capacity') },
  async setWeeklyHours(userId: number, hours: number | null): Promise<{ ok: boolean }> { return this.request(`/analytics/capacity/people/${userId}`, { method: 'PUT', body: JSON.stringify({ weekly_capacity_hours: hours }) }) },
  async getSkillCatalog(): Promise<{ skills: Record<string, SkillDef[]> }> { return this.request('/skills') },
  async getMySkills(): Promise<MySkillsData> { return this.request('/skills/mine') },
  async saveMySkills(skills: { skill_id: number; level: number }[]): Promise<MySkillsData> { return this.request('/skills/mine', { method: 'PUT', body: JSON.stringify({ skills }) }) },
  async getSkillPeople(): Promise<SkillPeopleData> { return this.request('/skills/people') },
  async setPersonSkills(type: 'user' | 'contractor', id: number, skills: { skill_id: number; level: number }[]): Promise<SkillPeopleData> {
    return this.request(`/skills/people/${type}/${id}`, { method: 'PUT', body: JSON.stringify({ skills }) })
  },
  async importSkills(file: File): Promise<{ imported: number; errors: string[] }> {
    const formData = new FormData(); formData.append('file', file)
    const response = await fetch('/api/skills/import', { method: 'POST', headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' }, credentials: 'same-origin', body: formData })
    const body = await response.json().catch(() => ({})) as { message?: string; imported?: number; errors?: string[] }
    if (!response.ok) throw new Error(body.message || 'Import failed')
    return body as { imported: number; errors: string[] }
  },
  async getCollectionsForecast(): Promise<CollectionsForecastData> { return this.request('/analytics/collections-forecast') },
  async getClientHealth(): Promise<ClientHealthData> { return this.request('/analytics/client-health') },
  async getTurnaround(office?: string): Promise<TurnaroundData> { return this.request(`/analytics/turnaround${office ? '?office=' + encodeURIComponent(office) : ''}`) },
  async getClientTips(status: string): Promise<{ data: ClientTipRow[]; counts: Record<string, number> }> { return this.request(`/client-tips?status=${status}`) },
  async updateClientTip(id: number, body: { title: string; body: string }): Promise<ClientTipRow> { return this.request(`/client-tips/${id}`, { method: 'PUT', body: JSON.stringify(body) }) },
  async approveClientTip(id: number): Promise<ClientTipRow> { return this.request(`/client-tips/${id}/approve`, { method: 'POST' }) },
  async dismissClientTip(id: number): Promise<ClientTipRow> { return this.request(`/client-tips/${id}/dismiss`, { method: 'POST' }) },
  async getOpsIncidents(params?: URLSearchParams): Promise<PaginatedResponse<OpsIncidentRow> & { summary?: OpsIncidentSummary }> {
    return this.request(`/ops-incidents${params ? '?' + params.toString() : ''}`)
  },
  async resolveOpsIncident(id: number): Promise<OpsIncidentRow> {
    return this.request(`/ops-incidents/${id}/resolve`, { method: 'POST' })
  },
  async getZohoAuditMonitoring(): Promise<ZohoAuditMonitoring> {
    return this.request('/audit-logs/zoho-monitoring')
  },
  async getZohoControlPanel(): Promise<ZohoControlPanel> {
    return this.request('/audit-logs/zoho-control-panel')
  },

  // ── Patent Invoices — Indian clients ──
  async getPatentInvoicesIn(params?: URLSearchParams): Promise<PaginatedResponse<PatentInvoiceIn>> {
    const query = params ? '?' + params.toString() : ''
    return this.request(`/patent-invoices/in${query}`)
  },
  async createPatentInvoiceIn(data: Partial<PatentInvoiceIn>): Promise<PatentInvoiceIn> {
    return withQuoteFirstReason((reason) => this.request('/patent-invoices/in', { method: 'POST', body: JSON.stringify({ ...data, ...(reason ? { override_reason: reason } : {}) }) }))
  },
  async updatePatentInvoiceIn(id: number, data: Partial<PatentInvoiceIn>): Promise<PatentInvoiceIn> {
    return this.request(`/patent-invoices/in/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deletePatentInvoiceIn(id: number): Promise<{ message: string }> {
    return this.request(`/patent-invoices/in/${id}`, { method: 'DELETE' })
  },
  async batchUpdatePatentInvoicesIn(ids: number[], action: string): Promise<{ updated: number; skipped?: { id: number; uin: string | null; reason: string }[] }> {
    return this.request('/patent-invoices/in/batch', { method: 'POST', body: JSON.stringify({ ids, action }) })
  },
  async convertPatentQuoteToInvoice(id: number): Promise<PatentInvoiceIn> {
    return withQuoteFirstReason((reason) => this.request(`/patent-invoices/in/${id}/convert`, { method: 'POST', body: JSON.stringify(reason ? { override_reason: reason } : {}) }))
  },
  async recordPayment(data: {
    invoice_id: number; amount: number; payment_method: string
    transaction_reference?: string; notes?: string
  }): Promise<any> {
    return this.request('/financial/payments', { method: 'POST', body: JSON.stringify(data) })
  },

  // ── Reports ──
  async getReportData(type: string, params?: URLSearchParams): Promise<ReportResponse> {
    const extra = params ? '&' + params.toString() : ''
    return this.request(`/reports/data?type=${encodeURIComponent(type)}${extra}`)
  },
  async generateReport(data: { type: string; format: "PDF" | "Excel" | "CSV"; fromDate?: string; toDate?: string; clientCode?: string }): Promise<ReportResponse & { export_id: number }> {
    return this.request('/reports/generate', { method: 'POST', body: JSON.stringify({
      type: data.type,
      format: data.format,
      from_date: data.fromDate || null,
      to_date: data.toDate || null,
      client_code: data.clientCode?.trim() || null,
    }) })
  },
  async getReportHistory(): Promise<Array<{ id: number; name: string; type: string; generated_by: string; generated_at: string; format: string; row_count: number; filters: Record<string, string | null> }>> {
    return this.request('/reports/history')
  },
  async getReportHistoryItem(id: number): Promise<{ id: number; name: string; type: string; format: string; generated_at: string; rows: Record<string, unknown>[]; filters: Record<string, string | null> }> {
    return this.request(`/reports/history/${id}`)
  },

  // ── AI ──
  /** AI Assistant: read-only questions answered through the portal tools. */
  async queryAI(query: string, provider: "claude" | "groq", history: { role: "user" | "assistant"; content: string }[] = []): Promise<AIResponse> {
    return this.request('/ai/query', { method: 'POST', body: JSON.stringify({ query, provider, history }) })
  },
  async uploadAIIcon(file: File): Promise<{ name: string; tagline: string; icon_url: string | null }> {
    const form = new FormData(); form.append('icon', file)
    const res = await fetch('/api/ai/icon', { method: 'POST', headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' }, credentials: 'same-origin', body: form })
    if (!res.ok) { const e = await res.json().catch(() => ({})); throw new Error((e as { message?: string }).message || 'Upload failed') }
    return res.json()
  },
  async resetAIIcon(): Promise<{ name: string; tagline: string; icon_url: string | null }> { return this.request('/ai/icon', { method: 'DELETE' }) },
  async getAIBranding(): Promise<{ name: string; tagline: string; icon_url?: string | null }> { return this.request('/ai/branding') },
  async updateAIBranding(data: { name: string; tagline: string }): Promise<{ name: string; tagline: string; icon_url?: string | null }> {
    return this.request('/ai/branding', { method: 'PUT', body: JSON.stringify(data) })
  },
  async getAIProviders(): Promise<AIProviders> {
    return this.request('/ai/providers')
  },
  async getPersonalAI(): Promise<{ enabled: boolean; provider: "claude" | "groq" | null; model: string | null }> {
    return this.request('/ai/personal')
  },
  async savePersonalAI(data: { provider: "claude" | "groq"; model: string; api_key: string }): Promise<{ ok: boolean; enabled: boolean; provider: "claude" | "groq"; model: string }> {
    return this.request('/ai/personal', { method: 'PUT', body: JSON.stringify(data) })
  },
  async clearPersonalAI(): Promise<{ ok: boolean; enabled: boolean }> {
    return this.request('/ai/personal', { method: 'DELETE' })
  },
  /** Settings → Profile → Connected apps (Claude connector). */
  async getClaudeConnections(): Promise<ClaudeConnection[]> {
    return this.request('/oauth/connections')
  },
  async disconnectClaude(clientId: string): Promise<{ ok: boolean }> {
    return this.request(`/oauth/connections/${encodeURIComponent(clientId)}`, { method: 'DELETE' })
  },

  // ── Calendar ──
  async getCalendarEvents(): Promise<Record<string, unknown>[]> { return this.request('/calendar/events') },

  // ── Analytics ──
  async getTrackerAnalytics(): Promise<Record<string, unknown>> { return this.request('/analytics/tracker') },

  // ── Notifications ──
  async getNotifications(): Promise<Notification[]> {
    const res = await this.request<PaginatedResponse<Notification> | Notification[]>('/notifications')
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Notification>).data ?? [])
  },
  async getUnreadNotificationCount(): Promise<number> {
    const res = await this.request<{ count: number }>('/notifications/unread-count')
    return res?.count ?? 0
  },
  async markAllNotificationsRead(): Promise<{ message: string }> { return this.request('/notifications/mark-all-read', { method: 'POST' }) },
  async markNotificationRead(id: number | string): Promise<{ message: string }> { return this.request(`/notifications/${id}/read`, { method: 'POST' }) },
  async dismissNotification(id: number | string): Promise<{ message: string }> { return this.request(`/notifications/${id}`, { method: 'DELETE' }) },

  // ── Project Tracker ──
  async getTrackerProjects(circle?: string, q?: string): Promise<Project[]> {
    const params = new URLSearchParams();
    if (circle) params.set('circle', circle);
    if (q) params.set('q', q);
    const qs = params.toString();
    return this.request(`/tracker/projects${qs ? `?${qs}` : ''}`)
  },
  async getTrackerCircles(): Promise<Record<string, unknown>[]> { return this.request('/tracker/circles') },
  async getTrackerRows(circle: string): Promise<Record<string, unknown>[]> {
    return this.request(`/tracker/rows?circle=${circle}`)
  },
  async createTrackerRow(data: { circle_slug: string }): Promise<Record<string, unknown>> {
    return this.request('/tracker/rows', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateTrackerRow(id: number | string, data: Record<string, unknown>): Promise<Record<string, unknown>> {
    return this.request(`/tracker/rows/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteTrackerRow(id: number | string): Promise<{ message: string }> {
    return this.request(`/tracker/rows/${id}`, { method: 'DELETE' })
  },
  async addCircleMember(circleId: number | string, userId: number | string): Promise<{ message: string }> {
    return this.request(`/tracker/circles/${circleId}/members`, { method: 'POST', body: JSON.stringify({ user_id: userId }) })
  },
  async removeCircleMember(circleId: number | string, userId: number | string): Promise<{ message: string }> {
    return this.request(`/tracker/circles/${circleId}/members/${userId}`, { method: 'DELETE' })
  },

  // ── Documents ──
  async getDocuments(params?: Record<string, string | number>): Promise<Record<string, unknown>[]> {
    const entries = params ? Object.entries(params).map(([k, v]) => [k, String(v)] as [string, string]) : []
    const query = entries.length ? '?' + new URLSearchParams(entries).toString() : ''
    const res = await this.request<PaginatedResponse<Record<string, unknown>> | Record<string, unknown>[]>(`/documents${query}`)
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Record<string, unknown>>).data ?? [])
  },
  /** One page of documents (search, sort, folder) with the per-folder counts for the sidebar. */
  async getDocumentsPaged(params: URLSearchParams): Promise<{ data: Record<string, unknown>[]; total: number; folder_counts: Record<string, number> }> {
    return this.request(`/documents?${params.toString()}`)
  },
  async uploadDocument(file: File, folder?: string, clientId?: number | null, projectId?: number | null): Promise<Record<string, unknown>> {
    const formData = new FormData()
    formData.append('file', file)
    if (folder) formData.append('folder', folder)
    if (clientId) formData.append('client_id', String(clientId))
    if (projectId) formData.append('project_id', String(projectId))
    const response = await fetch('/api/documents', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Upload failed')
  }
    return response.json()
  },
  async deleteDocument(path: string): Promise<{ message: string }> {
    return this.request('/documents', { method: 'DELETE', body: JSON.stringify({ path }) })
  },
  async downloadDocument(path: string, name: string): Promise<void> {
    const response = await fetch(`/api/documents/download?path=${encodeURIComponent(path)}`, {
      headers: { Accept: 'application/octet-stream' }, credentials: 'same-origin',
    })
    if (!response.ok) throw new Error('Download failed')
    const blob = await response.blob()
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = name
    link.click()
    URL.revokeObjectURL(url)
  },

  // ── Approvals ──
  async getApprovals(params?: URLSearchParams): Promise<Record<string, unknown>[]> {
    const query = params && params.toString() ? `?${params.toString()}` : ''
    const res = await this.request<PaginatedResponse<Record<string, unknown>> | Record<string, unknown>[]>(`/approvals${query}`)
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Record<string, unknown>>).data ?? [])
  },
  async resolveApproval(type: string, id: number, action: 'Approved' | 'Rejected', comment?: string): Promise<{ message: string }> {
    return this.request('/approvals/resolve', { method: 'POST', body: JSON.stringify({ type, id, action, comment }) })
  },

  // ── Discussions ──
  async getDiscussions(): Promise<Record<string, unknown>[]> {
    const res = await this.request<PaginatedResponse<Record<string, unknown>> | Record<string, unknown>[]>('/discussions')
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Record<string, unknown>>).data ?? [])
  },
  async createDiscussion(data: { title: string; tag: string; message: string; client_id?: number | null }): Promise<Record<string, unknown>> {
    return this.request('/discussions', { method: 'POST', body: JSON.stringify(data) })
  },
  async replyDiscussion(threadId: number, message: string): Promise<Record<string, unknown>> {
    return this.request(`/discussions/${threadId}/reply`, { method: 'POST', body: JSON.stringify({ message }) })
  },
  async updateDiscussion(threadId: number, data: { title?: string; tag?: string; status?: string }): Promise<any> {
    return this.request(`/discussions/${threadId}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteDiscussion(threadId: number): Promise<any> {
    return this.request(`/discussions/${threadId}`, { method: 'DELETE' })
  },

  // ── Direct messages + thread chat ──
  async getDirectMessages(): Promise<{ data: any[] }> {
    return this.request('/dm')
  },
  async getDmContacts(): Promise<{ data: any[] }> {
    return this.request('/dm/contacts')
  },
  async openDirectMessage(userId: number): Promise<any> {
    return this.request(`/dm/open/${userId}`, { method: 'POST' })
  },
  async getThreadChat(threadId: number | string): Promise<any> {
    return this.request(`/threads/${threadId}/chat`)
  },
  async getThreadChatHistory(threadId: number | string, before: number): Promise<any> {
    return this.request(`/threads/${threadId}/chat/history?before=${before}`)
  },
  async sendThreadChat(
    threadId: number | string,
    payload: { content?: string; mentions?: number[]; attachments?: File[]; reply_to_id?: number },
  ): Promise<any> {
    const form = new FormData()
    if (payload.content) form.append('content', payload.content)
    if (payload.reply_to_id) form.append('reply_to_id', String(payload.reply_to_id))
    ;(payload.mentions ?? []).forEach((id) => form.append('mentions[]', String(id)))
    ;(payload.attachments ?? []).forEach((f) => form.append('attachments[]', f))
    const response = await fetch(`/api/threads/${threadId}/chat`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: form,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Could not send message')
    }
    return response.json()
  },
  async editThreadChatMessage(threadId: number | string, messageId: number, content: string): Promise<any> {
    return this.request(`/threads/${threadId}/chat/messages/${messageId}`, { method: 'PUT', body: JSON.stringify({ content }) })
  },
  async deleteThreadChatMessage(threadId: number | string, messageId: number): Promise<any> {
    return this.request(`/threads/${threadId}/chat/messages/${messageId}`, { method: 'DELETE' })
  },
  async markThreadChatRead(threadId: number | string, lastReadMessageId: number): Promise<any> {
    return this.request(`/threads/${threadId}/chat/read`, { method: 'POST', body: JSON.stringify({ last_read_message_id: lastReadMessageId }) })
  },
  async downloadThreadAttachment(threadId: number | string, path: string, name: string): Promise<void> {
    const response = await fetch(`/api/threads/${threadId}/chat/attachment?path=${encodeURIComponent(path)}`, {
      headers: { Accept: 'application/octet-stream' }, credentials: 'same-origin',
    })
    if (!response.ok) throw new Error('Download failed')
    const blob = await response.blob()
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = name
    link.click()
    URL.revokeObjectURL(url)
  },

  // ── Per-case chat (Google-Chat-style room) ──
  async getProjectChat(projectId: number | string): Promise<any> {
    return this.request(`/projects/${projectId}/chat`)
  },
  async getProjectChatHistory(projectId: number | string, before: number): Promise<any> {
    return this.request(`/projects/${projectId}/chat/history?before=${before}`)
  },
  async getChatUnreadCount(): Promise<{ count: number }> {
    return this.request('/chat/unread-count')
  },
  async sendProjectChat(
    projectId: number | string,
    payload: { content?: string; mentions?: number[]; attachments?: File[] },
  ): Promise<any> {
    const form = new FormData()
    if (payload.content) form.append('content', payload.content)
    ;(payload.mentions ?? []).forEach((id) => form.append('mentions[]', String(id)))
    ;(payload.attachments ?? []).forEach((f) => form.append('attachments[]', f))
    const response = await fetch(`/api/projects/${projectId}/chat`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: form,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Could not send message')
    }
    return response.json()
  },
  async editProjectChatMessage(projectId: number | string, messageId: number, content: string): Promise<any> {
    return this.request(`/projects/${projectId}/chat/messages/${messageId}`, {
      method: 'PUT', body: JSON.stringify({ content }),
    })
  },
  async deleteProjectChatMessage(projectId: number | string, messageId: number): Promise<any> {
    return this.request(`/projects/${projectId}/chat/messages/${messageId}`, { method: 'DELETE' })
  },
  async markProjectChatRead(projectId: number | string, lastReadMessageId: number): Promise<any> {
    return this.request(`/projects/${projectId}/chat/read`, {
      method: 'POST', body: JSON.stringify({ last_read_message_id: lastReadMessageId }),
    })
  },
  async downloadChatAttachment(projectId: number | string, path: string, name: string): Promise<void> {
    const response = await fetch(`/api/projects/${projectId}/chat/attachment?path=${encodeURIComponent(path)}`, {
      headers: { Accept: 'application/octet-stream' }, credentials: 'same-origin',
    })
    if (!response.ok) throw new Error('Download failed')
    const blob = await response.blob()
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = name
    link.click()
    URL.revokeObjectURL(url)
  },

  // ── Settings ──
  async getSettings(): Promise<Record<string, unknown>> {
    return this.request('/settings')
  },
  async updateProfile(data: { name: string; email: string; timezone?: string; language?: string }): Promise<any> {
    return this.request('/settings/profile', { method: 'PUT', body: JSON.stringify(data) })
  },
  async updatePassword(data: { current_password: string; password: string; password_confirmation: string }): Promise<any> {
    return this.request('/settings/password', { method: 'PUT', body: JSON.stringify(data) })
  },
  async resetInternalSignaturePin(pin: string): Promise<any> {
    return this.request('/settings/internal-signature-pin', { method: 'PUT', body: JSON.stringify({ pin }) })
  },
  async updateNotifications(data: Record<string, boolean>): Promise<any> {
    return this.request('/settings/notifications', { method: 'PUT', body: JSON.stringify(data) })
  },
  async updateSystemSettings(data: { company: string; currency: string; fiscalMonth: string; maxUploadMB: string }): Promise<any> {
    return this.request('/settings/system', { method: 'PUT', body: JSON.stringify(data) })
  },
  async updateFeatureFlags(data: { feature_link_predecessor: boolean; feature_legacy_case: boolean; feature_existing_client: boolean }): Promise<any> {
    return this.request('/settings/feature-flags', { method: 'PUT', body: JSON.stringify(data) })
  },
  async getSiteAdmin(): Promise<SiteAdminState> { return this.request('/settings/site') },
  async updateBadge(text: string): Promise<{ badge: string }> {
    return this.request('/settings/badge', { method: 'PUT', body: JSON.stringify({ text }) })
  },
  async updateMaintenance(data: MaintenanceState): Promise<{ maintenance: MaintenanceState }> {
    return this.request('/settings/maintenance', { method: 'PUT', body: JSON.stringify(data) })
  },
  async updateLegalPage(slug: LegalSlug, html: string): Promise<{ html: string; customized: boolean }> {
    return this.request(`/settings/pages/${slug}`, { method: 'PUT', body: JSON.stringify({ html }) })
  },
  async resetLegalPage(slug: LegalSlug): Promise<{ html: string; customized: boolean }> {
    return this.request(`/settings/pages/${slug}`, { method: 'DELETE' })
  },
  async updateDropdown(key: 'dropdown_service_codes' | 'dropdown_country_codes', items: { code: string; label: string; countries?: string[] }[]): Promise<any> {
    return this.request('/settings/dropdown', { method: 'PUT', body: JSON.stringify({ key, items }) })
  },
  async getCodes(): Promise<{ service: CodeRow[]; country: CodeRow[] }> {
    return this.request('/settings/codes')
  },
  async previewCodeRename(type: 'service' | 'country', oldCode: string, newCode: string): Promise<CodeRenameImpact | CodeMergeAvailable> {
    return this.request('/settings/codes/rename-preview', {
      method: 'POST', body: JSON.stringify({ type, old_code: oldCode, new_code: newCode }),
    })
  },
  async executeCodeRename(type: 'service' | 'country', oldCode: string, newCode: string): Promise<CodeRenameResult> {
    return this.request('/settings/codes/rename', {
      method: 'PUT', body: JSON.stringify({ type, old_code: oldCode, new_code: newCode }),
    })
  },
  async previewCodeMerge(type: 'service' | 'country', oldCode: string, newCode: string): Promise<CodeMergeImpact> {
    return this.request('/settings/codes/merge-preview', {
      method: 'POST', body: JSON.stringify({ type, old_code: oldCode, new_code: newCode }),
    })
  },
  async executeCodeMerge(type: 'service' | 'country', oldCode: string, newCode: string): Promise<CodeMergeResult> {
    return this.request('/settings/codes/merge', {
      method: 'PUT', body: JSON.stringify({ type, old_code: oldCode, new_code: newCode }),
    })
  },
  async updateProjectTabs(tabs: ProjectTab[]): Promise<{ ok: boolean; tabs: ProjectTab[] }> {
    return this.request('/settings/project-tabs', { method: 'PUT', body: JSON.stringify({ tabs }) })
  },
  async updateRenewalFeeRates(data: { government_fee: number; professional_fee: number; currency?: string }): Promise<any> {
    return this.request('/settings/renewal-fee-rates', { method: 'PUT', body: JSON.stringify(data) })
  },
  // ── Fee rate card ── (default: active rows only, for auto-fill lookups; pass includeInactive for the admin grid)
  async getFeeRateCards(opts?: { jurisdiction?: string; includeInactive?: boolean }): Promise<any[]> {
    const params = new URLSearchParams()
    if (opts?.jurisdiction) params.set('jurisdiction', opts.jurisdiction)
    if (opts?.includeInactive) params.set('include_inactive', '1')
    const q = params.toString()
    return this.request(`/fee-rate-cards${q ? `?${q}` : ''}`)
  },
  async createFeeRateCard(data: Record<string, unknown>): Promise<any> {
    return this.request('/fee-rate-cards', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateFeeRateCard(id: number | string, data: Record<string, unknown>): Promise<any> {
    return this.request(`/fee-rate-cards/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteFeeRateCard(id: number | string): Promise<any> {
    return this.request(`/fee-rate-cards/${id}`, { method: 'DELETE' })
  },
  async uploadAvatar(file: File): Promise<{ ok: boolean; avatar_url: string }> {
    const form = new FormData()
    form.append('avatar', file)
    const token = document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''
    const res = await fetch('/api/settings/avatar', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': decodeURIComponent(token), Accept: 'application/json' },
      body: form,
    })
    if (!res.ok) { const e = await res.json().catch(() => ({})); throw new Error((e as any).message || 'Upload failed') }
    return res.json()
  },
  async removeAvatar(): Promise<{ ok: boolean }> {
    return this.request('/settings/avatar', { method: 'DELETE' })
  },
  async requestReminderHelp(id: number, targetUserId: number, note?: string): Promise<{ ok: boolean }> {
    return this.request(`/reminders/${id}/help-request`, { method: 'POST', body: JSON.stringify({ target_user_id: targetUserId, note: note ?? null }) })
  },

  // ── Compliance ──
  async getComplianceStats(): Promise<{ critical: number; at_risk: number; on_track: number; compliant: number; unverified: number }> {
    return this.request('/compliance/stats')
  },
  async getCompliance(): Promise<Record<string, unknown>[]> {
    const res = await this.request<PaginatedResponse<Record<string, unknown>> | Record<string, unknown>[]>('/compliance')
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Record<string, unknown>>).data ?? [])
  },
  async getCompliancePaged(params?: URLSearchParams): Promise<PaginatedResponse<Record<string, unknown>>> {
    const query = params ? '?' + params.toString() : ''
    return this.request(`/compliance${query}`)
  },
  async createCompliance(data: Record<string, unknown>): Promise<Record<string, unknown>> {
    return this.request('/compliance', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateCompliance(id: number | string, data: { assignee_id?: number | null; note?: string; resolved?: boolean }): Promise<Record<string, unknown>> {
    return this.request(`/compliance/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async verifyCompliance(id: number | string, action: 'paid' | 'not_due', paidOn?: string): Promise<{ ok: boolean }> {
    return this.request(`/compliance/${id}/verify`, { method: 'POST', body: JSON.stringify({ action, paid_on: paidOn }) })
  },
  async remindCompliance(id: number | string): Promise<{ message: string }> {
    return this.request(`/compliance/${id}/remind`, { method: 'POST' })
  },

  // ── Reminders ──
  async getReminders(): Promise<Record<string, unknown>[]> {
    const res = await this.request<PaginatedResponse<Record<string, unknown>> | Record<string, unknown>[]>('/reminders')
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Record<string, unknown>>).data ?? [])
  },
  async createReminder(data: Record<string, unknown>): Promise<Record<string, unknown>> {
    return this.request('/reminders', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateReminder(id: number | string, data: { completed: boolean }): Promise<Record<string, unknown>> {
    return this.request(`/reminders/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteReminder(id: number | string): Promise<{ message: string }> {
    return this.request(`/reminders/${id}`, { method: 'DELETE' })
  },
  async getReminderProfile(): Promise<ReminderProfile> {
    return this.request('/reminder-profile')
  },
  async updateReminderProfile(data: ReminderProfile): Promise<ReminderProfile> {
    return this.request('/reminder-profile', { method: 'PUT', body: JSON.stringify(data) })
  },
  async previewReminderProfile(): Promise<{ counts: Record<'overdue' | 'red' | 'amber' | 'green', number>; data: DocketWorklistItem[] }> {
    return this.request('/reminder-profile/preview', { method: 'POST' })
  },
  async getDocketWorklist(params?: URLSearchParams): Promise<PaginatedResponse<DocketWorklistItem>> {
    return this.request(`/docket/worklist${params ? `?${params.toString()}` : ''}`)
  },
  async getEmployeeWorkload(): Promise<{ user_id: number; project_count: number; tracker_count: number; total: number }[]> {
    return this.request('/hrms/employees/workload')
  },

  // ── Feedback / CSAT ──
  async getFeedback(): Promise<Record<string, unknown>[]> {
    const res = await this.request<PaginatedResponse<Record<string, unknown>> | Record<string, unknown>[]>('/feedback')
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Record<string, unknown>>).data ?? [])
  },
  async requestFeedback(data: { project_id: number; subject?: string }): Promise<{ message: string }> {
    return this.request('/feedback/request', { method: 'POST', body: JSON.stringify(data) })
  },
  async getFeedbackRequests(): Promise<any[]> {
    return this.request('/feedback/requests')
  },
  async rateFeedbackRequest(id: number, data: { rating: number; comment?: string }): Promise<{ ok: boolean }> {
    return this.request(`/feedback/requests/${id}/rate`, { method: 'POST', body: JSON.stringify(data) })
  },

  // ── Performance ──
  async getPerformance(): Promise<{ reviews: Record<string, unknown>[]; goals: Record<string, unknown>[]; feedback360: Record<string, unknown>[] }> {
    return this.request('/performance')
  },
  async createPerformanceReview(data: { employee_id: number; period: string }): Promise<{ ok: boolean; id: number }> {
    return this.request('/performance/reviews', { method: 'POST', body: JSON.stringify(data) })
  },
  async submitPerformanceReview(id: number | string, data: { scores: Record<string, number>; comments?: string }): Promise<{ message: string }> {
    return this.request(`/performance/reviews/${id}/submit`, { method: 'POST', body: JSON.stringify(data) })
  },

  // ── Recruitment ──
  async getRecruitment(): Promise<{ jobs: Record<string, unknown>[]; pipeline: Record<string, unknown>[] }> { return this.request('/recruitment') },
  async createJob(data: Record<string, unknown>): Promise<Record<string, unknown>> {
    return this.request('/recruitment/jobs', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateJob(id: number | string, data: { status: string }): Promise<Record<string, unknown>> {
    return this.request(`/recruitment/jobs/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },

  // ── Offboarding ──
  async getOffboarding(): Promise<{ cases: Record<string, unknown>[]; completed: Record<string, unknown>[] }> { return this.request('/offboarding') },
  async createOffboarding(data: Record<string, unknown>): Promise<Record<string, unknown>> {
    return this.request('/offboarding', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateOffboardingChecklist(id: number | string, checklist: boolean[]): Promise<Record<string, unknown>> {
    return this.request(`/offboarding/${id}/checklist`, { method: 'PUT', body: JSON.stringify({ checklist }) })
  },

  // ── Integrations ──
  async getIntegrations(): Promise<Record<string, unknown>[]> { return this.request('/integrations') },
  async toggleIntegration(slug: string): Promise<{ ok: boolean; connected: boolean; message: string }> {
    return this.request(`/integrations/${slug}/toggle`, { method: 'POST' })
  },
  async saveIntegrationConfig(slug: string, apiKey: string, extra: { model?: string; api_keys?: string[] } = {}): Promise<{ ok: boolean; message: string }> {
    return this.request(`/integrations/${slug}/config`, { method: 'POST', body: JSON.stringify({ api_key: apiKey, ...extra }) })
  },
  async saveZohoConfig(data: { client_id: string; client_secret: string; refresh_token: string; organization_id: string; region?: string }): Promise<{ ok: boolean; message: string }> {
    return this.request('/integrations/zoho/config', { method: 'POST', body: JSON.stringify(data) })
  },
  async saveRestVerifierConfig(slug: 'api_setu' | 'entitylocker', data: { client_id: string; client_secret: string; base_url: string; verify_path: string }): Promise<{ ok: boolean; message: string }> {
    return this.request(`/integrations/${slug}/config`, { method: 'POST', body: JSON.stringify(data) })
  },
  async saveEpoConfig(data: { consumer_key: string; consumer_secret: string }): Promise<{ ok: boolean; message: string }> {
    return this.request('/integrations/epo_ops/config', { method: 'POST', body: JSON.stringify(data) })
  },
  async getEpoProposals(): Promise<EpoProposal[]> {
    return this.request('/integrations/epo/proposals')
  },
  async startEpoSync(application?: string): Promise<{ ok: boolean; running: boolean }> {
    return this.request('/integrations/epo/sync', { method: 'POST', body: JSON.stringify({ application: application || null }) })
  },
  async getEpoSyncStatus(): Promise<EpoSyncStatus> {
    return this.request('/integrations/epo/sync-status')
  },
  async decideEpoProposal(id: number, action: 'approve' | 'reject'): Promise<{ ok: boolean }> {
    return this.request(`/integrations/epo/proposals/${id}/${action}`, { method: 'POST', body: JSON.stringify({}) })
  },
  async saveDigiLockerConfig(data: { client_id: string; client_secret: string; authorize_url: string; token_url: string; document_pull_url: string; redirect_uri: string }): Promise<{ ok: boolean; message: string }> {
    return this.request('/integrations/digilocker/config', { method: 'POST', body: JSON.stringify(data) })
  },
  async testIntegration(slug: string): Promise<{ ok: boolean; message: string }> {
    return this.request(`/integrations/${slug}/test`, { method: 'POST' })
  },
  async getZohoClientSummary(clientId: number | string): Promise<ZohoClientSummary> {
    return this.request(`/integrations/zoho/clients/${clientId}/summary`)
  },
  async getZohoMySummary(): Promise<ZohoClientSummary> {
    return this.request('/integrations/zoho/me/summary')
  },
  async getZohoProjectSummary(projectId: number | string): Promise<ZohoClientSummary> {
    return this.request(`/integrations/zoho/projects/${projectId}/summary`)
  },
  async zohoMatchBatch(uins: string[]): Promise<Record<string, { status: string | null; balance: number | null; total: number; url: string | null }>> {
    return this.request('/integrations/zoho/match', { method: 'POST', body: JSON.stringify({ uins }) })
  },
  async zohoSyncNow(): Promise<{ ok: boolean; message: string }> {
    return this.request('/integrations/zoho/sync', { method: 'POST' })
  },
  async zohoEmergencySync(): Promise<{ ok: boolean; message: string }> {
    return this.request('/integrations/zoho/emergency-sync', { method: 'POST' })
  },
  async zohoConfigureAddon(limit: number): Promise<{ ok: boolean; limit: number }> {
    return this.request('/integrations/zoho/addon-limit', { method: 'POST', body: JSON.stringify({ limit }) })
  },
  async zohoAddonSync(): Promise<{ ok: boolean; message: string }> {
    return this.request('/integrations/zoho/addon-sync', { method: 'POST' })
  },
  async zohoRefreshRecord(id: number): Promise<{ ok: boolean; message: string }> {
    return this.request(`/integrations/zoho/records/${id}/sync`, { method: 'POST' })
  },
  async zohoQuotePreview(kind: 'standard' | 'in', id: number, search: string, customerId: string, lookup = false): Promise<ZohoQuotePreview> {
    const query = new URLSearchParams({ search })
    if (customerId) query.set('customer_id', customerId)
    if (lookup) query.set('lookup', '1')
    return this.request(`/integrations/zoho/quotes/${kind}/${id}?${query}`)
  },
  async zohoSendQuote(kind: 'standard' | 'in', id: number, customerId: string, version: string): Promise<{ state: string; estimate_id: string; message: string }> {
    return this.request(`/integrations/zoho/quotes/${kind}/${id}`, { method: 'POST', body: JSON.stringify({ customer_id: customerId, version, review_confirmed: true }) })
  },
  async zohoDeleteQuoteInZoho(kind: 'standard' | 'in', id: number): Promise<{ state: string; estimate_id: string; message: string }> {
    return this.request(`/integrations/zoho/quotes/${kind}/${id}/delete-in-zoho`, { method: 'POST' })
  },
  async zohoConvertQuoteToInvoice(kind: 'standard' | 'in', id: number): Promise<{ state: string; estimate_id: string; invoice_id: string | null; message: string }> {
    return withQuoteFirstReason((reason) => this.request(`/integrations/zoho/quotes/${kind}/${id}/convert-to-invoice`, { method: 'POST', body: JSON.stringify(reason ? { override_reason: reason } : {}) }))
  },
  async zohoSyncStatus(): Promise<{ budget: { used: number; limit: number; remaining: number; nightly_limit: number; evening_used: number; addon_limit: number; addon_used: number; pools: Record<'automatic' | 'manual_read' | 'write' | 'emergency' | 'addon', { used: number; limit: number; remaining: number }> }; pending: number; evening: { evening_eligible_date: string | null; pause_reason: string | null; completed_at: string | null } | null; deletions: { mode: string; configured: boolean; pending: number; failed: number; last_received_at: string | null }; last_run: { status: string; summary: string; created_at: string } | null }> {
    return this.request('/integrations/zoho/sync-status')
  },
  async downloadZohoPdf(id: number): Promise<void> {
    const response = await fetch(`/api/integrations/zoho/records/${id}/pdf`, { credentials: 'same-origin', headers: { Accept: 'application/pdf' } })
    if (!response.ok) throw new Error('PDF is awaiting the nightly sync. Manual record refresh does not download PDFs.')
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')
    link.href = url
    link.download = `zoho-${id}.pdf`
    link.click()
    URL.revokeObjectURL(url)
  },
  async getZohoMonthlyAnalytics(): Promise<{ month: string; total: number }[]> {
    return this.request('/integrations/zoho/analytics/monthly')
  },
  async getZohoAll(params?: URLSearchParams): Promise<PaginatedResponse<ZohoAllRow>> {
    return this.request(`/integrations/zoho/all${params ? `?${params}` : ''}`)
  },
  async getZohoOpeningBalances(params?: URLSearchParams): Promise<PaginatedResponse<ZohoOpeningBalanceRow>> {
    return this.request(`/integrations/zoho/opening-balances${params ? `?${params}` : ''}`)
  },
  async linkZohoProject(id: number, project_id: number | null): Promise<any> {
    return this.request(`/integrations/zoho/${id}/link-project`, { method: 'PUT', body: JSON.stringify({ project_id }) })
  },

  // ── Client Portal ──
  async getPortalClients(): Promise<Record<string, unknown>[]> { return this.request('/portal/clients') },
  async togglePortal(clientId: number | string): Promise<{ message: string }> {
    return this.request(`/portal/clients/${clientId}/toggle`, { method: 'POST' })
  },
  async portalInviteAll(): Promise<{ ok: boolean; invited: number }> {
    return this.request('/portal/invite-all', { method: 'POST' })
  },
  async createPortal(data: { client_id: number; name?: string; email: string; password: string }): Promise<any> {
    return this.request('/portal/create', { method: 'POST', body: JSON.stringify(data) })
  },
  async resetUserPassword(userId: number | string, password: string): Promise<{ ok: boolean }> {
    return this.request(`/users/${userId}/reset-password`, { method: 'PUT', body: JSON.stringify({ password }) })
  },
  async resetPortalPassword(clientId: number | string, password: string): Promise<{ ok: boolean }> {
    return this.request(`/portal/clients/${clientId}/reset-password`, { method: 'POST', body: JSON.stringify({ password }) })
  },
  async portalBulk(action: 'enable' | 'disable' | 'delete', ids: number[]): Promise<{ ok: boolean; affected: number }> {
    return this.request('/portal/bulk', { method: 'POST', body: JSON.stringify({ action, ids }) })
  },
  async getPortalClientUsers(clientId: number): Promise<PortalUser[]> {
    return this.request(`/portal/clients/${clientId}/users`)
  },
  async addPortalClientUser(clientId: number, data: NewPortalUser): Promise<{ ok: boolean; user: PortalUser }> {
    return this.request(`/portal/clients/${clientId}/users`, { method: 'POST', body: JSON.stringify(data) })
  },
  async removePortalClientUser(clientId: number, userId: number): Promise<{ ok: boolean }> {
    return this.request(`/portal/clients/${clientId}/users/${userId}`, { method: 'DELETE' })
  },
  async getPortalSettings(): Promise<{ emails_paused: boolean }> { return this.request('/portal/settings') },
  async updatePortalSettings(data: { emails_paused: boolean }): Promise<{ emails_paused: boolean }> {
    return this.request('/portal/settings', { method: 'PUT', body: JSON.stringify(data) })
  },
  async resetPortalUserPassword(clientId: number, userId: number, password: string): Promise<{ ok: boolean }> {
    return this.request(`/portal/clients/${clientId}/users/${userId}/reset-password`, { method: 'POST', body: JSON.stringify({ password }) })
  },

  // ── Bulk operations ──
  /** One change across many records; each item reports ok or why it was not changed. */
  async bulkExecute(data: { entity: string; ids: number[]; action: string; params?: Record<string, unknown> }): Promise<BulkResult> {
    return this.request('/bulk/execute', { method: 'POST', body: JSON.stringify(data) })
  },

  // ── Payroll ──
  async getPayrollRuns(): Promise<{ runs: PayrollRun[]; ytd_paid: number; can_manage: boolean; can_pay: boolean }> {
    return this.request('/payroll/runs')
  },
  async getPayrollRun(id: number | string): Promise<PayrollRun> { return this.request(`/payroll/runs/${id}`) },
  async createPayrollRun(period: string, runType?: 'Regular' | 'OffCycle'): Promise<{ run: PayrollRun; message: string; skipped_employees?: string[] }> {
    return this.request('/payroll/runs', { method: 'POST', body: JSON.stringify({ period, run_type: runType }) })
  },
  async deletePayrollRun(id: number | string): Promise<{ message: string }> {
    return this.request(`/payroll/runs/${id}`, { method: 'DELETE' })
  },
  async submitPayrollRunForApproval(id: number | string): Promise<PayrollRun> {
    return this.request(`/payroll/runs/${id}/submit-for-approval`, { method: 'POST' })
  },
  async approvePayrollRun(id: number | string): Promise<PayrollRun> {
    return this.request(`/payroll/runs/${id}/approve`, { method: 'POST' })
  },
  async rejectPayrollRun(id: number | string, reason: string): Promise<PayrollRun> {
    return this.request(`/payroll/runs/${id}/reject`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  async recallPayrollRun(id: number | string): Promise<PayrollRun> {
    return this.request(`/payroll/runs/${id}/recall`, { method: 'POST' })
  },
  async payPayrollRun(id: number | string): Promise<PayrollRun> {
    return this.request(`/payroll/runs/${id}/pay`, { method: 'POST' })
  },
  async payPayrollRunSelected(id: number | string, payslipIds: number[]): Promise<PayrollRun> {
    return this.request(`/payroll/runs/${id}/pay-selected`, { method: 'POST', body: JSON.stringify({ payslip_ids: payslipIds }) })
  },
  bankAdviceUrl(runId: number | string): string {
    return `/api/payroll/runs/${runId}/bank-advice`
  },
  async getBankAdvicePreview(runId: number | string): Promise<any> {
    return this.request(`/payroll/runs/${runId}/bank-advice/preview`)
  },
  async signBankAdvice(runId: number | string, data: { pin: string; verified: boolean }): Promise<any> {
    return this.request(`/payroll/runs/${runId}/bank-advice/sign`, { method: 'POST', body: JSON.stringify(data) })
  },
  tdsWorksheetsUrl(runId: number | string): string {
    return `/api/payroll/runs/${runId}/tds-worksheets`
  },
  async updatePayslip(id: number | string, data: { lop_days?: number; tds?: number; health_insurance?: number; other_deductions?: number; conveyance_allowance?: number; festive_bonus?: number; reimbursements?: number; hours_logged?: string }): Promise<Payslip> {
    return this.request(`/payroll/payslips/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  /** Sign one payslip with the payroll signatory's PIN (publishes it to the employee). */
  async signInternalPayslip(id: number | string, pin: string): Promise<{ message: string }> {
    return this.request(`/payroll/payslips/${id}/internal-sign`, { method: 'POST', body: JSON.stringify({ pin }) })
  },
  /** Sign & publish every payslip of a finalized or paid run with the signatory's PIN. */
  async publishPayrollRun(runId: number | string, pin: string): Promise<{ message: string; signed: number; total: number }> {
    return this.request(`/payroll/runs/${runId}/publish`, { method: 'POST', body: JSON.stringify({ pin }) })
  },
  /** What changing a case's service / office would do (docket, workflow, landing stage). Saves nothing. */
  async getServiceChangePreview(projectId: number | string, office: string, service: string): Promise<ServiceChangePreview> {
    return this.request(`/projects/${projectId}/service-change-preview?office=${encodeURIComponent(office)}&service=${encodeURIComponent(service)}`)
  },
  async previewManualPayslip(employeeId: number | string, data: ManualPayslipInput): Promise<ManualPayslipPreview> {
    return this.request(`/payroll/employees/${employeeId}/manual-payslip/preview`, { method: 'POST', body: JSON.stringify(data) })
  },
  async createManualPayslip(employeeId: number | string, data: ManualPayslipInput & { pin: string }): Promise<{ message: string; payslip: Payslip }> {
    return this.request(`/payroll/employees/${employeeId}/manual-payslip`, { method: 'POST', body: JSON.stringify(data) })
  },
  async withholdPayslip(id: number | string, reason: string): Promise<Payslip> {
    return this.request(`/payroll/payslips/${id}/withhold`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  async revertWithholdPayslip(id: number | string): Promise<Payslip> {
    return this.request(`/payroll/payslips/${id}/revert-withhold`, { method: 'POST' })
  },
  async releaseWithheldSalary(employeeId: number | string, payrollRunId: number | string): Promise<Payslip> {
    return this.request(`/payroll/employees/${employeeId}/release-withheld`, { method: 'POST', body: JSON.stringify({ payroll_run_id: payrollRunId }) })
  },
  async getLopAdjustments(): Promise<LopAdjustment[]> {
    return this.request('/payroll/lop-adjustments')
  },
  async createLopAdjustment(data: { employee_id: number; adjustment_type: 'Reversal' | 'Correction'; days: number; period: string; reason?: string }): Promise<LopAdjustment> {
    return this.request('/payroll/lop-adjustments', { method: 'POST', body: JSON.stringify(data) })
  },
  async getMyPayslips(): Promise<Payslip[]> {
    const res = await this.request<PaginatedResponse<Payslip> | Payslip[]>('/payroll/my-slips')
    return Array.isArray(res) ? res : ((res as PaginatedResponse<Payslip>).data ?? [])
  },
  payslipPdfUrl(id: number | string): string {
    return `/api/payroll/payslips/${id}/pdf`
  },
  async downloadPdf(endpoint: string, filename: string): Promise<void> {
    const response = await fetch(endpoint, { credentials: 'same-origin', headers: { Accept: 'application/pdf' } })
    if (!response.ok) throw new Error(response.status === 401 ? 'Your session has expired. Please sign in again.' : 'Could not download the PDF.')
    const blob = await response.blob(); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.download = filename; link.click(); URL.revokeObjectURL(url)
  },
  yearlyPayslipPdfUrl(employeeId: number | string, fiscalYear?: number | string): string {
    return `/api/payroll/employees/${employeeId}/yearly-pdf${fiscalYear ? `?fiscal_year=${fiscalYear}` : ''}`
  },
  /** `from`/`to` as "YYYY-MM" — covers quarterly, half-yearly, and any custom range (max 12 months). */
  payslipSummaryUrl(employeeId: number | string, from: string, to: string): string {
    return `/api/payroll/employees/${employeeId}/payslip-summary?from=${from}&to=${to}`
  },
  salaryCertificateUrl(employeeId: number | string): string {
    return `/api/payroll/employees/${employeeId}/salary-certificate`
  },
  async downloadSalaryCertificate(employeeId: number | string): Promise<void> {
    return this.downloadPdf(this.salaryCertificateUrl(employeeId), `salary-certificate-${employeeId}.pdf`)
  },
  async getPayrollPortalDashboard(): Promise<{
    upcoming_run: { period: string; already_created: boolean }
    latest_run: PayrollRun | null
    employee_count: number
    ytd: { gross: number; deductions: number; net: number; pf: number; esi: number; tds: number }
    cost_trend: { period: string; gross: number; deductions: number; net: number }[]
  }> {
    return this.request('/payroll-portal/dashboard')
  },
  async getPendingReimbursements(): Promise<any[]> {
    return this.request('/payroll-portal/approvals/reimbursements')
  },
  async getLoans(): Promise<any[]> {
    return this.request('/loans')
  },
  async getMyLoans(): Promise<any[]> {
    return this.request('/loans/mine')
  },
  async createLoan(data: { employee_id: number; principal_amount: number; monthly_installment: number; start_period: string; notes?: string }): Promise<any> {
    return this.request('/loans', { method: 'POST', body: JSON.stringify(data) })
  },
  async closeLoan(id: number | string): Promise<any> {
    return this.request(`/loans/${id}/close`, { method: 'POST' })
  },
  async requestLoan(data: { principal_amount: number; monthly_installment: number; reason?: string }): Promise<any> {
    return this.request('/loans/request', { method: 'POST', body: JSON.stringify(data) })
  },
  async approveLoanRequest(id: number | string, data: { start_period: string; monthly_installment?: number }): Promise<any> {
    return this.request(`/loans/${id}/approve-request`, { method: 'POST', body: JSON.stringify(data) })
  },
  async rejectLoanRequest(id: number | string): Promise<any> {
    return this.request(`/loans/${id}/reject-request`, { method: 'POST' })
  },
  async getContractors(): Promise<any[]> {
    return this.request('/contractors')
  },
  async createContractor(data: Record<string, unknown>): Promise<any> {
    return this.request('/contractors', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateContractor(id: number | string, data: Record<string, unknown>): Promise<any> {
    return this.request(`/contractors/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteContractor(id: number | string): Promise<{ ok: boolean }> {
    return this.request(`/contractors/${id}`, { method: 'DELETE' })
  },
  async recordContractorPayment(id: number | string, data: { invoice_number: string; invoice_date: string; amount: number; tds_deducted?: number; status?: 'Pending' | 'Paid' }): Promise<any> {
    return this.request(`/contractors/${id}/payments`, { method: 'POST', body: JSON.stringify(data) })
  },
  async saveInvestmentDeclaration(data: {
    financial_year: number
    regime_choice: 'old' | 'new'
    section_80c_amount?: number
    section_80ccd1b_amount?: number
    section_80d_amount?: number
    section_80e_amount?: number
    section_80g_amount?: number
    section_80tta_amount?: number
    hra_rent_paid?: number
    housing_type?: 'rent' | 'self_occupied_loan'
    home_loan_interest_declared?: number
    other_income_declared?: number
    previous_employer_salary?: number
    lta_exemption_claimed?: number
    section_80gg_amount?: number
    section_80dd_amount?: number
    section_80ddb_amount?: number
    section_80ee_amount?: number
    section_80eea_amount?: number
    section_80gga_amount?: number
    section_80ggc_amount?: number
  }): Promise<any> {
    return this.request('/investment-declarations', { method: 'POST', body: JSON.stringify(data) })
  },
  async submitInvestmentDeclaration(id: number | string): Promise<any> {
    return this.request(`/investment-declarations/${id}/submit`, { method: 'POST' })
  },
  async getMyInvestmentDeclarations(): Promise<any[]> {
    return this.request('/investment-declarations/mine')
  },
  async getPendingInvestmentDeclarations(): Promise<any[]> {
    return this.request('/investment-declarations/pending')
  },
  async getInvestmentDeclarationsForEmployee(employeeId: number | string): Promise<any[]> {
    return this.request(`/investment-declarations/employee/${employeeId}`)
  },
  async saveInvestmentDeclarationForEmployee(employeeId: number | string, data: {
    financial_year: number
    regime_choice: 'old' | 'new'
    section_80c_amount?: number
    section_80ccd1b_amount?: number
    section_80d_amount?: number
    section_80e_amount?: number
    section_80g_amount?: number
    section_80tta_amount?: number
    hra_rent_paid?: number
    housing_type?: 'rent' | 'self_occupied_loan'
    home_loan_interest_declared?: number
    other_income_declared?: number
    previous_employer_salary?: number
    lta_exemption_claimed?: number
    section_80gg_amount?: number
    section_80dd_amount?: number
    section_80ddb_amount?: number
    section_80ee_amount?: number
    section_80eea_amount?: number
    section_80gga_amount?: number
    section_80ggc_amount?: number
  }): Promise<any> {
    return this.request(`/investment-declarations/employee/${employeeId}`, { method: 'POST', body: JSON.stringify(data) })
  },

  // ── Proof of Investments (separate, document-backed review phase) ──
  async getPoiWindow(financialYear: number | string): Promise<{ financial_year: number; deadline_at: string; effective_payroll_month: string } | null> {
    return this.request(`/poi-windows/${financialYear}`)
  },
  async getPoiWindows(): Promise<any[]> {
    return this.request('/poi-windows')
  },
  async savePoiWindow(data: { financial_year: number; deadline_at: string; effective_payroll_month: string }): Promise<any> {
    return this.request('/poi-windows', { method: 'POST', body: JSON.stringify(data) })
  },
  async getMyProofOfInvestment(financialYear: number | string): Promise<any> {
    return this.request(`/proof-of-investments/mine/${financialYear}`)
  },
  async uploadPoiDocument(financialYear: number | string, section: string, file: File): Promise<any> {
    const formData = new FormData()
    formData.append('file', file)
    const response = await fetch(`/api/proof-of-investments/mine/${financialYear}/documents/${section}`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Upload failed')
    }
    return response.json()
  },
  async deletePoiDocument(documentId: number | string): Promise<{ ok: boolean }> {
    return this.request(`/proof-of-investments/documents/${documentId}`, { method: 'DELETE' })
  },
  poiDocumentDownloadUrl(documentId: number | string): string {
    return `/api/proof-of-investments/documents/${documentId}/download`
  },
  async getPendingProofOfInvestments(financialYear: number | string): Promise<any[]> {
    return this.request(`/proof-of-investments/pending/${financialYear}`)
  },
  async getProofOfInvestmentsForEmployee(employeeId: number | string): Promise<any[]> {
    return this.request(`/proof-of-investments/employee/${employeeId}`)
  },
  async setPoiApprovedAmounts(id: number | string, data: {
    approved_section_80c_amount?: number; approved_section_80ccd1b_amount?: number; approved_section_80d_amount?: number
    approved_section_80e_amount?: number; approved_section_80g_amount?: number; approved_section_80tta_amount?: number
    approved_hra_rent_paid?: number; approved_home_loan_interest_amount?: number; approved_other_income_amount?: number
    approved_previous_employer_salary?: number
    approved_lta_exemption_claimed?: number; approved_section_80gg_amount?: number; approved_section_80dd_amount?: number
    approved_section_80ddb_amount?: number; approved_section_80ee_amount?: number; approved_section_80eea_amount?: number
    approved_section_80gga_amount?: number; approved_section_80ggc_amount?: number
    approved_other_deductions_json?: Record<string, number>; rejection_reasons_json?: Record<string, string>
  }): Promise<any> {
    return this.request(`/proof-of-investments/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async considerPoiForIt(id: number | string): Promise<any> {
    return this.request(`/proof-of-investments/${id}/consider-for-it`, { method: 'POST' })
  },
  async approveAllAndConsiderPoi(financialYear: number | string): Promise<{ considered_count: number }> {
    return this.request(`/proof-of-investments/${financialYear}/approve-all-and-consider`, { method: 'POST' })
  },
  async submitInvestmentDeclarationForEmployee(employeeId: number | string, id: number | string): Promise<any> {
    return this.request(`/investment-declarations/employee/${employeeId}/${id}/submit`, { method: 'POST' })
  },
  async getEmployeePayslips(employeeId: number | string, fiscalYear?: number | string): Promise<any[]> {
    return this.request(`/payroll/employees/${employeeId}/payslips${fiscalYear ? `?fiscal_year=${fiscalYear}` : ''}`)
  },
  // ── Salary Management sheet ──
  async getSalarySheet(month: string): Promise<SalarySheet> { return this.request(`/salary-management/sheet?month=${encodeURIComponent(month)}`) },
  async getEmployeeSalary(employeeId: number | string): Promise<EmployeeSalary> { return this.request(`/salary-management/employee/${employeeId}`) },
  async saveSalaryChanges(effective_period: string, changes: { employee_id: number; new_base_pay: number; new_hra?: number | null; reason?: string }[]): Promise<{ results: { employee_id: number; ok: boolean; unchanged?: boolean; message?: string }[]; created: number; failed: number }> {
    return this.request('/salary-management/bulk', { method: 'POST', body: JSON.stringify({ effective_period, changes }) })
  },
  async importSalarySheet(file: File, effective_period: string): Promise<{ created: number; unchanged: number; errors: { row: number; code: string; message: string }[] }> {
    const form = new FormData(); form.append('file', file); form.append('effective_period', effective_period)
    const res = await fetch('/api/salary-management/import', { method: 'POST', headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' }, credentials: 'same-origin', body: form })
    const body = await res.json().catch(() => ({}))
    if (!res.ok) throw new Error((body as { message?: string }).message || 'Import failed')
    return body
  },
  async downloadSalarySheet(month: string): Promise<void> {
    const res = await fetch(`/api/salary-management/export?month=${encodeURIComponent(month)}`, { credentials: 'same-origin' })
    if (!res.ok) throw new Error('Export failed')
    const url = URL.createObjectURL(await res.blob())
    const a = document.createElement('a'); a.href = url; a.download = `salary-sheet-${month}.xlsx`; a.click(); URL.revokeObjectURL(url)
  },
  async resolveSalaryRevisions(ids: number[], action: 'Approved' | 'Rejected'): Promise<{ resolved: number }> {
    return this.request('/salary-revisions/bulk-resolve', { method: 'POST', body: JSON.stringify({ ids, action }) })
  },
  async getSalaryRevisions(): Promise<any[]> {
    return this.request('/salary-revisions')
  },
  async getPendingSalaryRevisions(): Promise<any[]> {
    return this.request('/salary-revisions/pending')
  },
  async proposeSalaryRevision(data: { employee_id: number; new_base_pay: number; new_hra?: number; effective_period: string; reason?: string }): Promise<any> {
    return this.request('/salary-revisions', { method: 'POST', body: JSON.stringify(data) })
  },
  async getForm16Documents(financialYear: number | string): Promise<any[]> {
    return this.request(`/form16/${financialYear}`)
  },
  async uploadForm16PartAZip(financialYear: number | string, zip: File): Promise<{ matched: any[]; unmatched: string[] }> {
    const formData = new FormData()
    formData.append('zip', zip)
    const response = await fetch(`/api/form16/${financialYear}/upload-part-a`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Upload failed')
    }
    return response.json()
  },
  form16DownloadUrl(employeeId: number | string, financialYear: number | string): string {
    return `/api/form16/${employeeId}/${financialYear}/download`
  },
  async requestForm16(financialYear: number | string): Promise<any> {
    return this.request(`/form16/${financialYear}/request`, { method: 'POST' })
  },
  async generateForm16(employeeId: number | string, financialYear: number | string): Promise<any> {
    return this.request(`/form16/${employeeId}/${financialYear}/generate`, { method: 'POST' })
  },
  async publishForm16(employeeId: number | string, financialYear: number | string): Promise<any> {
    return this.request(`/form16/${employeeId}/${financialYear}/publish`, { method: 'POST' })
  },
  async publishAllForm16(financialYear: number | string): Promise<{ published_count: number }> {
    return this.request(`/form16/${financialYear}/publish-all`, { method: 'POST' })
  },
  form24QExportUrl(financialYear: number | string): string {
    return `/api/form16/${financialYear}/export-24q`
  },

  // ── Taxes & Forms: TDS Liabilities, Challans, Form 24Q ──
  async getTdsLiabilities(params?: Record<string, string | number>): Promise<any[]> {
    const qs = params ? `?${new URLSearchParams(params as Record<string, string>).toString()}` : ''
    return this.request(`/tds-liabilities${qs}`)
  },
  async getChallans(params?: Record<string, string | number>): Promise<any[]> {
    const qs = params ? `?${new URLSearchParams(params as Record<string, string>).toString()}` : ''
    return this.request(`/challans${qs}`)
  },
  async recordChallan(data: {
    bsr_code: string; payment_date: string; serial_number: string; amount: number
    interest_amount?: number; penalty_amount?: number; financial_year: number; quarter?: number; notes?: string
  }): Promise<any> {
    return this.request('/challans', { method: 'POST', body: JSON.stringify(data) })
  },
  async associateChallan(id: number | string, allocations: { tds_liability_id: number; amount: number }[]): Promise<any> {
    return this.request(`/challans/${id}/associate`, { method: 'POST', body: JSON.stringify({ allocations }) })
  },
  async dissociateChallanAllocation(allocationId: number | string): Promise<{ ok: boolean }> {
    return this.request(`/challan-allocations/${allocationId}`, { method: 'DELETE' })
  },
  async getForm24QExceptions(financialYear: number | string, quarter: number | string): Promise<{ employee_code: string; employee_name: string; issue: string }[]> {
    return this.request(`/form-24q/${financialYear}/${quarter}/exceptions`)
  },
  form24QDownloadUrl(financialYear: number | string, quarter: number | string): string {
    return `/api/form-24q/${financialYear}/${quarter}/export`
  },

  async getTaxSlabConfigs(): Promise<any[]> {
    return this.request('/tax-slab-configs')
  },
  async createTaxSlabConfig(data: Record<string, unknown>): Promise<any> {
    return this.request('/tax-slab-configs', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateTaxSlabConfig(id: number | string, data: Record<string, unknown>): Promise<any> {
    return this.request(`/tax-slab-configs/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  /** Settings → Finance → Financial access (System Admin): logins that see all finance. */
  /** Settings → System → Open access (System Admin). */
  async updateOpenAccess(data: { clients: boolean; cases: boolean; portal: boolean }): Promise<OpenAccess> {
    return this.request('/settings/open-access', { method: 'PUT', body: JSON.stringify(data) })
  },
  async updateFinanceAccess(userIds: number[]): Promise<{ user_ids: number[] }> {
    return this.request('/settings/finance-access', { method: 'PUT', body: JSON.stringify({ user_ids: userIds }) })
  },
  async updatePayrollSettings(data: {
    signatory_user_id?: number | null
    pf_enabled?: boolean
    esi_enabled?: boolean
    lop_enabled?: boolean
    company_name?: string
    company_address?: string
    company_logo_url?: string
    company_tan?: string
    pay_day?: number
    signatory_name?: string
    signatory_designation?: string
  }): Promise<{ ok: boolean }> {
    return this.request('/settings/payroll', { method: 'PUT', body: JSON.stringify(data) })
  },

  // ── Salary components (admin-configured template) ──
  async getSalaryComponents(): Promise<SalaryComponent[]> { return this.request('/salary-components') },
  async createSalaryComponent(data: Partial<SalaryComponent>): Promise<SalaryComponent> {
    return this.request('/salary-components', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateSalaryComponent(id: number | string, data: Partial<SalaryComponent>): Promise<SalaryComponent> {
    return this.request(`/salary-components/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteSalaryComponent(id: number | string): Promise<{ ok: boolean }> {
    return this.request(`/salary-components/${id}`, { method: 'DELETE' })
  },
  async reorderSalaryComponents(ids: number[]): Promise<SalaryComponent[]> {
    return this.request('/salary-components/reorder', { method: 'POST', body: JSON.stringify({ ids }) })
  },

  // ── Reimbursements ──
  async getReimbursementTypes(includeInactive = false): Promise<ReimbursementType[]> {
    const q = includeInactive ? '?include_inactive=1' : ''
    return this.request(`/reimbursement-types${q}`)
  },
  async createReimbursementType(data: Partial<ReimbursementType>): Promise<ReimbursementType> {
    return this.request('/reimbursement-types', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateReimbursementType(id: number | string, data: Partial<ReimbursementType>): Promise<ReimbursementType> {
    return this.request(`/reimbursement-types/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteReimbursementType(id: number | string): Promise<{ ok: boolean }> {
    return this.request(`/reimbursement-types/${id}`, { method: 'DELETE' })
  },
  async submitReimbursement(data: {
    reimbursement_type_id: number; amount: number; claim_date: string; description?: string; receipt: File;
  }): Promise<ExpenseClaim> {
    const formData = new FormData()
    formData.append('reimbursement_type_id', String(data.reimbursement_type_id))
    formData.append('amount', String(data.amount))
    formData.append('claim_date', data.claim_date)
    if (data.description) formData.append('description', data.description)
    formData.append('receipt', data.receipt)
    const response = await fetch('/api/reimbursements', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || 'Submission failed')
    }
    return response.json()
  },
  async getMyReimbursements(params?: URLSearchParams): Promise<PaginatedResponse<ExpenseClaim>> {
    return this.request(`/reimbursements/mine${params ? `?${params}` : ''}`)
  },
  reimbursementReceiptUrl(id: number | string): string {
    return `/api/reimbursements/${id}/receipt`
  },
  async getLifecycleStats(roleFilter?: string): Promise<Record<string, number>> {
    const q = roleFilter && roleFilter !== 'all' ? `?role_filter=${roleFilter}` : ''
    return this.request(`/projects/lifecycle-stats${q}`)
  },
  /** Active cases per service code; `office` (IN, US) limits it to that patent office. */
  async getLifecycleServiceStats(roleFilter?: string, office?: string): Promise<Record<string, number>> {
    const params = new URLSearchParams()
    if (roleFilter && roleFilter !== 'all') params.set('role_filter', roleFilter)
    if (office) params.set('office', office)
    const q = params.toString()
    return this.request(`/projects/lifecycle-service-stats${q ? `?${q}` : ''}`)
  },
  async inspectImportSheets(file: File): Promise<{ sheets: { name: string; rows: number; is_data_sheet: boolean }[] }> {
    const formData = new FormData()
    formData.append('file', file)
    const response = await fetch('/api/projects/import/sheets', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || `Inspect failed: ${response.status}`)
    }
    return response.json()
  },
  async importProjects(clientId: number, file: File, skipDuplicates?: boolean, sheetName?: string): Promise<{ imported: number; skipped: number; errors: string[]; dockets: string[]; client: string } | { requires_confirmation: true; duplicates: { line: number; uin: string; reason: string }[] }> {
    const formData = new FormData()
    formData.append('client_id', String(clientId))
    formData.append('file', file)
    if (skipDuplicates !== undefined) formData.append('skip_duplicates', String(skipDuplicates))
    if (sheetName) formData.append('sheet_name', sheetName)
    const response = await fetch('/api/projects/import', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': getCsrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: formData,
    })
    if (!response.ok) {
      const err = await response.json().catch(() => ({}))
      throw new Error((err as { message?: string }).message || `Import failed: ${response.status}`)
    }
    return response.json()
  },
  async getPatentPortfolioStats(clientId?: number | null, roleFilter?: string): Promise<any> {
    const params = new URLSearchParams()
    if (clientId) params.set('client_id', String(clientId))
    if (roleFilter && roleFilter !== 'all') params.set('role_filter', roleFilter)
    const q = params.toString() ? '?' + params.toString() : ''
    return this.request(`/patent-portfolio/stats${q}`)
  },
  async getMyPortalUsers(): Promise<any[]> {
    return this.request('/my-portal/users')
  },
  async getStaffUsers(search?: string): Promise<any[]> {
    return this.request(`/staff-users${search ? `?search=${encodeURIComponent(search)}` : ''}`)
  },
  async createStaffUser(data: { name: string; email: string; role: string; password: string }): Promise<any> {
    return this.request('/staff-users', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateStaffUser(id: number, data: Partial<{ name: string; email: string; role: string; status: string }>): Promise<any> {
    return this.request(`/staff-users/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteStaffUser(id: number): Promise<{ ok: boolean }> {
    return this.request(`/staff-users/${id}`, { method: 'DELETE' })
  },
  async createMyPortalUser(data: { name: string; email: string; password: string; phone?: string; designation_id?: number | null; role?: "client" | "client_finance"; inventor?: Omit<InventorInput, 'client_id' | 'full_name' | 'email' | 'phone'> }): Promise<any> {
    return this.request('/my-portal/users', { method: 'POST', body: JSON.stringify(data) })
  },
  async getMyPortalInventorCases(userId: number): Promise<{ inventor: InventorRecord; cases: Array<{ id: number; project_code: string | null; docket_number: string | null; project_name: string | null; status: string | null; assigned: boolean }> }> {
    return this.request(`/my-portal/inventor-users/${userId}/cases`)
  },
  async assignMyPortalInventorCases(userId: number, projectIds: number[]): Promise<{ ok: boolean }> {
    return this.request(`/my-portal/inventor-users/${userId}/cases`, { method: 'PUT', body: JSON.stringify({ project_ids: projectIds }) })
  },
  async assignMyPortalDesignation(userId: number, designationId: number, inventor?: Omit<InventorInput, 'client_id' | 'full_name' | 'email' | 'phone'>): Promise<PortalUser> {
    return this.request(`/my-portal/users/${userId}`, { method: 'PUT', body: JSON.stringify({ designation_id: designationId, ...(inventor ? { inventor } : {}) }) })
  },
  async deleteMyPortalUser(userId: number): Promise<{ ok: boolean }> {
    return this.request(`/my-portal/users/${userId}`, { method: 'DELETE' })
  },
  async createApproval(data: { client_id?: number; approver_id?: number; title: string; description?: string; kind?: 'budget' | 'technical'; project_id?: number; document_ids?: number[] }): Promise<any> {
    return this.request('/approvals', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateApproval(id: number | string, data: { client_id?: number; approver_id?: number; title: string; description?: string; kind?: 'budget' | 'technical'; project_id?: number; document_ids?: number[] }): Promise<any> {
    return this.request(`/approvals/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async cancelApproval(id: number | string): Promise<{ ok: boolean }> {
    return this.request(`/approvals/${id}/cancel`, { method: 'POST' })
  },

  // Performance goals
  async createGoal(data: { title: string; description?: string; target_date?: string; category?: string }): Promise<Record<string, unknown>> {
    return this.request('/performance/goals', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateGoal(id: number | string, data: { title?: string; progress?: number; status?: string }): Promise<Record<string, unknown>> {
    return this.request(`/performance/goals/${id}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteGoal(id: number | string): Promise<{ message: string }> {
    return this.request(`/performance/goals/${id}`, { method: 'DELETE' })
  },
  async submitFeedback360(data: { reviewee_id: number; feedback: string; rating: number }): Promise<{ message: string }> {
    return this.request('/performance/feedback360', { method: 'POST', body: JSON.stringify(data) })
  },

  // Recruitment candidates
  async createCandidate(data: { job_id: number; name: string; email?: string; phone?: string; resume_url?: string; stage?: string }): Promise<Record<string, unknown>> {
    return this.request('/recruitment/candidates', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateCandidateStage(id: number | string, stage: string): Promise<Record<string, unknown>> {
    return this.request(`/recruitment/candidates/${id}`, { method: 'PUT', body: JSON.stringify({ stage }) })
  },

  // Portal recent activity
  async portalRecentActivity(): Promise<Record<string, unknown>[]> {
    return this.request('/portal/recent-activity')
  },

  async getClientTeam(): Promise<Record<string, unknown>[]> {
    return this.request('/portal/my-team')
  },

  // Integration logs
  async getIntegrationLogs(slug: string): Promise<Record<string, unknown>[]> {
    return this.request(`/integrations/${slug}/logs`)
  },

  // ── Recycle Bin ──
  async getRecycleBin(): Promise<{ projects: Record<string, unknown>[]; clients: Record<string, unknown>[]; documents: Record<string, unknown>[] }> {
    return this.request('/recycle-bin')
  },
  async recycleBinRestore(type: 'project' | 'client' | 'document', id: number): Promise<{ message: string }> {
    return this.request('/recycle-bin/restore', { method: 'POST', body: JSON.stringify({ type, id }) })
  },
  async recycleBinHardDelete(type: 'project' | 'client' | 'document', id: number): Promise<{ message: string }> {
    return this.request('/recycle-bin/hard-delete', { method: 'DELETE', body: JSON.stringify({ type, id }) })
  },
  async recycleBinBulkRestore(type: 'project' | 'client' | 'document', ids: number[]): Promise<{ message: string; restored: number }> {
    return this.request('/recycle-bin/bulk-restore', { method: 'POST', body: JSON.stringify({ type, ids }) })
  },
  async recycleBinBulkHardDelete(type: 'project' | 'client' | 'document', ids: number[]): Promise<{ message: string; deleted: number }> {
    return this.request('/recycle-bin/bulk-hard-delete', { method: 'DELETE', body: JSON.stringify({ type, ids }) })
  },

  async elevateProject(id: number, toService: string, note?: string): Promise<{ message: string; project: Project }> {
    return this.request(`/projects/${id}/elevate`, { method: 'POST', body: JSON.stringify({ to_service: toService, note }) })
  },

  async linkProjectPredecessor(id: number, predecessorId: number, note?: string): Promise<{ message: string }> {
    return this.request(`/projects/${id}/link-predecessor`, { method: 'POST', body: JSON.stringify({ predecessor_id: predecessorId, note }) })
  },

  async detectProjectChains(): Promise<{ chains: any[]; total: number }> {
    return this.request('/projects/detect-chains')
  },

  async bulkLinkProjectChains(pairs: { predecessor_id: number; successor_id: number; note?: string }[]): Promise<{ message: string; created: number; skipped: number }> {
    return this.request('/projects/bulk-link-chains', { method: 'POST', body: JSON.stringify({ pairs }) })
  },

  async docketImportPreview(file: File, mappingFile?: File | null): Promise<{
    total: number; importable: number; skipped: number; abandoned: number; granted: number;
    known_clients: number; unknown_clients: string[]; docket_conflicts: string[]; sample: any[];
    fuzzy_matches: any[];
  }> {
    const form = new FormData()
    form.append('file', file)
    if (mappingFile) form.append('mapping_file', mappingFile)
    const headers: Record<string, string> = { Accept: 'application/json', 'X-XSRF-TOKEN': getCsrfToken() }
    const res = await fetch('/api/projects/docket-import/preview', { method: 'POST', body: form, headers, credentials: 'same-origin' })
    if (!res.ok) { const e = await res.json().catch(() => ({})); throw new Error((e as any).message || `Error ${res.status}`) }
    return res.json()
  },

  async docketReconcilePreview(files: File[]): Promise<DocketReconcilePreview> {
    const form = new FormData()
    files.forEach((f) => form.append('files[]', f))
    const headers: Record<string, string> = { Accept: 'application/json', 'X-XSRF-TOKEN': getCsrfToken() }
    const res = await fetch('/api/projects/docket-import/reconcile/preview', { method: 'POST', body: form, headers, credentials: 'same-origin' })
    if (!res.ok) { const e = await res.json().catch(() => ({})); throw new Error((e as { message?: string }).message || `Error ${res.status}`) }
    return res.json()
  },

  async docketReconcileApply(token: string, accepted: number[]): Promise<{ applied: { id: number; docket_number: string; label: string }[]; skipped: { id: number; docket_number: string; label: string; reason: string }[] }> {
    return this.request('/projects/docket-import/reconcile/apply', { method: 'POST', body: JSON.stringify({ token, accepted }) })
  },

  async docketImport(file: File, opts: {
    skip_conflicts?: boolean; skip_transferred?: boolean;
    skip_unknown_clients?: boolean;
    default_partner_id?: number; default_manager_id?: number;
    mapping_file?: File | null;
  }): Promise<{ imported: number; skipped: number; errors: string[] }> {
    const form = new FormData()
    form.append('file', file)
    if (opts.mapping_file) form.append('mapping_file', opts.mapping_file)
    if (opts.skip_conflicts !== undefined) form.append('skip_conflicts', opts.skip_conflicts ? '1' : '0')
    if (opts.skip_transferred !== undefined) form.append('skip_transferred', opts.skip_transferred ? '1' : '0')
    if (opts.skip_unknown_clients !== undefined) form.append('skip_unknown_clients', opts.skip_unknown_clients ? '1' : '0')
    if (opts.default_partner_id) form.append('default_partner_id', String(opts.default_partner_id))
    if (opts.default_manager_id) form.append('default_manager_id', String(opts.default_manager_id))
    const headers: Record<string, string> = { Accept: 'application/json', 'X-XSRF-TOKEN': getCsrfToken() }
    const res = await fetch('/api/projects/docket-import/import', { method: 'POST', body: form, headers, credentials: 'same-origin' })
    if (!res.ok) { const e = await res.json().catch(() => ({})); throw new Error((e as any).message || `Error ${res.status}`) }
    return res.json()
  },
}

export interface DocketReconcileItem {
  id: number; project_id: number; docket_number: string; kind: string; label: string
  before: string | null; after: string | null; evidence: string; default: boolean
}
export interface DocketReconcileCase {
  reference: string; country: string; title: string; files: string[]; status: string; method: string; reason: string
  project_id: number | null; docket_number: string | null; change_count: number
}
export interface DocketReconcilePreview {
  token: string
  summary: { files: number; records: number; matched: number; unmatched: number; changes: number; default_selected: number }
  cases: DocketReconcileCase[]
  items: DocketReconcileItem[]
  unmatched: { reference: string; country: string; client: string; application_number: string; reason: string; status: string }[]
  unmapped_events: { docket_number: string; event: string; date: string }[]
  conflicts: string[]
}

// ── CSV Download Utility ──
export function downloadCSV(filename: string, rows: Record<string, unknown>[]): void {
  if (!rows.length) return
  const headers = Object.keys(rows[0])
  const csvContent = [
    headers.join(','),
    ...rows.map(row =>
      headers.map(h => {
        let val = row[h] == null ? '' : String(row[h])
        if (/^[=+\-@]/.test(val)) val = `'${val}`
        return val.includes(',') || val.includes('"') || val.includes('\n')
          ? `"${val.replace(/"/g, '""')}"` : val
      }).join(',')
    ),
  ].join('\n')
  const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' })   // BOM: Excel opens UTF-8 correctly
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  URL.revokeObjectURL(url)
}

export interface EpoSyncStatus {
  running: boolean
  last: { at: string; checked?: number; proposed?: number; unmatched?: number; stopped?: string | null; only?: string | null; error?: string } | null
}

export interface EpoProposal {
  id: number; docket: string | null; kind: 'event' | 'legal_status' | 'renewal_paid' | 'needs_match'; event: string | null; reference: string
  current_date: string | null; proposed_date: string | null; status: 'pending' | 'approved' | 'rejected'; note: string | null
}
