import { useQuery } from "@tanstack/react-query"
import { api } from "@/lib/api-client"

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
  const q = useQuery<{ statuses: StatusInfo[] }>({ queryKey: ["vocabulary"], queryFn: () => api.getVocabulary(), staleTime: 5 * 60_000 })
  const all = q.data?.statuses?.length ? q.data.statuses : DEFAULT_STATUSES
  return {
    statuses: all.map((s) => s.name),
    /** Statuses that end a case. */
    isFinished: (status?: string | null) => all.some((s) => s.name === status && s.finished),
    /** Legal outcomes (Granted, Refused, Abandoned): these ask for an event date and lock the pipeline. */
    isOutcome: (status?: string | null) => all.some((s) => s.name === status && s.outcome),
  }
}
