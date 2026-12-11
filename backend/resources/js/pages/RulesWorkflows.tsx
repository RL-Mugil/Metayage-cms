import { Head, usePage } from "@inertiajs/react"
import AppLayout from "@/layouts/AppLayout"
import { PageHeader } from "@/components/page-header"
import { RulesWorkflowsPanel } from "@/components/rules/rules-workflows-panel"
import type { CodeItem } from "@/lib/service-codes"

/** Left-menu page: the portal's deadline, workflow and renewal rules, with a note on each. Staff read; super admin and partner edit. */
export default function RulesWorkflows() {
  const { props } = usePage() as unknown as { props: { auth?: { user?: { id?: number; role?: string } }; systemSettings?: { dropdown_service_codes?: CodeItem[]; dropdown_country_codes?: CodeItem[] } } }
  const user = props.auth?.user
  const canEdit = ["super_admin", "partner"].includes(user?.role ?? "")
  return (
    <AppLayout>
      <Head title="Rules & Workflow — MyIPStrategy" />
      <PageHeader eyebrow="Firm" title="Rules & Workflow" description="How deadlines, case stages and renewals work, one topic at a time." />
      <div className="px-4 py-5 sm:px-6 lg:px-8">
        <RulesWorkflowsPanel userId={user?.id ?? null} countries={props.systemSettings?.dropdown_country_codes ?? []} services={props.systemSettings?.dropdown_service_codes ?? []} canEdit={canEdit} />
      </div>
    </AppLayout>
  )
}
