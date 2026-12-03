import { useServiceExplainer } from "@/lib/service-explainer"

/**
 * A docket / UIN with what it is for in plain words ("Renewal (annual fee) · India"), so a client who
 * does not know the codes can tell what a row is. Use `service` when the API already sent it, else the
 * docket is decoded from the shared service map. The code itself stays, small, for reference.
 */
export function ServiceLine({ docket, service, className = "", showWhy = false }: {
  docket?: string | null
  service?: { label: string; what?: string | null; why?: string | null; office?: string | null } | null
  className?: string
  showWhy?: boolean
}) {
  const explain = useServiceExplainer()
  const s = service ?? explain(docket)
  if (!s) return docket ? <span className={`font-mono ${className}`}>{docket}</span> : null
  return (
    <span className={className} title={[s.what, s.why].filter(Boolean).join(" ")}>
      <span className="font-medium text-foreground">{s.label}</span>
      {s.office && <span className="text-muted-foreground"> · {s.office}</span>}
      {docket && <span className="ml-1.5 font-mono text-[10px] text-gold/80">{docket}</span>}
      {showWhy && s.what && <span className="block text-[11px] font-normal text-muted-foreground">{s.what}{s.why ? ` ${s.why}` : ""}</span>}
    </span>
  )
}
