// Core entity interfaces for MYPL-CMS.
// These match the JSON shapes returned by the Laravel API.

export type UserRole =
  | 'super_admin' | 'partner' | 'manager' | 'hr'
  | 'finance' | 'associate' | 'paralegal' | 'galvanizer' | 'client' | 'client_admin'

export type UserStatus = 'Active' | 'Inactive'

export interface User {
  id: number
  name: string
  email: string
  role: UserRole
  status: UserStatus
  avatar_url?: string | null
  permissions?: Record<string, string>
}

// Admin-configurable Projects-list tab (see SettingsController::updateProjectTabs).
// The "others" tab (is_system: true) is the automatic catch-all for any service_code
// not explicitly assigned to another tab — it always has an empty `codes` list.
export interface ProjectTab {
  key: string
  label: string
  codes: string[]
  is_system: boolean
}

// Settings → Codes tab (see SettingsController::codesIndex/previewCodeRename/executeCodeRename).
export interface CodeRow {
  code: string
  label: string
  projects_count: number
}

export interface CodeTableCascadeCounts {
  updated: number
  skipped: number
  skipped_ids: number[]
}

// Shared shape returned by both the preview (rename-preview, read-only) and the execute
// (rename) endpoints — execute's response additionally has `ok: true` and persists the change.
export interface CodeRenameImpact {
  type: 'service' | 'country'
  old_code: string
  new_code: string
  projects: { updated: number; irregular: number; irregular_ids: number[] }
  fee_rate_cards: CodeTableCascadeCounts
  service_transition_rules: CodeTableCascadeCounts
  jurisdiction_lifecycle_templates: CodeTableCascadeCounts
  jurisdiction_tables: Record<string, number>
  project_tabs_hits: number
}

export interface CodeRenameResult extends CodeRenameImpact {
  ok: true
}

// previewCodeRename() returns this instead of CodeRenameImpact when the target code already
// exists as a separate, distinct catalog entry — signals the dialog to offer a merge instead.
export interface CodeMergeAvailable {
  merge_available: true
  old_code: string
  new_code: string
  existing_label: string
  existing_count: number
}

export interface CodeTableCascadeMergeCounts {
  updated: number
  discarded: number
  discarded_ids: number[]
}

// Shared shape returned by both the merge preview (merge-preview, read-only) and the execute
// (merge) endpoints — execute's response additionally has `ok: true` and persists the change.
export interface CodeMergeImpact {
  type: 'service' | 'country'
  old_code: string
  new_code: string
  projects: { updated: number; irregular: number; irregular_ids: number[] }
  fee_rate_cards: CodeTableCascadeMergeCounts
  service_transition_rules: CodeTableCascadeMergeCounts
  jurisdiction_lifecycle_templates: CodeTableCascadeMergeCounts
  jurisdiction_tables: Record<string, number>
  project_tabs_hits: number
}

export interface CodeMergeResult extends CodeMergeImpact {
  ok: true
}

export interface PaginatedResponse<T> {
  data: T[]
  total: number
  per_page: number
  current_page: number
  last_page: number
  has_more: boolean
}

// ── Clients ──────────────────────────────────────────────────────────────

export type GstType = 'B2B' | 'B2C' | 'Export' | 'Unregistered'
export type ClientStatus = 'Active' | 'Inactive' | 'Prospect' | 'On Hold'
export type ClientType = 'individual' | 'organization'

export interface ClientContact {
  id: number
  client_id: number
  name: string
  email?: string | null
  phone?: string | null
  role_type?: string | null
}

