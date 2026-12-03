export const QUICK_PROMPTS = [
  "Plan my day",
  "Payment Collection report for this month as Excel",
  "Which of my deadlines fall in the next 30 days?",
  "Show overdue cases",
  "Summarize my client portfolio",
  "List high priority tasks",
  "Outstanding invoices, oldest first",
  "Team workload summary",
  "Cases by current stage",
  "Compliance items due this month",
];

/** Client logins: questions about their own account. */
export const CLIENT_PROMPTS = [
  "What do I owe right now?",
  "Which deadlines fall in the next 60 days?",
  "Which quotes are waiting for my approval?",
  "List my open cases",
  "Which renewals are coming up this year?",
  "Show my overdue invoices",
];
export const CLIENT_WELCOME = "Hello! Ask me about your cases, deadlines, renewals, approvals and what you owe. I only see your own account, and I can't change anything: approve or pay in the portal pages.";

export const TOOL_LABEL: Record<string, string> = {
  my_cases: "your cases", my_deadlines: "your deadlines", my_billing: "your billing", my_approvals: "your approvals",
  search_clients: "clients", get_client: "client details", search_cases: "cases", get_case: "case details",
  upcoming_deadlines: "deadlines", compliance_items: "compliance", list_tasks: "tasks", case_analytics: "case analytics",
  team_workload: "workload", finance_summary: "finance summary", outstanding_invoices: "outstanding invoices",
  list_reports: "report list", generate_report: "report file", sign_report: "signature", report_history: "saved reports",
  download_saved_report: "saved report", deadline_calendar: "calendar file", pending_payments: "pending payments", collections: "collections",
  client_statement: "client statement", unbilled_and_quoted: "unbilled work", revenue_forecast: "forecast", revenue_breakdown: "revenue breakdown",
  period_comparison: "period comparison", case_timeline: "case timeline", search_documents: "documents", portfolio_summary: "portfolio",
  dashboard_kpis: "KPIs", my_day: "my day", search_tracker: "tracker", staff_directory: "staff directory", case_discussions: "discussions", my_hr: "my HR",
};

export const STAFF_WELCOME = "Hello! Ask me about your clients, cases, deadlines, compliance, tasks, billing or pending payments, or ask for any report as PDF / Excel. I can't change portal records, and I see exactly what you can see.";

