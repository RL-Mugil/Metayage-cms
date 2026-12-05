import type { ReactNode, SelectHTMLAttributes } from "react"
import { Label } from "@/components/ui/label"
import { cn } from "@/lib/utils"

export function FormField({ label, hint, children, className }: { label: string; hint?: string; children: ReactNode; className?: string }) {
  return (
    <div className={cn("space-y-1", className)}>
      <Label className="text-xs">{label}</Label>
      {children}
      {hint && <p className="text-[11px] text-muted-foreground">{hint}</p>}
    </div>
  )
}

/** Plain select styled like the other inputs; the editor lists are long and native selects scroll well. */
export function NativeSelect({ className, children, ...rest }: SelectHTMLAttributes<HTMLSelectElement>) {
  return (
    <select
      {...rest}
      className={cn("h-9 w-full rounded-md border border-input bg-background px-2 text-sm shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring", className)}
    >
      {children}
    </select>
  )
}

const STATUS_STYLE: Record<string, string> = {
  Approved: "bg-emerald-500/15 text-emerald-600",
  Active: "bg-emerald-500/15 text-emerald-600",
  Draft: "bg-amber-500/15 text-amber-600",
  "Change pending": "bg-amber-500/15 text-amber-600",
  Retired: "bg-muted text-muted-foreground",
  Superseded: "bg-muted text-muted-foreground",
}

export function StatusPill({ status }: { status: string }) {
  return <span className={cn("rounded-full px-2 py-0.5 text-[11px] font-medium", STATUS_STYLE[status] ?? "bg-muted text-muted-foreground")}>{status}</span>
}

export const today = () => new Date().toISOString().slice(0, 10)
