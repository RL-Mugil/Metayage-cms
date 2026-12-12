import { useRef, useEffect, useState } from "react";
import { Link, usePage, router } from "@inertiajs/react";
import echo from "@/lib/echo";
import { api } from "@/lib/api-client";
import {
  LayoutDashboard, Users, Briefcase, GitBranch, ListChecks,
  BellRing, UserCircle2, FolderLock, MessagesSquare, CheckCircle2,
  Bell, BarChart3, FileBarChart2, Wallet, Sparkles, Building2, Star, Layers,
  CalendarDays, Plug, Settings, IdCard, Scale, LogOut, TableProperties, ShieldCheck, Award, LayoutGrid, Trash2, CreditCard, Banknote, Receipt, Bug, RefreshCw,
} from "lucide-react";
import {
  Sidebar, SidebarContent, SidebarGroup, SidebarGroupContent, SidebarGroupLabel,
  SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem, SidebarFooter,
} from "@/components/ui/sidebar";
import { Button } from "@/components/ui/button";

// Nav for client portal logins: each item needs one access checkbox of the login's designation
// (auth.user.client_access, App\Support\ClientAccess); items without one are open to every client login.
const clientGroups = (perms: string[]) => {
  const has = (p?: string) => !p || perms.includes(p);
  const groups: { label: string; items: { to: string; title: string; icon: any; perm?: string }[] }[] = [
    { label: "Overview", items: [
      { to: "/", title: "Dashboard", icon: LayoutDashboard },
      { to: "/patent-portfolio", title: "Patent Portfolio", icon: Award, perm: "cases" },
      { to: "/patent-lifecycle", title: "Patent Lifecycle", icon: GitBranch, perm: "cases" },
    ] },
    { label: "My Cases", items: [
      { to: "/projects", title: "My Cases", icon: Briefcase, perm: "cases" },
      { to: "/renewals", title: "My Renewals", icon: RefreshCw, perm: "cases" },
      { to: "/tasks", title: "Tasks", icon: ListChecks, perm: "tasks" },
      { to: "/kanban", title: "Kanban Board", icon: LayoutGrid, perm: "tasks" },
      { to: "/calendar", title: "Calendar", icon: CalendarDays, perm: "tasks" },
    ] },
    { label: "Workspace", items: [
      { to: "/team", title: "My Team", icon: Building2 },
      { to: "/documents", title: "Documents", icon: FolderLock, perm: "documents" },
      { to: "/discussions", title: "Discussions", icon: MessagesSquare, perm: "discussions" },
      { to: "/approvals", title: "Approvals", icon: CheckCircle2, perm: "approvals" },
      { to: "/financial", title: "Invoices & Payments", icon: Wallet, perm: "billing" },
      { to: "/pending-payments", title: "Pending Payments", icon: CreditCard, perm: "billing" },
      { to: "/reports", title: "Reports", icon: FileBarChart2, perm: "reports" },
      { to: "/my-integrations", title: "Claude & API", icon: Plug, perm: "claude_api" },
    ] },
    { label: "Account", items: [
      { to: "/portal-users", title: "Portal Users", icon: Users, perm: "manage_users" },
      { to: "/portal-audit", title: "Audit Log", icon: ShieldCheck, perm: "audit_log" },
      { to: "/feedback", title: "Feedback", icon: Star },
      { to: "/notifications", title: "Notifications", icon: Bell },
      { to: "/settings", title: "Settings", icon: Settings },
    ] },
  ];
  return groups.map((g) => ({ ...g, items: g.items.filter((it) => has(it.perm)) })).filter((g) => g.items.length > 0);
};

// Billing-only nav for the client_finance role — no case/kanban/approval
// visibility, matching RestrictClientPages' allowlist for this role.
const financeGroups = [
  {
    label: "Overview",
    items: [{ to: "/", title: "Dashboard", icon: LayoutDashboard }],
  },
  {
    label: "Billing",
    items: [
      { to: "/financial", title: "Invoices & Payments", icon: Wallet },
      { to: "/pending-payments", title: "Pending Payments", icon: CreditCard },
      { to: "/documents", title: "Documents", icon: FolderLock },
    ],
  },
  {
    label: "Account",
    items: [
      { to: "/notifications", title: "Notifications", icon: Bell },
      { to: "/settings", title: "Settings", icon: Settings },
    ],
  },
];