export interface Client {
  id: number
  client_code: string
  company_name: string
  legal_name?: string | null
  client_type: ClientType
  nationality: string
  gst_type: GstType
  has_gstin: boolean
  gstin?: string | null
  gstin_verification_status?: 'Unverified' | 'Verified' | 'Mismatch' | 'Failed'
  gstin_verified_at?: string | null
  gstin_verified_name?: string | null
  gstin_verified_address?: string | null
  pan_number?: string | null
  cin_number?: string | null
  cin_verification_status?: 'Unverified' | 'Verified' | 'Mismatch' | 'Failed'
  cin_verified_at?: string | null
  cin_verified_name?: string | null
  cin_verified_address?: string | null
  state?: string | null
  address?: string | null
  referred_by_code?: string | null
  fee_entity_tier?: string | null
  status: ClientStatus
  portal_enabled: boolean
  account_manager_id?: number | null
  contacts?: ClientContact[]
  projects_count?: number
  created_at: string
  updated_at: string
}

// ── Projects ─────────────────────────────────────────────────────────────

export type ProjectStatus = 'Open' | 'In Progress' | 'On Hold' | 'Closed' | 'Completed'
export type Urgency = 'Low' | 'Medium' | 'High' | 'Critical'
export type StageStatus = 'Pending' | 'In Progress' | 'Completed'

export interface ProjectStage {
  id: number
  project_id: number
  stage_name: string
  status: StageStatus
  sequence_order: number
  due_date?: string | null
}

export interface Project {
  id: number
  project_code: string
  docket_number: string
  project_name: string
  project_type: string
  case_type?: string | null
  patent_office_code?: string | null
  status: ProjectStatus
  urgency: Urgency
  hard_deadline?: string | null
  filing_date?: string | null
  patent_granted?: boolean
  service_code?: string | null
  client_id: number
  assigned_partner_id?: number | null
  assigned_manager_id?: number | null
  patent_engineer_id?: number | null
  client?: Pick<Client, 'id' | 'company_name' | 'legal_name' | 'client_code' | 'state' | 'nationality' | 'gst_type' | 'referred_by_code'>
  stages?: ProjectStage[]
  created_at: string
  updated_at: string
}

// ── Tasks ─────────────────────────────────────────────────────────────────

export type TaskStatus = 'Pending' | 'In Progress' | 'Review' | 'Completed' | 'Blocked'
export type TaskPriority = 'Low' | 'Medium' | 'High' | 'Urgent'

export interface Task {
  id: number
  title: string
  status: TaskStatus
  priority: TaskPriority
  due_date?: string | null
  project_id?: number | null
  assignee_id?: number | null
  reviewer_id?: number | null
  billable: boolean
  estimated_hours?: number | null
  actual_hours?: number | null
  project?: Pick<Project, 'id' | 'project_code' | 'project_name'>
  assignee?: Pick<User, 'id' | 'name'>
  created_at: string
}

// ── Invoices & Financial ──────────────────────────────────────────────────

export type InvoiceStatus =
  | 'Draft' | 'Sent' | 'Viewed' | 'Partially Paid' | 'Paid' | 'Overdue' | 'Cancelled'

export interface InvoiceItem {
  id?: number
  description: string
  quantity: number
  unit_rate: number
  amount: number
  tax_rate: number
}

export interface Invoice {
  id: number
  invoice_code: string
  client_id: number
  project_id?: number | null
  status: InvoiceStatus
  subtotal: number
  tax_amount: number
  total_amount: number
  balance_due: number
  issue_date: string
  due_date: string
  currency: string
  payment_terms?: string | null
  client?: Pick<Client, 'id' | 'company_name' | 'client_code'>
  items?: InvoiceItem[]
  created_at: string
}

// ── HRMS ─────────────────────────────────────────────────────────────────

export type EmploymentStatus = 'Active' | 'Inactive' | 'On Leave' | 'Terminated'
export type EmploymentType = 'Full-time' | 'Part-time' | 'Contract'

export interface Department {
  id: number
  name: string
}

export interface Designation {
  id: number
  title: string
  grade_band?: string | null
}

