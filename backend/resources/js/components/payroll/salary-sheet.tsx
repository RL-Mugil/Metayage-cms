import { useRef } from "react";
import { AlertCircle } from "lucide-react";

export type EditField = "base" | "hra";

export interface SheetColumn { key: string; label: string; kind: "text" | "edit" | "calc"; field?: EditField; align?: "right" }

export interface DisplayRow {
  id: number; code: string; name: string; designation: string | null;
  baseText: string; hraText: string;              // what the cells show (what was typed, else the stored amount)
  baseEdited: boolean; hraEdited: boolean;
  pending: { new_base_pay: number; new_hra: number | null; effective_period: string } | null;
  calc: Record<string, number>;                   // calculated columns by key
}

const inr = (n: number) => `₹${Number(n).toLocaleString("en-IN", { maximumFractionDigits: 0 })}`;

/**
 * The Excel-like grid: sticky header and first columns, Base Pay and HRA typed straight into the cells.
 * Enter / Arrow Up / Arrow Down move between rows, Tab moves across, Esc puts the stored value back, and a block
 * copied from Excel pastes into the cells from the one you are in (right and down).
 */
export function SalarySheet({ columns, rows, errors, onEdit, onPaste }: {
  columns: SheetColumn[];
  rows: DisplayRow[];
  errors: Record<number, string>;
  onEdit: (rowId: number, field: EditField, value: string | null) => void;
  onPaste: (startRow: number, startField: EditField, matrix: string[][]) => void;
}) {
  const grid = useRef<HTMLDivElement>(null);
  const editable = columns.filter((c) => c.kind === "edit");

  const focusCell = (r: number, field: EditField) => {
    const el = grid.current?.querySelector<HTMLInputElement>(`[data-cell="${r}-${field}"]`);
    if (el) { el.focus(); el.select(); }
  };

  const onKey = (e: React.KeyboardEvent<HTMLInputElement>, r: number, field: EditField, row: DisplayRow) => {
    if (e.key === "Enter" || e.key === "ArrowDown") { e.preventDefault(); focusCell(Math.min(rows.length - 1, r + (e.shiftKey && e.key === "Enter" ? -1 : 1)), field); }
    else if (e.key === "ArrowUp") { e.preventDefault(); focusCell(Math.max(0, r - 1), field); }
    else if (e.key === "Escape") { onEdit(row.id, field, null); (e.target as HTMLInputElement).select(); }
  };

  const onPasteCell = (e: React.ClipboardEvent<HTMLInputElement>, r: number, field: EditField) => {
    const text = e.clipboardData.getData("text");
    if (!/[\t\n]/.test(text.replace(/\n$/, ""))) return;      // a single value pastes normally
    e.preventDefault();
    const matrix = text.replace(/\r/g, "").replace(/\n+$/, "").split("\n").map((line) => line.split("\t"));
    onPaste(r, field, matrix);
  };

  return (
    <div ref={grid} className="max-h-[calc(100vh-17rem)] min-h-[320px] overflow-auto rounded-xl border border-border bg-card">
      <table className="w-max min-w-full border-separate border-spacing-0 text-xs">
        <thead className="table-sticky-head sticky top-0 z-20 bg-muted">
          <tr>
            {columns.map((c, i) => (
              <th key={c.key} scope="col"
                className={`whitespace-nowrap border-b border-border bg-muted px-3 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-muted-foreground ${c.align === "right" || c.kind !== "text" ? "text-right" : "text-left"} ${i === 0 ? "sticky left-0 z-30 min-w-[92px]" : ""} ${i === 1 ? "sticky left-[92px] z-30 min-w-[200px] border-r" : ""}`}>
                {c.label}{c.kind === "edit" && <span className="ml-1 text-gold" title="Editable">✎</span>}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((row, r) => (
            <tr key={row.id} className="group hover:bg-muted/30">
              {columns.map((c, i) => {
                const sticky = i === 0 ? "sticky left-0 z-10 bg-card group-hover:bg-muted/60" : i === 1 ? "sticky left-[92px] z-10 border-r bg-card group-hover:bg-muted/60" : "";
                if (c.key === "code") return <td key={c.key} className={`border-b border-border/60 px-3 py-1.5 font-mono text-[11px] text-gold ${sticky}`}>{row.code}</td>;
                if (c.key === "name") return (
                  <td key={c.key} className={`border-b border-border/60 px-3 py-1.5 ${sticky}`}>
                    <div className="truncate font-medium">{row.name}</div>
                    {errors[row.id] ? <div className="flex items-start gap-1 text-[10px] text-destructive"><AlertCircle className="mt-px h-3 w-3 shrink-0" />{errors[row.id]}</div>
                      : row.designation && <div className="truncate text-[10px] text-muted-foreground">{row.designation}</div>}
                  </td>
                );
                if (c.kind === "edit" && c.field) {
                  const field = c.field;
                  const text = field === "base" ? row.baseText : row.hraText;
                  const edited = field === "base" ? row.baseEdited : row.hraEdited;
                  const pend = row.pending && (field === "base" ? row.pending.new_base_pay : row.pending.new_hra);
                  return (
                    <td key={c.key} className={`border-b border-border/60 p-0 ${edited ? "bg-amber-500/15" : ""}`}>
                      <input data-cell={`${r}-${field}`} inputMode="decimal" aria-label={`${c.label} for ${row.name}`}
                        value={text}
                        onChange={(e) => onEdit(row.id, field, e.target.value.replace(/[^\d.]/g, ""))}
                        onFocus={(e) => e.currentTarget.select()}
                        onKeyDown={(e) => onKey(e, r, field, row)} onPaste={(e) => onPasteCell(e, r, field)}
                        className="h-9 w-full min-w-[110px] bg-transparent px-3 text-right tabular-nums outline-none focus:bg-background focus:ring-2 focus:ring-inset focus:ring-gold/60" />
                      {pend ? <div className="-mt-1 px-3 pb-1 text-right text-[10px] text-amber-600" title={`Waiting for approval, from ${row.pending?.effective_period}`}>Pending → {inr(pend)}</div> : null}
                    </td>
                  );
                }
                return <td key={c.key} className="whitespace-nowrap border-b border-border/60 bg-muted/20 px-3 py-1.5 text-right tabular-nums text-muted-foreground">{inr(row.calc[c.key] ?? 0)}</td>;
              })}
            </tr>
          ))}
          {rows.length === 0 && <tr><td colSpan={columns.length} className="px-4 py-12 text-center text-sm text-muted-foreground">No employees match.</td></tr>}
        </tbody>
      </table>
      <span className="sr-only">{editable.length} editable columns</span>
    </div>
  );
}
