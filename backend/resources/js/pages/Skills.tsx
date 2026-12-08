import { Head, usePage } from "@inertiajs/react";
import { useCallback, useEffect, useMemo, useState } from "react";
import { BadgeCheck, Loader2, Upload } from "lucide-react";
import { toast } from "sonner";
import AppLayout from "@/layouts/AppLayout";
import { PageHeader } from "@/components/page-header";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { api } from "@/lib/api-client";
import type { MySkillsData, SkillDef, SkillPeopleData, SkillPerson } from "@/lib/api-client";

const CATEGORY: Record<string, string> = { domain: "Technology areas", office: "Patent offices", service: "Kinds of work", language: "Languages" };
const LEVELS = [["0", "None"], ["1", "Aware"], ["2", "Working"], ["3", "Strong"], ["4", "Expert"]] as const;
const MANAGER_ROLES = ["super_admin", "partner", "director", "manager", "hr"];

function LevelPicker({ value, onChange }: { value: number; onChange: (v: number) => void }) {
  return (
    <div className="flex rounded-md border border-border p-0.5 text-xs">
      {LEVELS.map(([v, l]) => (
        <button key={v} onClick={() => onChange(Number(v))}
          className={`rounded px-2 py-1 ${value === Number(v) ? "bg-gold font-medium text-black" : "text-muted-foreground hover:text-foreground"}`}>{l}</button>
      ))}
    </div>
  );
}

/** What each person is good at. Your own entry, a manager's verified entry, and what your past matters suggest. */
export default function Skills() {
  const { props } = usePage() as unknown as { props: { auth?: { user?: { role?: string } } } };
  const isManager = MANAGER_ROLES.includes(props.auth?.user?.role ?? "");
  const [catalog, setCatalog] = useState<Record<string, SkillDef[]>>({});
  const [mine, setMine] = useState<MySkillsData | null>(null);
  const [people, setPeople] = useState<SkillPeopleData | null>(null);
  const [openPerson, setOpenPerson] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      const [c, m] = await Promise.all([api.getSkillCatalog(), api.getMySkills()]);
      setCatalog(c.skills); setMine(m);
      if (isManager) setPeople(await api.getSkillPeople());
    } catch (e) { toast.error((e as Error).message || "Could not load skills."); }
  }, [isManager]);
  useEffect(() => { load(); }, [load]);

  const myLevel = useMemo(() => Object.fromEntries((mine?.skills ?? []).map((s) => [s.skill_id, s])), [mine]);

  const setMyLevel = async (skillId: number, level: number) => {
    try { setMine(await api.saveMySkills([{ skill_id: skillId, level }])); }
    catch (e) { toast.error((e as Error).message); }
  };
  const setLevelFor = async (p: SkillPerson, skillId: number, level: number) => {
    try { setPeople(await api.setPersonSkills(p.type, p.id, [{ skill_id: skillId, level }])); }
    catch (e) { toast.error((e as Error).message); }
  };
  const importFile = async (file: File | undefined) => {
    if (!file) return;
    try {
      const r = await api.importSkills(file);
      toast.success(`Imported ${r.imported} skill level(s)`);
      if (r.errors.length) toast.error(r.errors.slice(0, 3).join("\n"));
      load();
    } catch (e) { toast.error((e as Error).message); }
  };

  return (
    <AppLayout>
      <Head title="Skills" />
      <PageHeader eyebrow="People" title="Skills"
        description="Used to match work to the right person when someone is overloaded. Only skills and levels are kept here, nothing from HR or pay records." />
      <div className="space-y-6 px-8 py-6">
        {!mine ? <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" /> : (
          <>
            <Card className="border-border">
              <CardHeader><CardTitle className="font-display">My skills</CardTitle>
                <p className="text-xs text-muted-foreground">Set your own level. A manager can verify it. Suggested levels (marked "from your matters") come from the cases you have handled.</p></CardHeader>
              <CardContent className="space-y-5">
                {Object.entries(CATEGORY).map(([cat, label]) => (
                  <div key={cat}>
                    <div className="mb-2 text-xs uppercase tracking-wider text-muted-foreground">{label}</div>
                    <div className="divide-y divide-border">
                      {(catalog[cat] ?? []).map((s) => {
                        const row = myLevel[s.id];
                        return (
                          <div key={s.id} className="flex flex-wrap items-center justify-between gap-3 py-2">
                            <span className="text-sm">{s.name}
                              {row?.source === "derived" && <span className="ml-2 text-[11px] text-muted-foreground">from your matters</span>}
                              {row?.verified && <BadgeCheck className="ml-2 inline h-3.5 w-3.5 text-emerald-600" aria-label="Verified by a manager" />}
                            </span>
                            <LevelPicker value={row?.level ?? 0} onChange={(v) => setMyLevel(s.id, v)} />
                          </div>
                        );
                      })}
                    </div>
                  </div>
                ))}
              </CardContent>
            </Card>

            {isManager && people && (
              <Card className="border-border">
                <CardHeader className="flex-row items-start justify-between gap-4">
                  <div><CardTitle className="font-display">Team skills</CardTitle>
                    <p className="text-xs text-muted-foreground">Open a person to set or verify their levels. A level you set counts as verified.</p></div>
                  <label className="cursor-pointer">
                    <input type="file" accept=".csv,text/csv" className="hidden" onChange={(e) => { importFile(e.target.files?.[0]); e.target.value = ""; }} />
                    <span className="inline-flex h-9 items-center gap-1.5 rounded-md border border-border px-3 text-sm hover:bg-muted"><Upload className="h-4 w-4" />Import CSV</span>
                  </label>
                </CardHeader>
                <CardContent className="space-y-1">
                  <p className="pb-2 text-[11px] text-muted-foreground">CSV columns: <span className="font-mono">email, skill, level</span>. Skill is a code such as <span className="font-mono">software</span> or <span className="font-mono">office:IN</span>; level 0 to 4.</p>
                  {[...people.people, ...people.consultants].map((p) => {
                    const key = `${p.type}-${p.id}`;
                    return (
                      <div key={key} className="rounded-md border border-border">
                        <button className="flex w-full items-center justify-between px-3 py-2 text-left text-sm" onClick={() => setOpenPerson(openPerson === key ? null : key)}>
                          <span>{p.name} <span className="text-xs text-muted-foreground">{p.role}</span></span>
                          <span className="text-xs text-muted-foreground">{p.skills.length} skill(s)</span>
                        </button>
                        {openPerson === key && (
                          <div className="space-y-4 border-t border-border p-3">
                            {Object.entries(CATEGORY).map(([cat, label]) => (
                              <div key={cat}>
                                <div className="mb-1 text-[11px] uppercase tracking-wider text-muted-foreground">{label}</div>
                                {(catalog[cat] ?? []).map((s) => {
                                  const row = p.skills.find((x) => x.skill_id === s.id);
                                  return (
                                    <div key={s.id} className="flex flex-wrap items-center justify-between gap-3 py-1">
                                      <span className="text-sm">{s.name}{row && <span className="ml-2 text-[11px] text-muted-foreground">{row.source}{row.verified ? ", verified" : ""}</span>}</span>
                                      <LevelPicker value={row?.level ?? 0} onChange={(v) => setLevelFor(p, s.id, v)} />
                                    </div>
                                  );
                                })}
                              </div>
                            ))}
                          </div>
                        )}
                      </div>
                    );
                  })}
                </CardContent>
              </Card>
            )}
          </>
        )}
      </div>
    </AppLayout>
  );
}
