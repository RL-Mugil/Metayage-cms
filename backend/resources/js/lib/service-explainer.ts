import { usePage } from "@inertiajs/react"

/** What a service code means, in plain words. Mirrors App\Support\ServiceExplainer (shared as the `serviceExplainer` page prop). */
export interface ServiceExplained { code: string; label: string; what: string; why: string | null; office: string | null }
export interface ServiceExplainerData { services: Record<string, { label: string; what: string; why: string | null }>; offices: Record<string, string> }

/** {client}{seq}{office}{service}[counter], e.g. 940M002NZRNF620 or 269M139INPRV. */
const DOCKET = /^([A-Z0-9]{3}[A-Z])(\d{3})([A-Z]{2})([A-Z0-9]{3})/i

export function explainDocket(docket: string | null | undefined, data: ServiceExplainerData | null | undefined): ServiceExplained | null {
  const m = docket ? DOCKET.exec(docket.trim()) : null
  if (!m || !data) return null
  const code = m[4].toUpperCase()
  const entry = data.services[code]
  if (!entry) return null
  return { code, label: entry.label, what: entry.what, why: entry.why, office: data.offices[m[3].toUpperCase()] ?? null }
}

/** `explain(docketOrUin)` for any list that would otherwise show a bare code. */
export function useServiceExplainer() {
  const { props } = usePage() as unknown as { props: { serviceExplainer?: ServiceExplainerData | null } }
  const data = props.serviceExplainer ?? null
  return (docket: string | null | undefined) => explainDocket(docket, data)
}
