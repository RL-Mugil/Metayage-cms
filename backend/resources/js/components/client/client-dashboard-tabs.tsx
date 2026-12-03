import { usePage } from "@inertiajs/react"
import { useState } from "react"
import { AnimatePresence, motion } from "framer-motion"
import { SegmentTabs } from "@/components/modern/segment-tabs"
import { FinanceTab } from "@/components/dashboard/finance-tab"
import { PortfolioTab } from "@/components/dashboard/portfolio-grid"
import { IpAssetsTab } from "@/components/dashboard/ip-assets-tab"

export type ClientDashTab = "overview" | "assets" | "portfolio" | "financial"

export const timeGreeting = () => {
  const hour = new Date().getHours()
  return hour < 12 ? "Good morning" : hour < 17 ? "Good afternoon" : "Good evening"
}

/**
 * Dashboard tabs for a client login, the same screens the firm's dashboard has, scoped to the
 * client's own data by the server and shown by the login's access boxes: Overview always,
 * My IP Assets and IP Portfolio with "cases", Financial with "billing".
 */
export function useClientDashTabs() {
  const { props } = usePage() as any
  const access: string[] = props.auth?.user?.client_access ?? []
  const financeOnly = props.auth?.user?.role === "client_finance"
  // My IP Assets is the hero: first tab and the landing page for any login that may see cases.
  const [tab, setTab] = useState<ClientDashTab>(financeOnly ? "financial" : access.includes("cases") ? "assets" : "overview")
  const options = financeOnly ? [{ value: "financial" as const, label: "Financial" }] : [
    ...(access.includes("cases") ? [{ value: "assets" as const, label: "My IP Assets" }] : []),
    { value: "overview" as const, label: "Overview" },
    ...(access.includes("cases") ? [{ value: "portfolio" as const, label: "IP Portfolio" }] : []),
    ...(access.includes("billing") ? [{ value: "financial" as const, label: "Financial" }] : []),
  ]
  const tabBar = options.length > 1 ? <SegmentTabs value={tab} onChange={setTab} options={options} /> : null
  return { tab, tabBar, canSeeFinancial: access.includes("billing"), canSeePortfolio: access.includes("cases"), showRenewals: access.includes("renewals") }
}

/** The Financial / IP Portfolio screens for the tab, or null on Overview (the caller renders that). */
export function ClientDashTabBody({ tab, showRenewals }: { tab: ClientDashTab; showRenewals: boolean }) {
  if (tab === "overview") return null
  return (
    <AnimatePresence mode="wait">
      <motion.div key={tab} className="h-full" initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, y: -6 }} transition={{ duration: 0.18 }}>
        {tab === "assets" ? <IpAssetsTab /> : tab === "portfolio" ? <PortfolioTab /> : <FinanceTab client showRenewals={showRenewals} />}
      </motion.div>
    </AnimatePresence>
  )
}