// Minimal nav for the inventor role — a dashboard of their own cases (across
// possibly multiple clients, see User::projectsAsInventor()) and nothing else.
const inventorGroups = [
  {
    label: "Overview",
    items: [{ to: "/", title: "Your Inventions", icon: LayoutDashboard }],
  },
  {
    label: "Account",
    items: [
      { to: "/notifications", title: "Notifications", icon: Bell },
      { to: "/settings", title: "Settings", icon: Settings },
    ],
  },
];

const ROLE_LABEL: Record<string, string> = {
  super_admin: "System Admin", partner: "Director", manager: "Patent Attorney",
  hr: "HR", finance: "Accountant", associate: "Patent Analyst", paralegal: "Paralegal",
  galvanizer: "Galvanizer",
  client: "Client", client_admin: "Client Admin", client_finance: "Finance", inventor: "Inventor",
};

const groups = [
  {
    label: "Overview",
    items: [
      { to: "/", title: "Dashboard", icon: LayoutDashboard },
      { to: "/patent-portfolio", title: "Patent Portfolio", icon: Award },
      { to: "/patent-lifecycle", title: "Patent Lifecycle", icon: GitBranch },
    ],
  },
  {
    label: "Practice",
    items: [
      { to: "/clients", title: "Clients", icon: Users },
      { to: "/projects", title: "Projects", icon: Briefcase },
      { to: "/renewals", title: "Renewals", icon: RefreshCw },
      { to: "/project-tracker", title: "Project Tracker", icon: TableProperties },
      { to: "/tasks", title: "Tasks", icon: ListChecks },
      { to: "/kanban", title: "Kanban Board", icon: Layers },
      { to: "/calendar", title: "Calendar", icon: CalendarDays },
    ],
  },
  {
    label: "Client Engagement",
    items: [
      { to: "/portal", title: "Client Portal", icon: UserCircle2 },
      { to: "/discussions", title: "Discussions", icon: MessagesSquare },
      { to: "/approvals", title: "Approvals", icon: CheckCircle2 },
      { to: "/feedback", title: "Feedback (CSAT)", icon: Star },
      { to: "/reminders", title: "Reminders", icon: BellRing },
      { to: "/notifications", title: "Notifications", icon: Bell },
    ],
  },
  {
    label: "Knowledge",
    items: [
      { to: "/documents", title: "Documents (DMS)", icon: FolderLock },
      { to: "/team", title: "Team Workspace", icon: Building2 },
    ],
  },
  {
    label: "Finance & Insight",
    items: [
      { to: "/financial", title: "Financial Suite", icon: Wallet, finance: true },
      { to: "/pending-payments", title: "Pending Payments", icon: CreditCard, finance: true },
      { to: "/payments-received", title: "Payments Received", icon: Banknote, finance: true },
      { to: "/tds", title: "TDS Tracker", icon: Receipt, finance: true },
      { to: "/costs", title: "Matter Costs", icon: Receipt, finance: true },
      { to: "/analytics/collections-forecast", title: "Collections Forecast", icon: Banknote, finance: true },
      { to: "/profitability", title: "Profitability", icon: BarChart3, finance: true },
      { to: "/analytics", title: "Financial Analytics", icon: BarChart3, finance: true },
      { to: "/reports", title: "Reports", icon: FileBarChart2 },
    ],
  },
  {
    label: "Operations",
    items: [
      { to: "/bulk", title: "Bulk Operations", icon: Layers },
      { to: "/compliance", title: "Compliance", icon: ShieldCheck },
      { to: "/audit-logs", title: "Audit Log", icon: ShieldCheck, roles: ["super_admin", "partner"] },
      { to: "/analytics/turnaround", title: "Office Turnaround", icon: BarChart3, roles: ["super_admin", "partner", "director", "manager"] },
      { to: "/analytics/capacity", title: "Team Capacity", icon: Layers, roles: ["super_admin", "partner", "director", "manager"] },
      { to: "/rules-workflows", title: "Rules & Workflow", icon: ListChecks, roles: ["super_admin", "partner", "director", "manager", "hr", "finance", "associate", "paralegal", "galvanizer"] },
      { to: "/skills", title: "Skills", icon: Star, roles: ["super_admin", "partner", "director", "manager", "hr", "finance", "associate", "paralegal", "galvanizer"] },
      { to: "/analytics/client-health", title: "Client Health", icon: Star, roles: ["super_admin", "partner", "director", "manager"] },
      { to: "/client-tips", title: "Client Messages", icon: Layers, clientTips: true },
      { to: "/error-log", title: "Error Log", icon: Bug, roles: ["super_admin"] },
      { to: "/beta-readiness", title: "Beta Readiness", icon: ShieldCheck, roles: ["super_admin"] },
      { to: "/recycle-bin", title: "Recycle Bin", icon: Trash2, roles: ["super_admin", "partner", "manager"] },
      { to: "/integrations", title: "Integrations", icon: Plug, roles: ["super_admin", "partner", "manager", "hr", "associate", "finance", "galvanizer"] },
      { to: "/staff-users", title: "Staff Users", icon: Users, adminOnly: true },
      { to: "/settings", title: "Settings", icon: Settings },
    ],
  },
  {
    label: "HRMS",
    items: [
      { to: "/hrms",             title: "HR Overview",  icon: IdCard },
      { to: "/hrms/attendance",  title: "Attendance",   icon: CalendarDays },
      { to: "/hrms/leave",       title: "Leave",        icon: ListChecks },
      { to: "/hrms/employees",   title: "Employees",    icon: Users,       roles: ["super_admin","partner","hr","finance","galvanizer"] },
      { to: "/hrms/payroll",     title: "Payroll",      icon: Wallet },
      { to: "/payroll-portal",  title: "Payroll Portal", icon: Wallet,     roles: ["super_admin","partner","finance"] },
      { to: "/hrms/performance", title: "Performance",  icon: BarChart3,   roles: ["super_admin","partner","hr","finance","galvanizer"] },
      { to: "/hrms/recruitment", title: "Recruitment",  icon: Briefcase,   roles: ["super_admin","partner","hr","finance"] },
      { to: "/hrms/offboarding", title: "Offboarding",  icon: Scale,       roles: ["super_admin","partner","hr","finance"] },
    ],
  },
];

