/** Mirrors PayrollService::computeComponents()'s math (employee_field / flat
 *  / percentage — earnings sum to Gross, then CTC add-ons resolve against
 *  them) — a client-side preview only, not a write path. Gross is a derived
 *  total now, not an input, so only a CTC Addon row can be "a percentage of
 *  Gross"; an Earning row can't (matches SalaryComponentValidator). */
export function computeSalaryBreakdown(components: any[], basePay: number, hra: number) {
  const active = [...components].filter((c) => c.active).sort((a, b) => a.sequence - b.sequence);
  const amounts: Record<string, number> = {};
  const earningRows: { name: string; code?: string; amount: number; label?: string | null }[] = [];
  const ctcAddonRows: { name: string; code?: string; amount: number; label?: string | null }[] = [];
  let earningsTotal = 0;

  const fieldLabel = (f: string) => f === "hra_monthly" ? "HRA" : "Base Pay";
  const pctLabel = (c: any) => c.calc_type === "percentage" ? `${c.value}% of ${c.percentage_of === "_GROSS_" ? "Gross" : (active.find((x) => x.code === c.percentage_of)?.name ?? c.percentage_of)}` : c.calc_type === "employee_field" ? `Declared ${fieldLabel(c.percentage_of)}` : null;

  for (const c of active.filter((c) => (c.category || "earning") === "earning")) {
    if (c.calc_type === "remainder") { earningRows.push({ name: c.name, code: c.code, amount: 0 }); continue; }
    const base = c.calc_type === "flat" ? Number(c.value || 0)
      : c.calc_type === "employee_field" ? (c.percentage_of === "hra_monthly" ? hra : basePay)
      : (amounts[c.percentage_of] ?? 0) * (Number(c.value || 0) / 100);
    const amount = Math.round(base * 100) / 100;
    amounts[c.code] = amount;
    earningsTotal += amount;
    earningRows.push({ name: c.name, code: c.code, amount, label: pctLabel(c) });
  }

  for (const c of active.filter((c) => c.category === "ctc_addon")) {
    const of = c.percentage_of === "_GROSS_" ? earningsTotal : (amounts[c.percentage_of] ?? 0);
    const amount = Math.round((c.calc_type === "flat" ? Number(c.value || 0) : of * (Number(c.value || 0) / 100)) * 100) / 100;
    ctcAddonRows.push({ name: c.name, code: c.code, amount, label: pctLabel(c) });
  }

  const ctcAddonTotal = ctcAddonRows.reduce((s, r) => s + r.amount, 0);
  return { earningRows, ctcAddonRows, earningsTotal, ctcAddonTotal, totalCtc: earningsTotal + ctcAddonTotal };
}
