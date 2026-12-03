import { useCallback, useEffect, useMemo, useState } from "react";
import { ArrowRight, ChevronLeft, ChevronRight, CircleHelp, RotateCcw, X } from "lucide-react";
import { Button } from "@/components/ui/button";

interface GuidedTourProps {
  pageKey: string;
  userKey: string;
  request: number;
}

interface TourStep {
  id: string;
  target: HTMLElement | null;
  title: string;
  description: string;
}

interface Rect {
  top: number;
  left: number;
  width: number;
  height: number;
}

const PAGE_GUIDES: Record<string, { title: string; description: string }> = {
  "/": { title: "Your dashboard", description: "See the most important work, deadlines, financial signals, and activity for your role." },
  "/clients": { title: "Clients", description: "Manage client records, contacts, portal access, and the matters connected to each client." },
  "/projects": { title: "Cases and projects", description: "Track cases, deadlines, stages, inventors, assignments, and application details." },
  "/financial": { title: "Financial Suite", description: "Review invoices, open quotes, receipts, balances, and client payment activity." },
  "/reports": { title: "Reports", description: "Choose a report, apply the available filters, and download a controlled PDF, Excel, or CSV copy." },
  "/team": { title: "Team Workspace", description: "Review permitted team members, assignments, workload, and role-scoped work." },
  "/notifications": { title: "Notifications", description: "Review payment, deadline, task, message, approval, and system notifications." },
  "/settings": { title: "Settings", description: "Manage your profile, preferences, integrations, and role-permitted configuration." },
  "/hrms/payroll": { title: "Payroll", description: "Prepare payroll, review calculations, approve the run, and publish payslips." },
  "/server-workspace": { title: "Server Workspace", description: "Use the restricted file workspace to manage approved application files with an audit trail." },
};

