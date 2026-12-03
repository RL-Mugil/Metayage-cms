import { Head, usePage } from "@inertiajs/react";
import { useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";
import { Check, Columns3, Download, Loader2, Save, Search, Table2, Undo2, Upload, X } from "lucide-react";
import PayrollPortalLayout from "@/layouts/PayrollPortalLayout";
import { PageHeader } from "@/components/page-header";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { SalarySheet, type DisplayRow, type EditField, type SheetColumn } from "@/components/payroll/salary-sheet";
import { computeSalaryBreakdown } from "@/lib/salary-breakdown";
import { api, type SalarySheet as SheetData } from "@/lib/api-client";

type Edits = Record<number, { base?: string; hra?: string }>;

const COLS_KEY = "ipflow.salarysheet.hidden";
const monthNow = () => new Date().toISOString().slice(0, 7);
const num = (v: string | undefined, fallback: number) => (v === undefined || v === "" ? fallback : Number(v));

export default function SalaryManagement() {
  const { props } = usePage() as any;
  const canApprove = ["super_admin", "partner", "finance"].includes(props.auth?.user?.role ?? "");

  const [month, setMonth] = useState(monthNow());
  const [sheet, setSheet] = useState<SheetData | null>(null);
  const [components, setComponents] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [edits, setEdits] = useState<Edits>({});
  const [errors, setErrors] = useState<Record<number, string>>({});
  const [query, setQuery] = useState("");
  const [saving, setSaving] = useState(false);
  const [hidden, setHidden] = useState<string[]>(() => { try { return JSON.parse(localStorage.getItem(COLS_KEY) || "[]"); } catch { return []; } });
  const [colMenu, setColMenu] = useState(false);
  const [importOpen, setImportOpen] = useState(false);
  const [confirmApprove, setConfirmApprove] = useState(false);

  const load = useCallback((m: string) => {
    setLoading(true); setError("");
    return Promise.all([api.getSalarySheet(m), api.getSalaryComponents()])
      .then(([s, c]) => { setSheet(s); setComponents(c as any[]); })
      .catch((e) => setError((e as Error).message || "Could not load the salary sheet."))
      .finally(() => setLoading(false));
  }, []);
  useEffect(() => { load(month); }, [month, load]);
  useEffect(() => { try { localStorage.setItem(COLS_KEY, JSON.stringify(hidden)); } catch { /* ignore */ } }, [hidden]);

  const allColumns = useMemo<SheetColumn[]>(() => {
    const calc = (sheet?.columns ?? []).map((c) => ({ key: `c:${c.code}`, label: c.name, kind: "calc" as const, align: "right" as const }));
    return [
      { key: "code", label: "Code", kind: "text" }, { key: "name", label: "Employee", kind: "text" },
      { key: "base", label: "Base Pay", kind: "edit", field: "base", align: "right" }, { key: "hra", label: "HRA", kind: "edit", field: "hra", align: "right" },
      ...calc,
      { key: "gross", label: "Gross", kind: "calc", align: "right" }, { key: "ctc", label: "CTC / month", kind: "calc", align: "right" }, { key: "ctcYear", label: "CTC / year", kind: "calc", align: "right" },
    ];
  }, [sheet]);
  const optional = allColumns.filter((c) => c.kind === "calc");
  const columns = allColumns.filter((c) => !hidden.includes(c.key));

  const rows = useMemo<DisplayRow[]>(() => {
    const q = query.trim().toLowerCase();
    return (sheet?.rows ?? []).filter((r) => !q || r.name.toLowerCase().includes(q) || r.code.toLowerCase().includes(q)).map((r) => {
      const e = edits[r.id] ?? {};
      const base = num(e.base, r.base_pay);
      const hra = num(e.hra, r.hra);
      const edited = e.base !== undefined || e.hra !== undefined;
      const b = edited ? computeSalaryBreakdown(components, Number.isFinite(base) ? base : 0, Number.isFinite(hra) ? hra : 0) : null;
      const calc: Record<string, number> = {};
      if (b) {
        [...b.earningRows, ...b.ctcAddonRows].forEach((x) => { if (x.code) calc[`c:${x.code}`] = x.amount; });
        calc.gross = b.earningsTotal; calc.ctc = b.totalCtc; calc.ctcYear = b.totalCtc * 12;
      } else {
        Object.entries(r.amounts).forEach(([k, v]) => { calc[`c:${k}`] = v; });
        calc.gross = r.gross; calc.ctc = r.ctc; calc.ctcYear = r.ctc * 12;
      }
      return { id: r.id, code: r.code, name: r.name, designation: r.designation, baseText: e.base !== undefined ? e.base : String(r.base_pay), hraText: e.hra !== undefined ? e.hra : String(r.hra), baseEdited: e.base !== undefined, hraEdited: e.hra !== undefined, pending: r.pending, calc };
    });
  }, [sheet, edits, query, components]);

  const dirtyCount = Object.keys(edits).length;
  const pendingIds = (sheet?.rows ?? []).filter((r) => r.pending).map((r) => r.pending!.id);

  const setEdit = useCallback((rowId: number, field: EditField, value: string | null) => {
    setEdits((prev) => {
      const orig = sheet?.rows.find((r) => r.id === rowId);
      const next = { ...prev };
      const cur = { ...(next[rowId] ?? {}) };
      const origVal = field === "base" ? orig?.base_pay : orig?.hra;
      if (value === null || (value !== "" && Number(value) === origVal)) delete cur[field];
      else cur[field] = value;
      if (cur.base === undefined && cur.hra === undefined) delete next[rowId]; else next[rowId] = cur;
      return next;
    });
    setErrors((p) => { if (!(rowId in p)) return p; const n = { ...p }; delete n[rowId]; return n; });
  }, [sheet]);

  const paste = useCallback((startRow: number, startField: EditField, matrix: string[][]) => {
    const fields: EditField[] = ["base", "hra"];
    const f0 = fields.indexOf(startField);
    matrix.forEach((cells, i) => {
      const row = rows[startRow + i];
      if (!row) return;
      cells.forEach((raw, j) => {
        const field = fields[f0 + j];
        const clean = raw.replace(/[₹,\s]/g, "");
        if (!field || clean === "" || !/^\d+(\.\d+)?$/.test(clean)) return;
        setEdit(row.id, field, clean);
      });
    });
  }, [rows, setEdit]);

  async function save() {
    const changes = Object.entries(edits).map(([id, e]) => {
      const row = sheet!.rows.find((r) => r.id === Number(id))!;
      return { employee_id: Number(id), new_base_pay: num(e.base, row.base_pay), new_hra: e.hra !== undefined ? num(e.hra, row.hra) : undefined };
    });
    if (!changes.length) return;
    if (changes.some((c) => !(c.new_base_pay > 0))) { toast.error("Base Pay must be above 0 in every edited row."); return; }
    setSaving(true);
    try {
      const res = await api.saveSalaryChanges(month, changes);
      const failed: Record<number, string> = {};
      res.results.forEach((r) => { if (!r.ok) failed[r.employee_id] = r.message || "Not saved."; });
      setErrors(failed);
      setEdits((prev) => { const n: Edits = {}; Object.keys(failed).forEach((id) => { if (prev[Number(id)]) n[Number(id)] = prev[Number(id)]; }); return n; });
      if (res.created) toast.success(`${res.created} change${res.created === 1 ? "" : "s"} sent for approval.`);
      if (res.failed) toast.error(`${res.failed} row${res.failed === 1 ? "" : "s"} not saved. See the red notes.`);
      if (!res.created && !res.failed) toast.message("Nothing changed.");
      await load(month);
    } catch (e) { toast.error((e as Error).message); }
    finally { setSaving(false); }
  }

  async function approveAll() {
    setSaving(true);
    try {
      const res = await api.resolveSalaryRevisions(pendingIds, "Approved");
      toast.success(`${res.resolved} revision${res.resolved === 1 ? "" : "s"} approved.`);
      setConfirmApprove(false);
      await load(month);
    } catch (e) { toast.error((e as Error).message); }
    finally { setSaving(false); }
  }

  return (
    <PayrollPortalLayout>
      <Head title="Payroll Portal — Salary Management" />
      <PageHeader eyebrow="Payroll Portal · Salary Management" title="Salary Management"
        description="Type, paste or import each person's Base Pay and HRA. Changes are sent for approval from the month you choose; the rest of the pay is calculated from the salary template." />

      <div className="space-y-3 px-4 py-4 sm:px-8 sm:py-5">
        {/* One toolbar row: month + search on the left, actions on the right */}
        <div className="flex flex-wrap items-center gap-2">
          <label className="flex items-center gap-2 text-xs text-muted-foreground">Effective from
            <input type="month" value={month} onChange={(e) => { if (!dirtyCount || window.confirm("Discard your unsaved edits and change the month?")) { setEdits({}); setErrors({}); setMonth(e.target.value || monthNow()); } }}
              className="h-9 rounded-lg border border-border bg-background px-2 text-sm text-foreground" />
          </label>
          <div className="relative min-w-[200px] flex-1 sm:max-w-xs">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Search name or code…" aria-label="Search employees"
              className="h-9 w-full rounded-lg border border-border bg-background pl-9 pr-3 text-sm outline-none focus:border-gold/60 focus:ring-2 focus:ring-gold/20" />
          </div>
          <div className="relative">
            <Button variant="outline" className="h-9" onClick={() => setColMenu((v) => !v)} aria-expanded={colMenu}><Columns3 className="mr-1.5 h-4 w-4" />Columns</Button>
            {colMenu && (
              <>
                <div className="fixed inset-0 z-30" onClick={() => setColMenu(false)} />
                <div className="absolute left-0 z-40 mt-1 w-56 rounded-lg border border-border bg-popover p-2 shadow-lg">
                  <p className="px-1 pb-1 text-[10px] uppercase tracking-wider text-muted-foreground">Calculated columns</p>
                  {optional.map((c) => (
                    <label key={c.key} className="flex cursor-pointer items-center gap-2 rounded px-1.5 py-1 text-xs hover:bg-muted">
                      <input type="checkbox" className="accent-[hsl(45_93%_47%)]" checked={!hidden.includes(c.key)} onChange={() => setHidden((h) => h.includes(c.key) ? h.filter((k) => k !== c.key) : [...h, c.key])} />{c.label}
                    </label>
                  ))}
                  <p className="mt-1 px-1 text-[10px] text-muted-foreground">Components come from the salary template in Settings → Payroll.</p>
                </div>
              </>
            )}
          </div>
          <div className="ml-auto flex flex-wrap items-center gap-2">
            {canApprove && pendingIds.length > 0 && (confirmApprove
              ? <><Button className="h-9 bg-green-600 text-white hover:bg-green-700" disabled={saving} onClick={approveAll}><Check className="mr-1.5 h-4 w-4" />Confirm approve {pendingIds.length}</Button>
                  <Button variant="outline" className="h-9" onClick={() => setConfirmApprove(false)}>Cancel</Button></>
              : <Button variant="outline" className="h-9 border-green-300 text-green-700" onClick={() => setConfirmApprove(true)}><Check className="mr-1.5 h-4 w-4" />Approve all pending ({pendingIds.length})</Button>)}
            <Button variant="outline" className="h-9" onClick={() => setImportOpen(true)}><Upload className="mr-1.5 h-4 w-4" />Import</Button>
            <Button variant="outline" className="h-9" onClick={() => api.downloadSalarySheet(month).catch((e) => toast.error((e as Error).message))}><Download className="mr-1.5 h-4 w-4" />Export</Button>
            {dirtyCount > 0 && <Button variant="ghost" className="h-9" onClick={() => { setEdits({}); setErrors({}); }}><Undo2 className="mr-1.5 h-4 w-4" />Discard</Button>}
            <Button className="h-9 bg-gold text-black hover:bg-gold/90" disabled={!dirtyCount || saving} onClick={save}>
              {saving ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <Save className="mr-1.5 h-4 w-4" />}Save changes{dirtyCount ? ` (${dirtyCount})` : ""}
            </Button>
          </div>
        </div>

        {error && <div className="rounded-md border border-red-500/40 bg-red-500/10 px-4 py-2 text-sm text-red-500">{error}</div>}
        {loading && !sheet ? <div className="flex justify-center py-24"><Loader2 className="h-8 w-8 animate-spin text-gold" /></div>
          : sheet && <SalarySheet columns={columns} rows={rows} errors={errors} onEdit={setEdit} onPaste={paste} />}
        <p className="flex items-center gap-1.5 text-[11px] text-muted-foreground">
          <Table2 className="h-3.5 w-3.5" />Enter or ↑ ↓ move between rows, Tab moves across, Esc restores a cell, and a block copied from Excel pastes from the selected cell. Amounts show the pay for {month}.
        </p>
      </div>

      <ImportDialog open={importOpen} month={month} onClose={() => setImportOpen(false)} onDone={() => load(month)} />
    </PayrollPortalLayout>
  );
}

function ImportDialog({ open, month, onClose, onDone }: { open: boolean; month: string; onClose: () => void; onDone: () => void }) {
  const [file, setFile] = useState<File | null>(null);
  const [period, setPeriod] = useState(month);
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState<{ created: number; unchanged: number; errors: { row: number; code: string; message: string }[] } | null>(null);
  const [error, setError] = useState("");
  useEffect(() => { if (open) { setPeriod(month); setFile(null); setResult(null); setError(""); } }, [open, month]);

  async function run() {
    if (!file) return;
    setBusy(true); setError(""); setResult(null);
    try { const r = await api.importSalarySheet(file, period); setResult(r); if (r.created) onDone(); }
    catch (e) { setError((e as Error).message); }
    finally { setBusy(false); }
  }

  return (
    <Dialog open={open} onOpenChange={(o) => !o && !busy && onClose()}>
      <DialogContent className="max-w-lg">
        <DialogHeader>
          <DialogTitle>Import salaries from Excel</DialogTitle>
          <DialogDescription className="text-xs">Use the exported sheet or any file whose first row has <b>Employee Code</b>, <b>Base Pay</b> and optionally <b>HRA</b> (blank HRA keeps the current one). Each row is sent for approval from the month below; rows with problems are listed and skipped.</DialogDescription>
        </DialogHeader>
        <div className="space-y-3 text-xs">
          <label className="block">Effective from<input type="month" value={period} onChange={(e) => setPeriod(e.target.value)} className="mt-1 h-9 w-full rounded-lg border border-border bg-background px-2 text-sm" /></label>
          <label className="block">File (.xlsx or .csv)<input type="file" accept=".xlsx,.xls,.csv" onChange={(e) => { setFile(e.target.files?.[0] ?? null); setResult(null); }} className="mt-1 block w-full text-sm" /></label>
          {error && <p className="text-red-500">{error}</p>}
          {result && (
            <div className="rounded-lg border border-border bg-muted/30 p-3">
              <p className="font-medium">{result.created} sent for approval · {result.unchanged} unchanged · {result.errors.length} with problems</p>
              {result.errors.length > 0 && (
                <ul className="mt-2 max-h-40 space-y-0.5 overflow-auto text-[11px] text-red-500">
                  {result.errors.map((e, i) => <li key={i}>Row {e.row}{e.code ? ` (${e.code})` : ""}: {e.message}</li>)}
                </ul>
              )}
            </div>
          )}
          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={onClose} disabled={busy}><X className="mr-1.5 h-4 w-4" />Close</Button>
            <Button className="bg-gold text-black hover:bg-gold/90" disabled={!file || busy} onClick={run}>{busy ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" /> : <Upload className="mr-1.5 h-4 w-4" />}Import</Button>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}