export interface Employee {
  id: number
  employee_code: string
  user_id: number
  full_name: string
  work_email: string
  phone?: string | null
  department_id?: number | null
  designation_id?: number | null
  employment_type: EmploymentType
  employment_status: EmploymentStatus
  work_location: string
  date_of_joining: string
  base_pay_monthly?: number | null
  hra_monthly?: number | null
  professional_tax_exempt?: boolean
  exclude_from_payroll?: boolean
  date_of_birth?: string | null
  father_name?: string | null
  gender?: string | null
  differently_abled_type?: string | null
  mobile?: string | null
  current_address?: string | null
  permanent_address?: string | null
  aadhaar_ssn_encrypted?: string | null
  aadhaar_verification_status?: 'Unverified' | 'Verified' | 'NameMismatch' | 'Failed'
  aadhaar_verified_at?: string | null
  aadhaar_verified_name?: string | null
  aadhaar_verified_dob?: string | null
  aadhaar_verified_address?: string | null
  pan_tax_id?: string | null
  pan_verification_status?: 'Unverified' | 'Verified' | 'NameMismatch' | 'Failed'
  pan_verified_at?: string | null
  pan_verified_dob?: string | null
  pan_verified_name?: string | null
  uan_pf_number?: string | null
  esi_number?: string | null
  nps_number?: string | null
  bank_account_number?: string | null
  bank_name?: string | null
  bank_ifsc_code?: string | null
  department?: Department
  designation?: Designation
  user?: Pick<User, 'id' | 'name' | 'email' | 'role' | 'status' | 'avatar_url'>
}

export interface Attendance {
  id: number
  employee_id: number
  attendance_date: string
  check_in?: string | null
  check_out?: string | null
  status: string
  duration_minutes?: number | null
  capture_method?: string | null
}

export type LeaveStatus = 'Pending' | 'Approved' | 'Rejected' | 'Cancelled'
export type LeaveType = 'Earned Leave' | 'Casual Leave' | 'Sick Leave' | 'LOP'

export interface LeaveRequest {
  id: number
  employee_id: number
  employee_name?: string
  leave_type: LeaveType
  from_date: string
  to_date: string
  total_days: number
  reason?: string | null
  status: LeaveStatus
  comments?: string | null
  is_mine?: boolean
}

export interface LeaveBalance {
  id: number
  employee_id: number
  year: number
  earned_leave: number
  casual_leave: number
  sick_leave: number
  lop_days: number
}

// ── Payroll ───────────────────────────────────────────────────────────────

export type PayrollRunStatus = 'Processing' | 'Draft' | 'PendingApproval' | 'Finalized' | 'Rejected' | 'Paid' | 'Failed'
export type PayrollRunType = 'Regular' | 'OffCycle'

export type SalaryComponentCalcType = 'flat' | 'percentage' | 'remainder' | 'employee_field'
export type SalaryComponentCategory = 'earning' | 'ctc_addon'

/** Admin-configured salary structure template row — see Settings > Payroll. */
export interface SalaryComponent {
  id: number
  name: string
  code: string
  calc_type: SalaryComponentCalcType
  category: SalaryComponentCategory
  value: number | null
  percentage_of: string | null
  sequence: number
  active: boolean
}

/** Snapshot of one earning/CTC-addon line on a payslip, frozen at generation time. */
export interface PayslipComponent {
  id: number
  payslip_id: number
  code: string
  name: string
  calc_type: SalaryComponentCalcType
  category: SalaryComponentCategory
  value: number | null
  percentage_of: string | null
  sequence: number
  amount: number
}

export interface Payslip {
  id: number
  payroll_run_id: number
  employee_id: number
  employee_name: string
  employee_code: string | null
  designation: string | null
  gross_salary: number
  lop_days: number
  lop_deduction: number
  // basic/hra are real for any run generated after the salary component
  // template existed — the full breakdown (incl. Variable Pay/CTC addons)
  // lives in `components` below.
  basic: number
  hra: number
  special_allowance: number
  pf_employee: number
  esi_employee: number
  professional_tax: number
  tds: number
  educational_cess: number
  health_insurance: number
  other_deductions: number
  total_deductions: number
  net_pay: number
  reimbursements: number
  paid_at?: string | null
  withheld: boolean
  withhold_reason?: string | null
  released_in_run_id?: number | null
  withheld_release_amount: number
  lop_adjustment_amount: number
  components?: PayslipComponent[]
  run?: Pick<PayrollRun, 'id' | 'period' | 'status'>
  employee?: Pick<Employee, 'id' | 'full_name' | 'employee_code'>
}