function readablePath(path: string): string {
  const value = path.replace(/^\//, "").replaceAll("/", " · ");
  return value ? value.replace(/(^| · )(\w)/g, (_, prefix: string, letter: string) => `${prefix}${letter.toUpperCase()}`) : "Dashboard";
}

function visible(element: HTMLElement): boolean {
  const rect = element.getBoundingClientRect();
  const style = window.getComputedStyle(element);
  return rect.width > 0 && rect.height > 0 && style.visibility !== "hidden" && style.display !== "none" && element.getAttribute("aria-hidden") !== "true";
}

function labelFor(element: HTMLElement): string {
  const explicit = element.dataset.tourLabel || element.getAttribute("aria-label") || element.getAttribute("title");
  if (explicit?.trim()) return cleanLabel(explicit);
  const placeholder = element.getAttribute("placeholder");
  if (placeholder?.trim()) return cleanLabel(placeholder);
  const semanticHeading = element.querySelector<HTMLElement>("[class*='uppercase']")?.innerText;
  if (semanticHeading?.trim()) return cleanLabel(semanticHeading);
  const lines = (element.innerText ?? "").split(/\r?\n/).map((line) => cleanLabel(line)).filter(Boolean);
  const text = lines.find((line) => !/^[-+]?\s*[₹$]?\s*[\d,.]+(?:\s|$)/.test(line) && !/^[-+]?\s*[\d,.]+\s+(?:this|last|next)\b/i.test(line)) ?? lines[0] ?? "";
  if (text) return text.length > 90 ? `${text.slice(0, 87)}…` : text;
  return element.tagName === "A" ? "Navigation link" : element.tagName === "INPUT" ? "Input field" : "Button";
}

function cleanLabel(value: string): string {
  return value.replace(/\s+/g, " ").trim().replace(/\s+\(?\d+\)?\s*$/, "");
}

function descriptionFor(pageKey: string, element: HTMLElement, label: string): string {
  const page = PAGE_GUIDES[pageKey]?.title ?? readablePath(pageKey);
  if (isRecordExample(element)) {
    if (pageKey === "/discussions") return "Select a conversation to read its messages and reply to the participants.";
    if (pageKey === "/notifications") return "Open a notification to review the event and its related action.";
    if (pageKey === "/projects") return "Open a case to review its stage, deadline, assignments, and documents.";
    if (pageKey === "/clients") return "Open a client to review the connected contacts, cases, and account information.";
    if (pageKey === "/financial") return "Open an invoice or quote to review its amount, status, and payment details.";
    if (pageKey === "/team") return "Open a permitted team member to review their role, assignments, and workload.";
    if (pageKey === "/documents") return "Open a document to review its preview, versions, and linked case.";
    return `Open a ${page.toLocaleLowerCase()} record to review its details.`;
  }

  if (element.dataset.tourDescription) return element.dataset.tourDescription;
  const lower = label.toLocaleLowerCase();

  if (pageKey === "/notifications") {
    if (lower === "all") return "Show every notification category together so you can review the complete activity feed.";
    if (lower === "unread") return "Show only notifications that still need your attention.";
    if (lower.includes("payment")) return "Filter the feed to money received, invoices, quotes, and other payment-related updates.";
    if (lower.includes("deadline")) return "Filter the feed to approaching or missed legal and operational deadlines.";
    if (lower.includes("task")) return "Filter the feed to assigned work, due dates, and task status changes.";
    if (lower.includes("message")) return "Filter the feed to discussions and messages that need a response.";
    if (lower.includes("approval")) return "Filter the feed to quotes, leave, documents, and other approval requests.";
    if (lower === "system") return "Filter the feed to platform alerts, configuration notices, and service events.";
    if (lower.includes("mark all") && lower.includes("read")) return "Clear the unread state from every notification after you have reviewed the feed.";
    if (lower.includes("dismiss") || lower === "close" || lower === "button") return "Dismiss this individual notification from the feed without changing the underlying invoice, task, or case record.";
    if (element.tagName === "A" || element.tagName === "BUTTON") return "Open this notification to review the event and follow its related record or action.";
  }

  if (lower.includes("search")) return `Search ${page.toLocaleLowerCase()} using a name, code, client, or other visible identifier.`;
  if (lower.includes("filter") || lower.includes("all") || lower.includes("status")) return `Narrow the ${page.toLocaleLowerCase()} view so only the records matching this choice remain visible.`;
  if (lower.includes("add") || lower.includes("new") || lower.includes("create") || lower.includes("invite")) return `Create a new record in ${page.toLocaleLowerCase()} and enter the required details.`;
  if (lower.includes("edit") || lower.includes("update")) return `Open the editable details for this ${page.toLocaleLowerCase()} record and change the permitted fields.`;
  if (lower.includes("save") || lower.includes("submit")) return `Save the information entered on this ${page.toLocaleLowerCase()} form so the change is recorded.`;
  if (lower.includes("delete") || lower.includes("remove") || lower.includes("trash")) return `Remove this ${page.toLocaleLowerCase()} item after confirming that it is no longer needed.`;
  if (lower.includes("download") || lower.includes("export")) return `Create a copy of the visible ${page.toLocaleLowerCase()} information for download or offline review.`;
  if (lower.includes("upload") || lower.includes("import")) return `Bring files or records into ${page.toLocaleLowerCase()} and validate them before saving.`;
  if (lower.includes("refresh") || lower.includes("reload")) return `Reload ${page.toLocaleLowerCase()} so the latest server data is displayed.`;
  if (lower.includes("next")) return "Move to the next page of records.";
  if (lower.includes("previous") || lower.includes("back")) return "Return to the previous page or previous step.";
  if (lower.includes("approve")) return `Approve this ${page.toLocaleLowerCase()} request after checking its supporting details.`;
  if (lower.includes("reject")) return `Reject this ${page.toLocaleLowerCase()} request and provide the reason when prompted.`;
  if (lower.includes("pay") || lower.includes("payment")) return "Open the payment action to review the amount, method, and confirmation details before proceeding.";
  if (lower.includes("view") || lower.includes("open") || lower.includes("details")) return `Open the full details for this ${page.toLocaleLowerCase()} item.`;
  if (element.tagName === "INPUT" || element.tagName === "TEXTAREA" || element.tagName === "SELECT") return `Enter or choose information here to update the ${page.toLocaleLowerCase()} view.`;
  if (element.tagName === "A") return `Open the related ${page.toLocaleLowerCase()} area or record.`;
  return `Review the ${page.toLocaleLowerCase()} information connected to “${label}” and select it when you want to continue.`;
}

function hasRepeatedInteractiveSiblings(element: HTMLElement): boolean {
  const parent = element.parentElement;
  if (!parent) return false;
  const sameTag = Array.from(parent.children).filter((child): child is HTMLElement =>
    child instanceof HTMLElement && child.tagName === element.tagName && visible(child),
  );
  if (sameTag.length < 2) return false;
  const text = element.innerText.trim();
  if (text.length < 24 || text.split(/\r?\n/).filter(Boolean).length < 2) return false;
  const className = element.className;
  if (typeof className !== "string" || !className.trim()) return sameTag.length >= 3;
  return sameTag.filter((child) => child.className === className).length >= 2;
}

function isRecordExample(element: HTMLElement): boolean {
  const href = element.getAttribute("href") ?? "";
  if (element.dataset.tourRecord === "true") return true;
  if (element.tagName === "A" && /^\/(?:projects|clients|invoices|tasks|documents)\//.test(href)) return true;
  return hasRepeatedInteractiveSiblings(element);
}

function recordTitleFor(pageKey: string): string {
  if (pageKey === "/discussions") return "Example conversation";
  if (pageKey === "/notifications") return "Example notification";
  if (pageKey === "/projects") return "Example case";
  if (pageKey === "/clients") return "Example client";
  if (pageKey === "/financial") return "Example financial record";
  if (pageKey === "/team") return "Example team member";
  if (pageKey === "/documents") return "Example document";
  return "Example record";
}

function storageKey(userKey: string, pageKey: string): string {
  return `mypl.guided-tour.v1.${userKey}.${pageKey || "/"}`;
}

export function GuidedTour({ pageKey, userKey, request }: GuidedTourProps) {
  const [open, setOpen] = useState(false);
  const [steps, setSteps] = useState<TourStep[]>([]);
  const [index, setIndex] = useState(0);
  const [rect, setRect] = useState<Rect | null>(null);
  const [manual, setManual] = useState(false);
  const guide = useMemo(() => PAGE_GUIDES[pageKey] ?? { title: readablePath(pageKey), description: "Use the controls on this page to review information and complete your permitted work." }, [pageKey]);

  const collectSteps = useCallback((): TourStep[] => {
    // Keep the tour focused on the current tab. Global shell controls such as
    // search, Help, notifications, and profile are available everywhere and
    // should not be repeated in every page tour.
    const elements = Array.from(document.querySelectorAll<HTMLElement>("main [data-tour], main [data-tour-record], main button, main a, main input, main select, main textarea, main [role='button']"));
    const seen = new Set<HTMLElement>();
    const seenFunctions = new Set<string>();
    const controls = elements.filter((element) => {
      if (seen.has(element) || !visible(element) || element.closest("[data-tour-ignore='true']")) return false;
      seen.add(element);
      const recordExample = isRecordExample(element);
      const label = recordExample ? recordTitleFor(pageKey) : labelFor(element);
      const description = descriptionFor(pageKey, element, label);
      const functionKey = recordExample
        ? `record-example|${pageKey}`
        : `${label.toLocaleLowerCase()}|${description.toLocaleLowerCase()}`;
      if (seenFunctions.has(functionKey)) return false;
      seenFunctions.add(functionKey);
      return true;
    });
    const intro: TourStep = {
      id: "intro",
      target: null,
      title: `${guide.title} tour`,
      description: `${guide.description} This guided tour explains the visible controls and buttons. You can skip it and restart it any time from the Help menu.`,
    };
    return [intro, ...controls.map((element, position) => {
      const label = isRecordExample(element) ? recordTitleFor(pageKey) : labelFor(element);
      return {
        id: element.dataset.tour || `control-${position}`,
        target: element,
        title: label,
        description: descriptionFor(pageKey, element, label),
      };
    })];
  }, [guide]);

  const finish = useCallback(() => {
    if (!manual) {
      try { window.localStorage.setItem(storageKey(userKey, pageKey), "seen"); } catch { /* private browsing may deny storage */ }
    }
    setOpen(false);
    setRect(null);
  }, [manual, pageKey, userKey]);

  const begin = useCallback((isManual: boolean) => {
    setManual(isManual);
    let attempts = 0;
    const collectWhenReady = () => {
      attempts += 1;
      const collected = collectSteps();
      if (collected.length <= 1 && attempts < 6) {
        window.setTimeout(collectWhenReady, 400);
        return;
      }
      if (collected.length === 0) return;
      setSteps(collected);
      setIndex(0);
      setOpen(true);
    };
    window.setTimeout(collectWhenReady, isManual ? 180 : 500);
  }, [collectSteps]);

  useEffect(() => {
    let seen = false;
    try { seen = window.localStorage.getItem(storageKey(userKey, pageKey)) === "seen"; } catch { /* continue without persistence */ }
    if (!seen) begin(false);
  }, [begin, pageKey, userKey]);

  useEffect(() => {
    if (request > 0) begin(true);
  }, [begin, request]);

  useEffect(() => {
    if (!open) return;
    const target = steps[index]?.target;
    if (!target || !document.body.contains(target)) {
      setRect(null);
      return;
    }
    target.scrollIntoView({ behavior: "smooth", block: "center", inline: "nearest" });
    const measure = () => {
      const next = target.getBoundingClientRect();
      setRect({ top: next.top, left: next.left, width: next.width, height: next.height });
    };
    const timer = window.setTimeout(measure, 240);
    window.addEventListener("resize", measure);
    window.addEventListener("scroll", measure, true);
    return () => { window.clearTimeout(timer); window.removeEventListener("resize", measure); window.removeEventListener("scroll", measure, true); };
  }, [index, open, steps]);

  if (!open || !steps[index]) return null;
  const step = steps[index];
  const isIntro = !step.target;
  const isLast = index === steps.length - 1;
  const cardWidth = 320;
  const cardTop = rect && rect.top + rect.height + 18 < window.innerHeight - 220 ? rect.top + rect.height + 18 : rect ? Math.max(16, rect.top - 220) : Math.max(24, window.innerHeight / 2 - 150);
  const cardLeft = rect ? Math.min(Math.max(16, rect.left + rect.width / 2 - cardWidth / 2), window.innerWidth - cardWidth - 16) : Math.max(16, window.innerWidth / 2 - cardWidth / 2);

  return (
    <div className="fixed inset-0 z-[120] pointer-events-none" role="dialog" aria-modal="true" aria-label="Guided page tour">
      {rect && <div className="fixed rounded-xl border-2 border-gold bg-transparent shadow-[0_0_0_9999px_rgba(7,12,24,0.68)]" style={{ top: rect.top - 7, left: rect.left - 7, width: rect.width + 14, height: rect.height + 14 }} />}
      <div className="pointer-events-auto fixed w-[320px] rounded-2xl border border-gold/40 bg-background p-4 text-foreground shadow-2xl" style={{ top: cardTop, left: cardLeft }}>
        <div className="mb-3 flex items-start justify-between gap-3">
          <div className="flex items-center gap-2"><span className="flex h-8 w-8 items-center justify-center rounded-full bg-gold/15 text-gold"><CircleHelp className="h-4 w-4" /></span><div><p className="text-[10px] font-semibold uppercase tracking-widest text-gold">Guided tour</p><p className="text-xs text-muted-foreground">Step {index + 1} of {steps.length}</p></div></div>
          <button className="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground" onClick={finish} aria-label="Close guided tour"><X className="h-4 w-4" /></button>
        </div>
        <h2 className="font-display text-base font-semibold">{step.title}</h2>
        <p className="mt-1 text-sm leading-5 text-muted-foreground">{step.description}</p>
        <div className="mt-4 flex items-center justify-between gap-2">
          <Button variant="ghost" size="sm" onClick={finish}>Skip tour</Button>
          <div className="flex items-center gap-1.5">
            <Button variant="outline" size="icon" className="h-8 w-8" disabled={index === 0} onClick={() => setIndex((value) => Math.max(0, value - 1))} aria-label="Previous step"><ChevronLeft className="h-4 w-4" /></Button>
            <Button size="sm" className="bg-gold text-black hover:bg-gold/90" onClick={() => isLast ? finish() : setIndex((value) => value + 1)}>{isLast ? "Done" : "Next"}{!isLast && <ChevronRight className="ml-1 h-4 w-4" />}</Button>
          </div>
        </div>
        {isIntro && <div className="mt-3 flex items-center gap-1.5 text-[11px] text-muted-foreground"><ArrowRight className="h-3.5 w-3.5 text-gold" />Follow the highlighted controls as you go.</div>}
      </div>
    </div>
  );
}

export function TourRestartIcon() {
  return <RotateCcw className="mr-2 h-4 w-4" aria-hidden="true" />;
}
