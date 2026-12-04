import { useQuery } from "@tanstack/react-query"
import { api } from "@/lib/api-client"
import { dynamicStatusColours } from "@/lib/status-colours"

/** Office names the admin keeps in Settings → Codes, filled in once the vocabulary loads; officeLabel() reads it. */
export const dynamicOfficeNames: Record<string, string> = {}

export interface CodeInfo { code: string; label: string }

export interface StatusInfo { name: string; finished: boolean; outcome: boolean; colour: string }

/** Used until the server list arrives (and if it cannot be loaded): the statuses the portal ships with. */
const DEFAULT_STATUSES: StatusInfo[] = [
  { name: "Open", finished: false, outcome: false, colour: "blue" },
  { name: "In Progress", finished: false, outcome: false, colour: "amber" },
  { name: "On Hold", finished: false, outcome: false, colour: "orange" },
  { name: "Completed", finished: true, outcome: false, colour: "green" },
  { name: "Closed", finished: true, outcome: false, colour: "slate" },
  { name: "Granted", finished: true, outcome: true, colour: "green" },
  { name: "Refused", finished: true, outcome: true, colour: "red" },
  { name: "Abandoned", finished: true, outcome: true, colour: "red" },
]

/** The case statuses from the server (GET /api/vocabulary): one list for every screen. */
export function useVocabulary() {
  const q = useQuery<{ statuses: StatusInfo[]; offices?: CodeInfo[]; services?: CodeInfo[] }>({ queryKey: ["vocabulary"], queryFn: () => api.getVocabulary(), staleTime: 5 * 60_000 })
  const all = q.data?.statuses?.length ? q.data.statuses : DEFAULT_STATUSES
  for (const s of all) dynamicStatusColours[s.name] = s.colour
  for (const o of q.data?.offices ?? []) dynamicOfficeNames[o.code] = o.label.replace(/^[A-Z0-9]{2,4}s*[–-]s*/, "")
  return {
    statuses: all.map((s) => s.name),
    /** Offices from Settings → Codes (code and name), empty until loaded. */
    offices: q.data?.offices ?? [],
    services: q.data?.services ?? [],
    /** Statuses that end a case. */
    isFinished: (status?: string | null) => all.some((s) => s.name === status && s.finished),
    /** Legal outcomes (Granted, Refused, Abandoned): these ask for an event date and lock the pipeline. */
    isOutcome: (status?: string | null) => all.some((s) => s.name === status && s.outcome),
  }
}
