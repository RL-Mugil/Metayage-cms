import { useState } from "react"
import { toast } from "sonner"
import { CheckCircle2, FileText, Loader2, MessageSquare } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { DocumentPicker, type PickedDocument } from "@/components/document-picker"
import { AskDialog, type Ask } from "@/components/client/client-hub"
import { ServiceLine } from "@/components/service-line"
import { api, type ServiceInfo } from "@/lib/api-client"
import { statusColor } from "@/lib/utils"
import { fmtDate } from "@/lib/date-utils"

/** A task as the API gives it to a client: no assignee, reviewer, hours or internal notes. */
export interface ClientTask {
  id: number
  title: string
  status: string
  priority?: string | null
  due_date: string | null
  owner: "client" | "firm"
  project_id: number | null
  project: { id: number; docket_number: string | null; project_name: string | null } | null
  service?: ServiceInfo | null
  /** For a firm task that is "upload <document>": the document we will add, which the client can ask for. */
  document_label?: string | null
  description?: string | null
  documents?: { id: number; file_name: string }[]
}

export const taskIsOpen = (t: ClientTask) => t.status !== "Completed"

/** Who the task is with, in the client's words. */
export function TaskOwnerBadge({ task }: { task: ClientTask }) {
  return task.owner === "client"
    ? <span className="rounded-full bg-amber-500/15 px-2 py-0.5 text-[10px] font-semibold text-amber-600">On you</span>
    : <span className="rounded-full bg-blue-500/10 px-2 py-0.5 text-[10px] font-semibold text-blue-600">With us</span>
}

/**
 * What a client can do with a task. Their own tasks (owner = client) get action buttons: attach what is
 * asked and submit, or mark done. A task that is ours is read-only: they can only ask us for an update,
 * ask us to set a date, or (for an "upload <document>" task) ask us for that document.
 */
export function ClientTaskPanel({ task, onClose, onChanged }: { task: ClientTask; onClose: () => void; onChanged?: (t: ClientTask) => void }) {
  const [docs, setDocs] = useState<PickedDocument[]>([])
  const [note, setNote] = useState("")
  const [busy, setBusy] = useState<"upload" | "done" | null>(null)
  const [asking, setAsking] = useState<Ask | null>(null)
  const label = task.service?.label ?? task.project?.docket_number ?? "this matter"
  const docket = task.project?.docket_number ?? ""
  const mine = task.owner === "client"
  const open = taskIsOpen(task)

  const act = async (action: "upload" | "done") => {
    setBusy(action)
    try {
      const updated = await api.clientTaskAction(task.id, { action, document_ids: docs.map((d) => d.id), note: note.trim() || undefined })
      toast.success(action === "upload" ? "Sent to us. We will review it." : "Marked done. We will check it.")
      onChanged?.(updated)
      onClose()
    } catch (e) { toast.error((e as Error).message) } finally { setBusy(null) }
  }

  return (
    <>
      <Dialog open onOpenChange={(o) => !o && !asking && onClose()}>
        <DialogContent className="max-w-lg">
          <DialogHeader><DialogTitle className="flex flex-wrap items-center gap-2 text-base">{task.title}<TaskOwnerBadge task={task} /></DialogTitle></DialogHeader>
          <div className="space-y-3 text-sm">
            <div className="rounded-md border border-border bg-muted/30 p-3">
              <ServiceLine docket={docket} service={task.service} showWhy />
              {task.project?.project_name && <p className="mt-1 text-xs text-muted-foreground">{task.project.project_name}</p>}
              <div className="mt-2 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                <Badge variant={statusColor(task.status)}>{task.status}</Badge>
                <span>{task.due_date ? `Due ${fmtDate(task.due_date)}` : "No due date"}</span>
              </div>
            </div>

            {mine ? (
              <>
                {task.description && <p className="text-sm text-foreground/80">{task.description}</p>}
                {!!task.documents?.length && <p className="text-xs text-muted-foreground"><FileText className="mr-1 inline h-3 w-3" />{task.documents.map((d) => d.file_name).join(", ")}</p>}
                {open ? (
                  <>
                    <p className="text-xs font-medium">This one needs you.</p>
                    <DocumentPicker projectId={task.project_id} selected={docs} onChange={setDocs} />
                    <textarea value={note} onChange={(e) => setNote(e.target.value)} rows={2} placeholder="Add a note for us (optional)"
                      className="w-full rounded-md border border-border bg-background p-2 text-sm focus:outline-none focus:ring-1 focus:ring-gold" />
                    <div className="flex flex-wrap justify-end gap-2">
                      <Button variant="outline" disabled={busy !== null} onClick={() => act("done")}>{busy === "done" && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Mark done</Button>
                      <Button className="bg-gold text-black hover:bg-gold/90" disabled={busy !== null || docs.length === 0} onClick={() => act("upload")}>{busy === "upload" && <Loader2 className="mr-1 h-4 w-4 animate-spin" />}Submit documents</Button>
                    </div>
                  </>
                ) : <p className="flex items-center gap-1 text-xs text-emerald-600"><CheckCircle2 className="h-3.5 w-3.5" />Completed</p>}
              </>
            ) : (
              <>
                <p className="text-xs text-muted-foreground">{task.document_label
                  ? `We will add the ${task.document_label} to your documents as soon as it is available.`
                  : "We are handling this. You do not need to do anything. You can ask us for an update or a date."}</p>
                <div className="flex flex-wrap gap-2">
                  <Button variant="outline" size="sm" onClick={() => setAsking({ kind: "update", ref: task.title, projectId: task.project_id, heading: `Ask for an update: ${label}`, preset: `Could you share an update on "${task.title}" (${docket})?` })}><MessageSquare className="mr-1 h-3.5 w-3.5" />Ask for update</Button>
                  <Button variant="outline" size="sm" onClick={() => setAsking({ kind: "deadline_request", ref: task.title, projectId: task.project_id, heading: `Request a date: ${label}`, preset: `Could we agree a date for "${task.title}" (${docket})? I would like it by: ` })}>Request a date</Button>
                  {task.document_label && <Button size="sm" className="bg-gold text-black hover:bg-gold/90" onClick={() => setAsking({ kind: "document", ref: task.document_label ?? task.title, projectId: task.project_id, heading: `Request the ${task.document_label}`, preset: `Please share the ${task.document_label} for ${label} (${docket}).` })}>Request the {task.document_label}</Button>}
                </div>
              </>
            )}
          </div>
        </DialogContent>
      </Dialog>
      {asking && <AskDialog ask={asking} onClose={() => setAsking(null)} />}
    </>
  )
}
