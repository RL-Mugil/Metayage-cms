import { useState } from "react"
import { ArrowLeft, CalendarClock, CalendarOff, CheckCircle2, ChevronRight, Flag, GitBranch, ListChecks, Repeat, Tag } from "lucide-react"
import type { ComponentType } from "react"
import { Button } from "@/components/ui/button"
import type { CodeItem } from "@/lib/service-codes"
import { DeadlineRulesPanel } from "./deadline-rules-panel"
import { EventTypesPanel } from "./event-types-panel"
import { StatusesPanel } from "./statuses-panel"
import { NextServicesPanel } from "./next-services-panel"
import { HolidaysPanel } from "./holidays-panel"
import { RenewalCalendarsPanel } from "./renewal-calendars-panel"
import { WorkflowTemplatesPanel } from "./workflow-templates-panel"

type Topic = "rules" | "workflows" | "calendars" | "holidays" | "events" | "next" | "statuses"

interface TopicInfo {
  id: Topic
  title: string
  summary: string
  icon: ComponentType<{ className?: string }>
  what: string
  how: string[]
  /** "approval": a second admin or partner must approve before it applies; "instant": applies when saved. */
  gate: "approval" | "instant"
}

const TOPICS: TopicInfo[] = [
  { id: "rules", title: "Deadlines by country", summary: "The deadlines the portal creates when something happens on a case.", icon: CalendarClock, gate: "approval",
    what: "When an event is recorded on a case (a filing, a grant, a hearing notice), the portal adds the deadlines that follow from it, for example 3 months after the grant. Each rule below says what triggers it, how the date is counted and why (the legal basis and a note).",
    how: ["Pick the office and, if you wish, the service.", "Read each rule: the “Note” line under it explains it in plain words.", "To change one, add a new rule (a draft). It does nothing until a second admin or partner approves it."] },
  { id: "workflows", title: "Case workflow stages", summary: "The steps a case goes through for each office and service.", icon: GitBranch, gate: "approval",
    what: "Every case moves through stages (for example Instructions, Drafting, Filing, Examination). This lists the stage list used for each office and service.",
    how: ["Pick the office and service to see its stages.", "To change the list, create a new version (a draft).", "A second admin or partner approves it, and you choose whether existing cases move to it."] },
  { id: "calendars", title: "Renewal years and fees", summary: "When yearly renewal fees fall due for each office.", icon: Repeat, gate: "approval",
    what: "For each office: the first and last renewal year, which date the years are counted from (filing or grant), how early you may pay and the late period.",
    how: ["Pick the office to see its schedule; use the calculator icon to test a filing date.", "Change it and save for approval; a second person approves.", "After approval, “Apply” shows every case that would move and applies it only when you confirm."] },
  { id: "holidays", title: "Office holidays", summary: "Days an office is closed.", icon: CalendarOff, gate: "instant",
    what: "A deadline that falls on a holiday can move to the next or previous working day, if its rule says so.",
    how: ["Choose the office.", "Add each holiday date and name. It applies at once."] },
  { id: "statuses", title: "Case statuses", summary: "Open, In Progress, Granted and your own.", icon: Tag, gate: "instant",
    what: "The status shown on every case. Add your own, such as “Awaiting client”.",
    how: ["Click “Add a status”, type the name, pick a colour.", "Tick “Ends the case” if reaching it finishes the case, then Save. It applies at once."] },
  { id: "next", title: "Next steps after a service", summary: "Which service may follow which, per office.", icon: ChevronRight, gate: "instant",
    what: "After one service is done (for example Filing), which service a case may move on to (for example Examination).",
    how: ["Choose the office.", "Add a next service and save. It applies at once."] },
  { id: "events", title: "Event types", summary: "Your own kinds of event, besides the built-in ones.", icon: Flag, gate: "instant",
    what: "Events such as filing, grant or hearing are built in. Add your own kinds here; they then appear when recording an event and in deadline rules.",
    how: ["Click “Add an event”, name it, optionally limit it to some offices.", "Save. It applies at once."] },
]

interface Props { userId: number | null; countries: CodeItem[]; services: CodeItem[]; canEdit: boolean }

