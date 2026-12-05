import { officeLabel } from "@/components/portfolio-charts"
import { cn } from "@/lib/utils"

/** Per-office colour so a patent's country is recognisable at a glance (emoji flags do not render on Windows). */
const TONES: Record<string, string> = {
  IN: "bg-orange-500/15 text-orange-700 dark:text-orange-300",
  US: "bg-blue-500/15 text-blue-700 dark:text-blue-300",
  GB: "bg-indigo-500/15 text-indigo-700 dark:text-indigo-300", UK: "bg-indigo-500/15 text-indigo-700 dark:text-indigo-300",
  EP: "bg-sky-500/15 text-sky-700 dark:text-sky-300", UP: "bg-sky-500/15 text-sky-700 dark:text-sky-300",
  WO: "bg-violet-500/15 text-violet-700 dark:text-violet-300",
  JP: "bg-rose-500/15 text-rose-700 dark:text-rose-300", CN: "bg-red-500/15 text-red-700 dark:text-red-300",
}

/** Office code plus its full name (India, United Kingdom, Unitary Patent ...). */
export function CountryBadge({ office, compact = false, className }: { office: string; compact?: boolean; className?: string }) {
  const code = (office || "IN").toUpperCase()
  return (
    <span title={officeLabel(code)} className={cn("inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[11px] font-medium", TONES[code] ?? "bg-muted text-muted-foreground", className)}>
      <span className="font-mono font-semibold">{code}</span>
      {!compact && <span>{officeLabel(code)}</span>}
    </span>
  )
}