export function AppSidebar() {
  const { url, props } = usePage() as any;
  const user = props.auth?.user;
  const contentRef = useRef<HTMLDivElement>(null);

  const isActive = (p: string) =>
    p === "/" ? url === "/" : url === p || url.startsWith(p + "/");

  // Unread chat badge on the Discussions nav item — live via the user channel.
  const [chatUnread, setChatUnread] = useState(0);
  const onDiscussions = url === "/discussions" || url.startsWith("/discussions");
  useEffect(() => {
    if (!user?.id) return;
    if (onDiscussions) { setChatUnread(0); return; }
    let active = true;
    api.getChatUnreadCount().then((r) => { if (active) setChatUnread(r.count ?? 0); }).catch(() => {});
    let channel: ReturnType<typeof echo.private> | null = null;
    try {
      channel = echo.private(`user.${user.id}`);
      channel.listen(".chat.unread", () => setChatUnread((c) => c + 1));
    } catch { /* Reverb unavailable — count still loads via the fetch above */ }
    return () => { active = false; try { channel?.stopListening(".chat.unread"); } catch { /* noop */ } };
  }, [user?.id, onDiscussions]);

  const initials = user
    ? user.name.split(" ").map((n: string) => n[0]).join("").substring(0, 2).toUpperCase()
    : "US";

  const handleLogout = () => {
    router.post("/logout");
  };

  useEffect(() => {
    const saved = sessionStorage.getItem("sidebar-scroll");
    if (saved && contentRef.current) {
      contentRef.current.scrollTop = parseInt(saved, 10);
    }
    const off = router.on("before", () => {
      if (contentRef.current) {
        sessionStorage.setItem("sidebar-scroll", String(contentRef.current.scrollTop));
      }
    });
    return () => off();
  }, []);

  return (
    <Sidebar collapsible="icon">
      <SidebarHeader className="border-b border-sidebar-border">
        <Link href="/" className="sidebar-brand flex items-center gap-2 px-2 py-3">
          <span className="sidebar-brand-mark"><img src="/favicon.png" alt="Metayage" className="h-9 w-9 rounded-md object-cover" /></span>
          <div className="flex flex-col leading-tight group-data-[collapsible=icon]:hidden">
            <span className="sidebar-brand-title">MyIPStrategy</span>
            <span className="sidebar-brand-subtitle">Metayage</span>
          </div>
        </Link>
      </SidebarHeader>
      <SidebarContent ref={contentRef}>
        {(user?.role === "inventor"
          ? inventorGroups
          : ["client", "client_admin", "client_finance"].includes(user?.role)
          ? clientGroups(user?.client_access ?? [])
          : groups
        ).map((g) => {
          return (
            <SidebarGroup key={g.label}>
              <SidebarGroupLabel className="text-sidebar-foreground/50 uppercase tracking-wider text-[10px]">
                {g.label}
              </SidebarGroupLabel>
              <SidebarGroupContent>
                <SidebarMenu>
                  {g.items.filter((it: any) => {
                    if (it.adminOnly && user?.role !== "super_admin") return false;
                    if (it.roles && !it.roles.includes(user?.role)) return false;
                    // Finance pages: only for logins with finance access (all finance, circle, or their CM / SCM cases).
                    if (it.finance && user?.access && !user.access.finance) return false;
                    // Client messages: partners, directors, managers, paralegals and anyone who manages a client.
                    if (it.clientTips && !user?.access?.client_tips) return false;
                    return true;
                  }).map((it) => (
                    <SidebarMenuItem key={it.to}>
                      <SidebarMenuButton asChild isActive={isActive(it.to)} tooltip={it.title} className="sidebar-nav-button">
                        <Link href={it.to} {...(it.to === "/payroll-portal" ? { target: "_blank" } : {})}>
                          <span className="sidebar-nav-icon"><it.icon className="h-4 w-4" /></span>
                          <span className="sidebar-nav-label">{it.title}</span>
                          {it.to === "/discussions" && chatUnread > 0 && (
                            <span className="ml-auto rounded-full bg-gold px-1.5 py-0.5 text-[10px] font-semibold leading-none text-black group-data-[collapsible=icon]:hidden">
                              {chatUnread > 99 ? "99+" : chatUnread}
                            </span>
                          )}
                        </Link>
                      </SidebarMenuButton>
                    </SidebarMenuItem>
                  ))}
                </SidebarMenu>
              </SidebarGroupContent>
            </SidebarGroup>
          );
        })}
      </SidebarContent>
      <SidebarFooter className="border-t border-sidebar-border">
        <div className="sidebar-account flex items-center justify-between gap-2 px-2 py-2 group-data-[collapsible=icon]:hidden">
          <div className="flex items-center gap-2">
            {user?.avatar_url ? (
              <span className="sidebar-account-avatar"><img src={user.avatar_url} alt={user.name} className="h-8 w-8 rounded-full object-cover" /></span>
            ) : (
              <span className="sidebar-account-avatar flex items-center justify-center bg-gold text-gold-foreground text-xs font-semibold">{initials}</span>
            )}
            <div className="flex flex-col leading-tight">
              <span className="sidebar-account-name">{user?.name || "User"}</span>
              <span className="sidebar-account-role">{ROLE_LABEL[user?.role] ?? user?.role ?? ""}</span>
            </div>
          </div>
          <Button variant="ghost" size="icon" className="h-8 w-8 text-sidebar-foreground/60 hover:text-destructive" onClick={handleLogout}>
            <LogOut className="h-4 w-4" />
          </Button>
        </div>
      </SidebarFooter>
    </Sidebar>
  );
}