/** Rules & Workflow: a card per topic, then one simple page for the chosen topic. Everyone on staff can read; super admin and partner edit. */
export function RulesWorkflowsPanel({ canEdit, ...props }: Props) {
  const [topic, setTopic] = useState<Topic | null>(() => {
    const t = typeof window === "undefined" ? null : new URLSearchParams(window.location.search).get("topic")
    return TOPICS.some((x) => x.id === t) ? (t as Topic) : null
  })
  const open = (t: Topic | null) => {
    setTopic(t)
    window.history.replaceState(null, "", t ? `/rules-workflows?topic=${t}` : "/rules-workflows")
  }
  const info = TOPICS.find((t) => t.id === topic)

  if (!info) {
    return (
      <div className="space-y-4">
        <p className="max-w-3xl text-sm text-muted-foreground">
          The rules the portal follows. Pick a topic to see what it does and read each rule with a short explanation.
          {canEdit ? " You can change rules; changes that affect deadlines need a second person to approve." : " You can read everything here; only a super admin or partner can change it."}
        </p>
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          {TOPICS.map((t) => (
            <button key={t.id} type="button" onClick={() => open(t.id)}
              className="flex items-start gap-3 rounded-xl border border-border bg-card p-4 text-left transition hover:border-gold/60 hover:bg-muted/30">
              <t.icon className="mt-0.5 h-5 w-5 shrink-0 text-gold" />
              <span><span className="block font-medium">{t.title}</span><span className="mt-0.5 block text-xs text-muted-foreground">{t.summary}</span></span>
            </button>
          ))}
        </div>
      </div>
    )
  }

  return (
    <div className={canEdit ? "space-y-4" : "rules-readonly space-y-4"}>
      <style>{`.rules-readonly button:not([data-keep]):not([title^="Test"]) { display: none !important; } .rules-readonly input, .rules-readonly textarea { pointer-events: none; }`}</style>
      <Button variant="ghost" size="sm" className="-ml-2" data-keep onClick={() => open(null)}><ArrowLeft className="mr-1 h-4 w-4" />All topics</Button>
      <div className="space-y-3 rounded-xl border border-border bg-muted/20 p-4 text-sm">
        <div className="flex items-center gap-2"><info.icon className="h-5 w-5 text-gold" /><h2 className="text-lg font-semibold">{info.title}</h2></div>
        <p>{info.what}</p>
        <ol className="list-inside list-decimal space-y-0.5 text-xs text-muted-foreground">{info.how.map((h) => <li key={h}>{h}</li>)}</ol>
        <div className="flex flex-wrap items-center gap-2 text-[11px]">
          <ListChecks className="h-3.5 w-3.5 text-muted-foreground" />
          {info.gate === "approval"
            ? <><span className="rounded bg-muted px-2 py-0.5">1 · Draft saved</span><ChevronRight className="h-3 w-3" /><span className="rounded bg-muted px-2 py-0.5">2 · A second admin or partner approves</span><ChevronRight className="h-3 w-3" /><span className="flex items-center gap-1 rounded bg-emerald-500/15 px-2 py-0.5 text-emerald-700"><CheckCircle2 className="h-3 w-3" />3 · Live</span></>
            : <><span className="rounded bg-muted px-2 py-0.5">1 · Save</span><ChevronRight className="h-3 w-3" /><span className="flex items-center gap-1 rounded bg-emerald-500/15 px-2 py-0.5 text-emerald-700"><CheckCircle2 className="h-3 w-3" />2 · Live at once</span></>}
          <span className="text-muted-foreground">Every change is recorded in the audit log.</span>
        </div>
      </div>
      {topic === "rules" && <DeadlineRulesPanel {...props} />}
      {topic === "workflows" && <WorkflowTemplatesPanel {...props} />}
      {topic === "calendars" && <RenewalCalendarsPanel userId={props.userId} countries={props.countries} />}
      {topic === "statuses" && <StatusesPanel />}
      {topic === "next" && <NextServicesPanel countries={props.countries} services={props.services} />}
      {topic === "events" && <EventTypesPanel countries={props.countries} />}
      {topic === "holidays" && <HolidaysPanel countries={props.countries} />}
    </div>
  )
}
