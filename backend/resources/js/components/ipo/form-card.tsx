import { FileText } from "lucide-react"

/** One IPO form on the case's Forms tab: name, short description, an optional status line and the actions. */
export function FormCard({ name, description, status, children }: {
  name: string
  description: string
  status?: React.ReactNode
  children: React.ReactNode
}) {
  return (
    <section className="flex flex-col gap-3 rounded-md border border-border p-4 sm:flex-row sm:items-center">
      <FileText className="hidden h-5 w-5 shrink-0 text-gold sm:block" />
      <div className="min-w-0 flex-1">
        <h3 className="font-display text-sm font-semibold">{name}</h3>
        <p className="text-xs text-muted-foreground">{description}</p>
        {status && <div className="mt-1 text-xs">{status}</div>}
      </div>
      <div className="flex shrink-0 flex-wrap items-center gap-2">{children}</div>
    </section>
  )
}