export interface PayrollRun {
  id: number
  period: string
  status: PayrollRunStatus
  run_type: PayrollRunType
  employee_count: number
  gross_total: number
  deductions_total: number
  net_total: number
  processed_by_id?: number | null
  finalized_at?: string | null
  paid_at?: string | null
  submitted_by_id?: number | null
  submitted_at?: string | null
  approved_by_id?: number | null
  approved_at?: string | null
  rejection_reason?: string | null
  payslips?: Payslip[]
  created_at: string
}

export type LopAdjustmentType = 'Reversal' | 'Correction'

export interface LopAdjustment {
  id: number
  employee_id: number
  payslip_id?: number | null
  adjustment_type: LopAdjustmentType
  days: number
  period: string
  reason?: string | null
  applied_in_run_id?: number | null
  status: 'Pending' | 'Applied'
  employee?: { id: number; full_name: string; employee_code: string | null }
  created_at: string
}

export interface ReimbursementType {
  id: number
  name: string
  code: string
  monthly_cap: number | null
  active: boolean
}

export type ExpenseClaimStatus = 'Pending' | 'Approved' | 'Rejected' | 'Paid'

export interface ExpenseClaim {
  id: number
  employee_id: number
  reimbursement_type_id: number | null
  category: string
  amount: number
  currency: string
  claim_date: string
  description: string | null
  receipt_path: string | null
  status: ExpenseClaimStatus
  approved_by_id: number | null
  payslip_id: number | null
  reimbursement_type?: Pick<ReimbursementType, 'id' | 'name'>
  payslip?: Pick<Payslip, 'id' | 'payroll_run_id'> & { run?: Pick<PayrollRun, 'id' | 'period' | 'status'> }
}

// ── Quotations ────────────────────────────────────────────────────────────

export type QuotationStatus = 'Draft' | 'Internal Pending' | 'Sent' | 'Accepted' | 'Expired' | 'Cancelled'
export type FeeStructure = 'Fixed Fee' | 'Hourly' | 'Blended'

export interface Quotation {
  id: number
  quote_code: string
  client_id: number
  project_id?: number | null
  valid_until: string
  fee_structure: FeeStructure
  estimated_hours: number
  hourly_rates?: Record<string, number> | null
  estimated_disbursements: number
  buffer_percentage: number
  total_amount: number
  currency: string
  status: QuotationStatus
  approved_by_id?: number | null
  client?: Pick<Client, 'id' | 'company_name' | 'client_code'>
  project?: Pick<Project, 'id' | 'project_code' | 'project_name'>
  created_at: string
  updated_at: string
}

// ── Audit Logs ────────────────────────────────────────────────────────────

export interface AuditLog {
  id: number
  user_id: number
  action: string
  subject_type: string
  subject_id?: number | null
  metadata?: Record<string, unknown> | null
  ip_address?: string | null
  user_agent?: string | null
  created_at: string
  user?: Pick<User, 'id' | 'name' | 'email' | 'avatar_url'>
}

// ── Patent Invoices — Indian clients ─────────────────────────────────────

export type PatentInvoiceType   = 'invoice' | 'quote'
export type PatentInvoiceStatus = 'Draft' | 'Sent' | 'Accepted' | 'Rejected' | 'Cancelled'

