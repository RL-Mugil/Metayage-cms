import { useState, type ReactNode } from "react"
import { motion, AnimatePresence } from "framer-motion"
import { Box } from "lucide-react"
import { cn } from "@/lib/utils"

/** Open / closed state for a page's 3D chart. Collapsed by default: the chart (and its WebGL chunk) only loads when asked for. */
export function use3DChart(initial = false): [boolean, () => void] {
  const [open, setOpen] = useState(initial)
  return [open, () => setOpen((v) => !v)]
}

/**
 * Icon-only toggle for a page's 3D chart. Put it in the page's own toolbar row (beside Refresh / Export),
 * never on a line of its own. Pair with `<Collapsible3D open={open}>…chart…</Collapsible3D>` below the toolbar.
 */
export function Chart3DToggle({ open, onToggle, label = "3D chart", className }: { open: boolean; onToggle: () => void; label?: string; className?: string }) {
  return (
    <button type="button" onClick={onToggle} aria-expanded={open} aria-label={`${open ? "Hide" : "Show"} ${label}`} title={`${open ? "Hide" : "Show"} ${label}`}
      className={cn("inline-grid h-9 w-9 shrink-0 place-items-center rounded-md border transition-colors",
        open ? "border-gold bg-gold/15 text-gold shadow-3d" : "border-border bg-background text-muted-foreground hover:border-gold/50 hover:text-foreground", className)}>
      <Box className="h-4 w-4" />
    </button>
  )
}

/** The chart region: mounted only while open, with a short height/opacity animation. */
export function Collapsible3D({ open, children, className }: { open: boolean; children: ReactNode; className?: string }) {
  return (
    <AnimatePresence initial={false}>
      {open && (
        <motion.div key="chart" className={cn("overflow-hidden", className)} initial={{ opacity: 0, height: 0 }} animate={{ opacity: 1, height: "auto" }} exit={{ opacity: 0, height: 0 }} transition={{ duration: 0.2 }}>
          {children}
        </motion.div>
      )}
    </AnimatePresence>
  )
}
