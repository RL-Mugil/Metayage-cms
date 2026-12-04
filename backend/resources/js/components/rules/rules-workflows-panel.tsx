import { useState } from "react"
import { cn } from "@/lib/utils"
import type { CodeItem } from "@/lib/service-codes"
import { DeadlineRulesPanel } from "./deadline-rules-panel"
import { HolidaysPanel } from "./holidays-panel"
import { RenewalCalendarsPanel } from "./renewal-calendars-panel"
import { WorkflowTemplatesPanel } from "./workflow-templates-panel"

type Section = "rules" | "workflows" | "calendars" | "holidays"

const SECTIONS: { id: Section; label: string }[] = [
  { id: "rules", label: "Deadline rules" },
  { id: "workflows", label: "Workflows" },
  { id: "calendars", label: "Renewal calendars" },
  { id: "holidays", label: "Holidays" },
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
      {section === "rules" && <DeadlineRulesPanel {...props} />}
      {section === "workflows" && <WorkflowTemplatesPanel {...props} />}
      {section === "calendars" && <RenewalCalendarsPanel userId={props.userId} countries={props.countries} />}
      {section === "holidays" && <HolidaysPanel countries={props.countries} />}
    </div>
  )
}