export interface PatentInvoiceIn {
  id: number
  type: PatentInvoiceType
  status: PatentInvoiceStatus
  /** "zoho": imported from Zoho Books (amounts, dates and status are changed in Zoho). */
  source?: "portal" | "zoho" | "usd_import"
  zoho_number?: string | null
  zoho_status?: string | null
  balance_due?: number | string | null
  payment_status?: string | null
  waived_amount?: number | string | null
  due_date?: string | null
  amount_split_pending?: boolean
  project_id: number | null
  client_id: number | null
  created_by_id?: number | null
  // InvoiceTrakUSD form fields
  entered_by_id?: number | null
  client_manager_id?: number | null
  circle?: 'A' | 'B' | 'O' | null
  payment_terms?: string | null
  payment_days?: number | null
  service_code_2?: string | null
  service_code_3?: string | null
  rate_stale?: boolean
  // UIN
  docket_number: string
  invoice_uin?: string | null
  // Dates
  invoice_date?: string | null
  tax_invoice_date?: string | null
  tax_serial_number?: string | null
  // Auto UIN-derived
  client_code_prefix?: string | null
  invention_number?: string | null
  patent_office_code?: string | null
  // Auto from project
  first_inventor_name?: string | null
  invention_title?: string | null
  service_code?: string | null
  // Auto from client
  client_name?: string | null
  client_reference?: string | null
  state_of_supply?: string | null
  // Manual
  entity_status?: string | null
  patent_office_application_number?: string | null
  additional_information?: string | null
  patent_office_acknowledgement?: string | null
  remarks?: string | null
  uin_old?: string | null
  uin_old_2?: string | null
  // Financials
  patent_office_fees: number
  service_fees: number
  discount_percentage?: number
  discount_amount?: number
  other_expenses: number
  igst_amount: number
  cgst_amount: number
  sgst_amount: number
  invoice_amount: number
  // Internal
  attorney_fees?: number | null
  consultant_fees?: number | null
  referral_fees?: number | null
  net_revenue?: number | null
  currency: string
  /** Export of services (USD) under LUT */
  supply_type?: 'domestic' | 'export_lut'
  exchange_rate?: number | string | null
  rate_date?: string | null
  rate_source?: string | null
  rate_overridden?: boolean
  forex_charge_pct?: number | string | null
  forex_charge_amount?: number | string | null
  lut_number?: string | null
  lut_date?: string | null
  place_of_supply?: string | null
  sac_code?: string | null
  total_bcy?: number | string | null
  created_at: string
  updated_at: string
  project?: Pick<Project, 'id' | 'project_code' | 'docket_number'>
  client?: Pick<Client, 'id' | 'company_name' | 'legal_name' | 'client_code'>
}

// ── Notifications ─────────────────────────────────────────────────────────

export interface Notification {
  id: number
  user_id: number
  title: string
  message: string
  is_read: boolean
  action_url?: string | null
  created_at: string
}

// ── Reports ───────────────────────────────────────────────────────────────

export interface ReportResponse {
  type: string
  rows: Record<string, unknown>[]
  total: number
  per_page: number
  current_page: number
  last_page: number
  generated_at: string
}

// ── Global search ─────────────────────────────────────────────────────────

export interface SearchResult {
  type: 'client' | 'project' | 'task' | 'invoice'
  id: number
  title: string
  subtitle: string
  url: string
}

// ── AI ────────────────────────────────────────────────────────────────────

export interface AIResponse {
  response: string;
  tools_used: string[];
  provider: "claude" | "groq";
}

export interface AIProviders {
  claude: boolean;
  groq: boolean;
  mcp_enabled: boolean;
  mcp_url: string;
  branding?: { name: string; tagline: string; icon_url?: string | null };
  personal?: { enabled: boolean; provider: "claude" | "groq" | null; model: string | null };
}

export interface ClaudeConnection {
  client_id: string;
  name: string;
  connected_at: string | null;
  last_used_at: string | null;
}

// ── Dashboard ─────────────────────────────────────────────────────────────

export interface DashboardMetrics {
  metrics: Record<string, any>
  charts: {
    revenue_trend?: Array<{ month: string; revenue: number }>
    matter_types?: Array<{ type: string; count: number }>
    [key: string]: unknown
  }
}
