import { useState } from "react"
import { cn } from "@/lib/utils"
import type { CodeItem } from "@/lib/service-codes"
import { DeadlineRulesPanel } from "./deadline-rules-panel"
import { EventTypesPanel } from "./event-types-panel"
import { StatusesPanel } from "./statuses-panel"
import { NextServicesPanel } from "./next-services-panel"
import { HolidaysPanel } from "./holidays-panel"
import { RenewalCalendarsPanel } from "./renewal-calendars-panel"
import { WorkflowTemplatesPanel } from "./workflow-templates-panel"

type Section = "rules" | "workflows" | "calendars" | "holidays" | "events" | "next" | "statuses"

const HELP: Record<Section, { what: string; how: string }> = {
  rules: { what: "Deadlines the portal creates by itself when something happens on a case (for example: 3 months after the grant).", how: "Click “New rule”, fill in the sentence, save. A second admin or partner then approves it." },
  workflows: { what: "The steps (stages) a case goes through for each office and service.", how: "The easiest way: open any case in Projects, click its stage, then “✎ Add or change stages”. Here you can also start a new list for an office and service." },
  calendars: { what: "When yearly renewal fees fall due for each office (first year, how early you may pay, late period).", how: "Pick the office, check the schedule with a sample filing date, save, and have a second person approve it." },
  statuses: { what: "The status of a case (Open, In Progress, Granted …). Add your own, such as “Awaiting client”.", how: "Click “Add a status”, type the name, pick a colour, tick “Ends the case” if it finishes the case, then Save." },
  next: { what: "Which service a case may move on to at each office (for example, after Filing, Examination).", how: "Choose the office, click “Add a next service”, fill in the sentence and save. It applies at once." },
  events: { what: "Your own kinds of event, besides the ones the portal already knows (filing, grant, hearing …).", how: "Click “Add an event”, type its name, optionally limit it to some offices, then Save. It then appears when recording an event, in deadline rules and in stage settings." },
  holidays: { what: "Days an office is closed. Deadline rules can move a due date to the next or previous working day.", how: "Choose the office and add each holiday date." },
}

const SECTIONS: { id: Section; label: string }[] = [
  { id: "rules", label: "Deadline rules" },
  { id: "workflows", label: "Workflows" },
  { id: "calendars", label: "Renewal calendars" },
  { id: "holidays", label: "Holidays" },
  { id: "statuses", label: "Statuses" },
  { id: "next", label: "Next services" },
  { id: "events", label: "Events" },
]

interface Props { userId: number | null; countries: CodeItem[]; services: CodeItem[] }

/** Settings → Rules & Workflows: define, per office and service, the deadlines, the case stages and the renewal fee calendar. */
export function RulesWorkflowsPanel(props: Props) {
  const [section, setSection] = useState<Section>("rules")

  return (
    <div className="space-y-4">
      <div className="flex gap-1 border-b border-border">
        {SECTIONS.map((s) => (
          <button key={s.id} type="button" onClick={() => setSection(s.id)}
            className={cn("-mb-px border-b-2 px-3 py-2 text-sm", section === s.id ? "border-gold font-medium text-foreground" : "border-transparent text-muted-foreground hover:text-foreground")}>
            {s.label}
          </button>
        ))}
      </div>
      <div className="rounded-lg border border-border bg-muted/20 px-3 py-2 text-xs">
        <p><b>What this is:</b> {HELP[section].what}</p>
        <p className="mt-0.5"><b>How to:</b> {HELP[section].how}</p>
        <p className="mt-0.5 text-muted-foreground">Nothing here changes a case until it is saved{["workflows", "next", "events", "statuses"].includes(section) ? "." : " and approved by a second person."} Every change is recorded in the audit log.</p>
      </div>
      {section === "rules" && <DeadlineRulesPanel {...props} />}
      {section === "workflows" && <WorkflowTemplatesPanel {...props} />}
      {section === "calendars" && <RenewalCalendarsPanel userId={props.userId} countries={props.countries} />}
      {section === "statuses" && <StatusesPanel />}
      {section === "next" && <NextServicesPanel countries={props.countries} services={props.services} />}
      {section === "events" && <EventTypesPanel countries={props.countries} />}
      {section === "holidays" && <HolidaysPanel countries={props.countries} />}
    </div>
  )
}
