/** Rules & Workflows editor (Settings): deadline rules, workflow templates, renewal calendars, holidays. */

export type RuleStatus = "Draft" | "Approved" | "Retired"

export interface DeadlineRule {
  id: number
  rule_code: string
  version: string
  jurisdiction: string
  service_code: string | null
  event_type: string
  title: string
  legal_basis: string | null
  anchor_field: string
  offset_unit: "days" | "months" | "years"
  offset_value: number
  adjust_rule: string
  outer_offset_value: number | null
  outer_offset_unit: "days" | "months" | "years" | null
  risk_level: string
  suppress_builtin: boolean
  effective_from: string
  effective_to: string | null
  notes: string | null
  status: RuleStatus
  created_by: number | null
  approver?: { id: number; name: string } | null
}

export interface DeadlineRuleInput {
  jurisdiction: string
  service_code: string | null
  event_type: string
  title: string
  legal_basis: string
  anchor_field: string
  offset_unit: "days" | "months" | "years"
  offset_value: number
  adjust_rule: string
  outer_offset_value: number | null
  outer_offset_unit: "days" | "months" | "years" | null
  risk_level: string
  suppress_builtin: boolean
  effective_from: string
  effective_to: string | null
  notes: string
}

export interface RulesMeta {
  anchors: Record<string, string>
  adjustments: Record<string, string>
  units: string[]
  risk_levels: string[]
  event_types: Record<string, string>
}

export interface BuiltinRule {
  event_type: string
  event: string
  title: string
  legal_basis: string
  days_after_event: number
  outer_days_after_event: number | null
  note?: string
}

export interface RuleSimulation {
  anchor_date: string
  statutory_due_date: string
  adjusted_due_date: string
  outer_limit_date: string | null
}

export interface OfficeHoliday {
  id: number
  office: string
  holiday_date: string
  name: string
}

export interface TemplateStageInput {
  stage_name: string
  target_duration_days: number | null
  project_status: string | null
  requires_document?: string | null
  advances_on_event_types: string[]
}

export interface LifecycleTemplate {
  id: number
  jurisdiction: string
  service_code: string
  name: string
  version: string
  notes: string | null
  is_active: boolean
  status: "Active" | "Draft" | "Superseded"
  created_by: number | null
  cases: number
  stages: TemplateStageInput[]
}

export interface TemplatesMeta {
  statuses: string[]
  event_types: Record<string, string>
}

export interface TemplateInput {
  jurisdiction: string
  service_code: string
  name: string
  notes: string
  parent_template_id?: number | null
  stages: TemplateStageInput[]
}

export interface RestageRow {
  project_id: number
  docket_number: string | null
  status: string
  from: string | null
  to: string
  old_completed: number
  new_completed: number
}

export interface RenewalCalendarRow {
  id: number
  office: string
  first_year: number
  last_year: number
  early_months: number
  grace_months: number | null
  due_rule: string | null
  stop_at_grant: boolean
  anchor?: "filing" | "grant"
  starts?: "pending" | "grant"
  due_offset?: number
  source: string | null
  source_url?: string | null
  pending_changes: Partial<RenewalCalendarInput> | null
  pending_by: number | null
  status: "Approved" | "Change pending" | "Draft"
}

export interface RenewalCalendarInput {
  first_year: number
  last_year: number
  early_months: number
  grace_months: number | null
  due_rule: string | null
  stop_at_grant: boolean
  anchor?: "filing" | "grant"
  starts?: "pending" | "grant"
  due_offset?: number
  source: string
  source_url?: string | null
}

export interface CalendarPreview {
  office: string
  count: number
  past: number
  rows: { docket: string | null; year: number; current_due: string | null; new_due: string; new_is_past: boolean; will_apply: boolean }[]
}

export interface CalendarSimulationRow {
  year: number
  due_date: string
  window_opens_on: string
  grace_ends_on: string | null
}

export interface StageListInfo {
  stages: { name: string; status: string; project_status: string | null; requires_document: string | null; pending_action: string | null; owner: string | null; requires_mark_image?: boolean; advances_on_event_types: string[] }[]
  cases: number
  on_stage: Record<string, number>
  office: string | null
  service: string | null
  statuses: string[]
  event_types: Record<string, string>
}

export interface StageListRow {
  name: string
  from: string | null
  project_status?: string | null
  requires_document?: string | null
  pending_action?: string | null
  owner?: string | null
  requires_mark_image?: boolean
  advances_on_event_types?: string[]
}

export interface CustomEventType {
  key?: string
  label: string
  offices: string[]
}

export interface ServiceTransition {
  id: number
  jurisdiction: string
  from_service_code: string
  to_service_code: string
  required_event_type: string | null
  required_application_status: string | null
  description: string
  is_active: boolean
}

export interface TransitionInput {
  jurisdiction: string
  from_service_code: string
  to_service_code: string
  required_event_type: string | null
  required_application_status: string | null
  description: string
  is_active?: boolean
}

export interface TransitionsData {
  rules: ServiceTransition[]
  event_types: Record<string, string>
  application_statuses: string[]
}

export interface CustomStatus {
  name: string
  finished: boolean
  colour: string
}

export interface StatusesData {
  statuses: { name: string; finished: boolean; outcome: boolean; colour: string; custom: boolean }[]
  colours: string[]
}
