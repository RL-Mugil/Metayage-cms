import { useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { AlertCircle, CheckCircle, FileSpreadsheet, Loader2, Upload, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { api, type DocketReconcileItem, type DocketReconcilePreview } from "@/lib/api-client";

const KIND_LABEL: Record<string, string> = {
  application_number: "Application number", patent_number: "Patent number", grant: "Grant", close: "Close case",
  renewal_paid: "Renewals paid", annuity_date: "Renewal date", occurrence: "Event", deadline_add: "New deadline",
  deadline_change: "Deadline date", stage: "Workflow stage",
};

type Result = { applied: { id: number; docket_number: string; label: string }[]; skipped: { id: number; docket_number: string; label: string; reason: string }[] };

/** Update existing cases from one or more DocketTrak exports: preview every change, tick what to apply. */
export function DocketReconcileDialog({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [files, setFiles] = useState<File[]>([]);
  const [preview, setPreview] = useState<DocketReconcilePreview | null>(null);
  const [picked, setPicked] = useState<Set<number>>(new Set());
  const [kindFilter, setKindFilter] = useState<string>("all");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [result, setResult] = useState<Result | null>(null);
  const input = useRef<HTMLInputElement>(null);

  const groups = useMemo(() => {
    const map = new Map<string, DocketReconcileItem[]>();
    (preview?.items ?? []).filter((i) => kindFilter === "all" || i.kind === kindFilter).forEach((i) => {
      map.set(i.docket_number, [...(map.get(i.docket_number) ?? []), i]);
    });
    return [...map.entries()];
  }, [preview, kindFilter]);
  const kinds = useMemo(() => [...new Set((preview?.items ?? []).map((i) => i.kind))], [preview]);

  const addFiles = (list: FileList | null) => {
    if (!list) return;
    setFiles((prev) => [...prev, ...Array.from(list).filter((f) => !prev.some((p) => p.name === f.name && p.size === f.size))]);
  };
  const toggle = (id: number) => setPicked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n; });
  const toggleGroup = (items: DocketReconcileItem[], on: boolean) => setPicked((p) => { const n = new Set(p); items.forEach((i) => on ? n.add(i.id) : n.delete(i.id)); return n; });

  const runPreview = async () => {
    setBusy(true); setError("");
    try {
      const res = await api.docketReconcilePreview(files);
      setPreview(res);
      setPicked(new Set(res.items.filter((i) => i.default).map((i) => i.id)));
    } catch (e) { setError(e instanceof Error ? e.message : "Preview failed"); } finally { setBusy(false); }
  };
  const apply = async () => {
    if (!preview) return;
    setBusy(true); setError("");
    try { setResult(await api.docketReconcileApply(preview.token, [...picked])); }
    catch (e) { setError(e instanceof Error ? e.message : "Apply failed"); } finally { setBusy(false); }
  };

  return createPortal(
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4">
      <div className="bg-background border rounded-xl shadow-xl w-full max-w-5xl max-h-[92vh] flex flex-col">
        <div className="flex items-start justify-between p-5 border-b">
          <div>
            <h2 className="font-display text-lg font-semibold">Update existing cases from DocketTrak</h2>
            <p className="text-xs text-muted-foreground mt-0.5">Upload all the DocketTrak exports together. Cases are matched by docket number and application number; nothing changes until you apply.</p>
          </div>
          <button onClick={onClose} aria-label="Close"><X className="h-5 w-5 text-muted-foreground" /></button>
        </div>

        <div className="p-5 overflow-y-auto space-y-4">
          {error && <div className="flex items-start gap-2 text-sm text-red-400"><AlertCircle className="h-4 w-4 mt-0.5" />{error}</div>}

          {result ? (
            <div className="space-y-3">
              <div className="flex items-center gap-2 text-emerald-500 font-medium"><CheckCircle className="h-5 w-5" />{result.applied.length} change(s) applied, {result.skipped.length} skipped.</div>
              {result.skipped.length > 0 && (
                <div className="text-sm border rounded-lg divide-y">
                  {result.skipped.map((s) => <div key={s.id} className="p-2"><span className="font-mono text-xs">{s.docket_number}</span> {s.label}: <span className="text-muted-foreground">{s.reason}</span></div>)}
                </div>
              )}
              <Button onClick={onDone}>Done</Button>
            </div>
          ) : !preview ? (
            <div className="space-y-3">
              <div className="border-2 border-dashed rounded-xl p-6 text-center cursor-pointer" onClick={() => input.current?.click()}
                onDragOver={(e) => e.preventDefault()} onDrop={(e) => { e.preventDefault(); addFiles(e.dataTransfer.files); }}>
                <FileSpreadsheet className="h-8 w-8 mx-auto text-muted-foreground mb-2" />
                <p className="text-sm font-medium">Drop the DocketTrak exports here, or click to choose</p>
                <p className="text-xs text-muted-foreground">.xlsx, .xls or .csv, any number of files (up to 8). Different exports of the same records are merged.</p>
                <input ref={input} type="file" multiple accept=".xlsx,.xls,.csv" className="hidden" onChange={(e) => { addFiles(e.target.files); e.target.value = ""; }} />
              </div>
              {files.map((f) => (
                <div key={f.name + f.size} className="flex items-center justify-between text-sm border rounded-lg px-3 py-1.5">
                  <span>{f.name}</span>
                  <button onClick={() => setFiles((p) => p.filter((x) => x !== f))} aria-label={`Remove ${f.name}`}><X className="h-4 w-4 text-muted-foreground" /></button>
                </div>
              ))}
              <Button disabled={!files.length || busy} onClick={runPreview}>
                {busy ? <><Loader2 className="h-4 w-4 mr-2 animate-spin" />Reading…</> : <><Upload className="h-4 w-4 mr-2" />Preview changes</>}
              </Button>
            </div>
          ) : (
            <div className="space-y-4">
              <div className="grid grid-cols-2 md:grid-cols-5 gap-2 text-center">
                {[["Records", preview.summary.records], ["Matched", preview.summary.matched], ["Not matched", preview.summary.unmatched], ["Changes", preview.summary.changes], ["Ticked", picked.size]].map(([l, v]) => (
                  <div key={String(l)} className="border rounded-lg p-2"><div className="text-lg font-semibold">{v}</div><div className="text-xs text-muted-foreground">{l}</div></div>
                ))}
              </div>
              {preview.conflicts.length > 0 && (
                <div className="text-xs border border-amber-500/40 rounded-lg p-2 text-amber-500">{preview.conflicts.map((c) => <div key={c}>{c}</div>)}</div>
              )}
              <div className="flex flex-wrap gap-1.5">
                {["all", ...kinds].map((k) => (
                  <button key={k} onClick={() => setKindFilter(k)} className={`text-xs px-2 py-1 rounded-full border ${kindFilter === k ? "bg-primary text-primary-foreground" : ""}`}>{k === "all" ? "All" : KIND_LABEL[k] ?? k}</button>
                ))}
              </div>
              {groups.length === 0 && <p className="text-sm text-muted-foreground">No changes: the portal already agrees with these files.</p>}
              {groups.map(([docket, items]) => {
                const allOn = items.every((i) => picked.has(i.id));
                return (
                  <div key={docket} className="border rounded-lg">
                    <div className="flex items-center justify-between px-3 py-2 bg-muted/40 rounded-t-lg">
                      <span className="font-mono text-sm">{docket}</span>
                      <label className="text-xs flex items-center gap-1.5"><input type="checkbox" checked={allOn} onChange={(e) => toggleGroup(items, e.target.checked)} />select all</label>
                    </div>
                    {items.map((i) => (
                      <label key={i.id} className="flex items-start gap-3 px-3 py-2 border-t text-sm cursor-pointer">
                        <input type="checkbox" className="mt-1" checked={picked.has(i.id)} onChange={() => toggle(i.id)} />
                        <div className="min-w-0">
                          <div className="flex items-center gap-2 flex-wrap"><Badge variant="outline">{KIND_LABEL[i.kind] ?? i.kind}</Badge><span className="font-medium">{i.label}</span></div>
                          <div className="text-xs mt-0.5"><span className="text-muted-foreground">{i.before ?? "none"}</span> → <span className="font-medium">{i.after ?? "no change"}</span></div>
                          <div className="text-xs text-muted-foreground mt-0.5">{i.evidence}</div>
                        </div>
                      </label>
                    ))}
                  </div>
                );
              })}
              {preview.unmatched.length > 0 && (
                <div className="border border-amber-500/40 rounded-lg p-3 text-sm space-y-1">
                  <div className="font-medium">Needs a decision ({preview.unmatched.length}): not changed by this import</div>
                  {preview.unmatched.map((u) => <div key={u.reference + u.country} className="text-xs"><span className="font-mono">{u.reference}</span> {u.country} {u.application_number}: <span className="text-muted-foreground">{u.reason}</span></div>)}
                </div>
              )}
              {preview.unmapped_events.length > 0 && (
                <details className="text-xs text-muted-foreground"><summary>{preview.unmapped_events.length} DocketTrak event(s) are not recognised and were ignored</summary>
                  {preview.unmapped_events.map((u, n) => <div key={n}>{u.docket_number}: {u.event} ({u.date})</div>)}
                </details>
              )}
            </div>
          )}
        </div>

        {preview && !result && (
          <div className="flex justify-between p-4 border-t">
            <Button variant="outline" onClick={() => { setPreview(null); setPicked(new Set()); }}>Back</Button>
            <Button disabled={busy || picked.size === 0} onClick={apply}>{busy ? <><Loader2 className="h-4 w-4 mr-2 animate-spin" />Applying…</> : `Apply ${picked.size} change(s)`}</Button>
          </div>
        )}
      </div>
    </div>,
    document.body,
  );
}
