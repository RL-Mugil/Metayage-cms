<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\SalaryComponent;
use App\Models\SalaryRevision;
use App\Models\User;
use App\Services\PayrollService;
use App\Services\SalaryRevisionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Payroll Portal → Salary Management: every employee's Base Pay and HRA in one sheet for a month, with the
 * calculated pay (Variable Pay, NPS, Gratuity, Gross, CTC) from the Salary Component Template. Edits (typed,
 * pasted or imported) become Pending salary revisions for the chosen effective month and take effect once
 * approved. Payroll roles only (User::PAYROLL_ACCESS_ROLES).
 */
class SalaryManagementController extends Controller
{
    private const ROLES = User::PAYROLL_ACCESS_ROLES;

    public function __construct(private readonly PayrollService $payroll, private readonly SalaryRevisionService $revisions) {}

    private function guard(Request $request): void
    {
        abort_unless(in_array($request->user()->role, self::ROLES, true), 403, 'Forbidden');
    }

    private function month(Request $request, string $key = 'month'): Carbon
    {
        $value = (string) $request->input($key, now()->format('Y-m'));
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $value) === 1, 422, 'Month must look like 2026-11.');

        return Carbon::createFromFormat('Y-m', $value)->startOfMonth();
    }

    /** The people on the sheet: working, and paid through payroll. */
    private function employees()
    {
        return Employee::with('designation:id,title')->where('employment_status', 'Active')->where('exclude_from_payroll', false)->orderBy('employee_code')->get();
    }

    /** @return array{amounts: array<string, float>, gross: float, ctc: float} calculated pay for a base pay / HRA */
    private function calculated(Employee $employee, float $base, float $hra): array
    {
        $clone = clone $employee;
        $raw = $clone->getAttributes();
        $raw['base_pay_monthly'] = (string) $base;
        $raw['hra_monthly'] = (string) $hra;
        $clone->setRawAttributes($raw);
        $preview = $this->payroll->previewMonthly($clone);

        return ['amounts' => collect($preview['components'])->pluck('amount', 'code')->map(fn ($v) => (float) $v)->all(), 'gross' => (float) $preview['gross'], 'ctc' => (float) $preview['ctc']];
    }

    private function columns(): array
    {
        return SalaryComponent::activeOrdered()->map(fn ($c) => ['code' => $c->code, 'name' => $c->name, 'category' => $c->category ?: 'earning'])->values()->all();
    }

    private function sheetRows(Carbon $month): array
    {
        $employees = $this->employees();
        $pending = SalaryRevision::where('status', SalaryRevision::STATUS_PENDING)->whereIn('employee_id', $employees->pluck('id'))
            ->orderByDesc('effective_period')->orderByDesc('id')->get()->unique('employee_id')->keyBy('employee_id');

        return $employees->map(function (Employee $e) use ($month, $pending) {
            $eff = SalaryRevision::effectiveFor($e, $month);
            $calc = $this->calculated($e, $eff['base_pay'], $eff['hra']);
            $p = $pending->get($e->id);

            return [
                'id' => $e->id, 'code' => $e->employee_code, 'name' => $e->full_name, 'designation' => $e->designation?->title,
                'base_pay' => $eff['base_pay'], 'hra' => $eff['hra'],
                'pending' => $p ? ['id' => $p->id, 'new_base_pay' => (float) $p->new_base_pay, 'new_hra' => $p->new_hra !== null ? (float) $p->new_hra : null,
                    'effective_period' => $p->effective_period->format('Y-m')] : null,
                'amounts' => $calc['amounts'], 'gross' => $calc['gross'], 'ctc' => $calc['ctc'],
            ];
        })->values()->all();
    }

    public function sheet(Request $request)
    {
        $this->guard($request);
        $month = $this->month($request);

        return response()->json(['month' => $month->format('Y-m'), 'columns' => $this->columns(), 'rows' => $this->sheetRows($month)]);
    }

    /** Per-employee view for the Salary Details tab: pay as of now, and the revision history. */
    public function employee(Request $request, $id)
    {
        $this->guard($request);
        $employee = Employee::findOrFail($id);
        $now = SalaryRevision::effectiveFor($employee, now());

        return response()->json([
            'base_pay' => $now['base_pay'], 'hra' => $now['hra'], 'as_of' => now()->format('Y-m'),
            'revisions' => SalaryRevision::where('employee_id', $employee->id)->with(['requestedBy:id,name', 'approvedBy:id,name'])
                ->orderByDesc('effective_period')->orderByDesc('id')->limit(30)->get()
                ->map(fn ($r) => ['id' => $r->id, 'previous_base_pay' => (float) $r->previous_base_pay, 'new_base_pay' => (float) $r->new_base_pay,
                    'new_hra' => $r->new_hra !== null ? (float) $r->new_hra : null, 'effective_period' => $r->effective_period->format('Y-m'), 'status' => $r->status,
                    'reason' => $r->reason, 'requested_by' => $r->requestedBy?->name, 'approved_by' => $r->approvedBy?->name]),
        ]);
    }

    /**
     * Save many edits at once. Every row is its own transaction, so one bad row never blocks the others.
     *
     * @return array<int, array{employee_id: int, ok: bool, unchanged?: bool, revision_id?: int, message?: string}>
     */
    private function applyChanges(Request $request, Carbon $month, array $changes): array
    {
        $results = [];
        foreach ($changes as $c) {
            $employee = Employee::find($c['employee_id']);
            if (! $employee) {
                $results[] = ['employee_id' => (int) $c['employee_id'], 'ok' => false, 'message' => 'Employee not found.'];
                continue;
            }
            try {
                $revision = $this->revisions->propose($request->user(), $employee, (float) $c['new_base_pay'],
                    isset($c['new_hra']) && $c['new_hra'] !== '' && $c['new_hra'] !== null ? (float) $c['new_hra'] : null, $month,
                    $c['reason'] ?? null, $request->ip(), $request->userAgent());
                $results[] = $revision
                    ? ['employee_id' => $employee->id, 'ok' => true, 'revision_id' => $revision->id]
                    : ['employee_id' => $employee->id, 'ok' => true, 'unchanged' => true];
            } catch (\DomainException $e) {
                $results[] = ['employee_id' => $employee->id, 'ok' => false, 'message' => $e->getMessage()];
            }
        }

        return $results;
    }

    public function bulk(Request $request)
    {
        $this->guard($request);
        $v = $request->validate([
            'effective_period' => 'required|date_format:Y-m',
            'changes' => 'required|array|min:1|max:500',
            'changes.*.employee_id' => 'required|integer|exists:employees,id',
            'changes.*.new_base_pay' => 'required|numeric|min:0.01',
            'changes.*.new_hra' => 'nullable|numeric|min:0',
            'changes.*.reason' => 'nullable|string|max:1000',
        ]);
        $results = $this->applyChanges($request, Carbon::createFromFormat('Y-m', $v['effective_period'])->startOfMonth(), $v['changes']);

        return response()->json(['results' => $results, 'created' => collect($results)->where('ok', true)->whereNull('unchanged')->count(),
            'failed' => collect($results)->where('ok', false)->count()]);
    }

    /** The sheet as an Excel file (calculated columns are for reading; import uses Employee Code, Base Pay and HRA). */
    public function export(Request $request)
    {
        $this->guard($request);
        $month = $this->month($request);
        $columns = $this->columns();
        $rows = $this->sheetRows($month);

        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Salary');
        $head = ['Employee Code', 'Employee Name', 'Base Pay', 'HRA', ...array_column($columns, 'name'), 'Gross', 'CTC (monthly)', 'Effective From'];
        $sheet->fromArray($head, null, 'A1');
        $r = 2;
        foreach ($rows as $row) {
            $sheet->fromArray([$row['code'], $row['name'], $row['base_pay'], $row['hra'], ...array_map(fn ($c) => $row['amounts'][$c['code']] ?? 0, $columns), $row['gross'], $row['ctc'], $month->format('Y-m')], null, "A{$r}");
            $r++;
        }
        $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getFont()->setBold(true);
        $sheet->freezePane('C2');
        foreach (range('A', $sheet->getHighestColumn()) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'export_salary_sheet', 'subject_type' => 'SalaryRevision', 'subject_id' => 0,
            'metadata' => ['month' => $month->format('Y-m'), 'rows' => count($rows)], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return new StreamedResponse(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="salary-sheet-'.$month->format('Y-m').'.xlsx"', 'Cache-Control' => 'no-store']);
    }

    private const HEADERS = [
        'code' => ['employee_code', 'code', 'emp_code', 'employee_id', 'employee_#', 'employee_no'],
        'base' => ['base_pay', 'basepay', 'basic', 'basic_pay', 'base'],
        'hra' => ['hra', 'house_rent_allowance'],
    ];

    /** Read a filled sheet (xlsx or csv); proposals are created per row and every problem is reported with its row number. */
    public function import(Request $request)
    {
        $this->guard($request);
        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv,txt|max:5120', 'effective_period' => 'required|date_format:Y-m']);
        $month = Carbon::createFromFormat('Y-m', $request->input('effective_period'))->startOfMonth();

        try {
            $raw = IOFactory::load($request->file('file')->getRealPath())->getActiveSheet()->toArray(null, true, false, false);
        } catch (\Throwable) {
            return response()->json(['message' => 'That file could not be read. Use the exported .xlsx or a CSV.'], 422);
        }
        $norm = fn ($h) => strtolower(str_replace([' ', '-'], '_', trim(ltrim((string) ($h ?? ''), "\xEF\xBB\xBF"))));
        $headers = array_map($norm, $raw[0] ?? []);
        $idx = [];
        foreach (self::HEADERS as $key => $aliases) {
            foreach ($aliases as $alias) {
                if (($i = array_search($alias, $headers, true)) !== false) {
                    $idx[$key] = $i;
                    break;
                }
            }
        }
        if (! isset($idx['code'], $idx['base'])) {
            return response()->json(['message' => 'The first row needs the headers "Employee Code" and "Base Pay" (HRA optional).'], 422);
        }

        $num = function ($v): ?float {
            $v = trim(str_replace([',', '₹', ' '], '', (string) ($v ?? '')));

            return $v === '' ? null : (is_numeric($v) ? (float) $v : NAN);
        };
        $errors = [];
        $changes = [];
        $byCode = $this->employees()->keyBy(fn ($e) => strtolower((string) $e->employee_code));
        for ($n = 1; $n < count($raw); $n++) {
            $row = $raw[$n];
            $code = trim((string) ($row[$idx['code']] ?? ''));
            if ($code === '' && implode('', array_map('strval', $row)) === '') {
                continue;   // a blank line
            }
            $line = $n + 1;
            $employee = $byCode->get(strtolower($code));
            if (! $employee) {
                $errors[] = ['row' => $line, 'code' => $code, 'message' => 'No active employee with this code.'];
                continue;
            }
            $base = $num($row[$idx['base']] ?? null);
            $hra = isset($idx['hra']) ? $num($row[$idx['hra']] ?? null) : null;
            if ($base === null || is_nan($base) || $base <= 0) {
                $errors[] = ['row' => $line, 'code' => $code, 'message' => 'Base Pay must be a number above 0.'];
                continue;
            }
            if ($hra !== null && (is_nan($hra) || $hra < 0)) {
                $errors[] = ['row' => $line, 'code' => $code, 'message' => 'HRA must be a number, 0 or more (leave blank to keep it).'];
                continue;
            }
            $changes[] = ['employee_id' => $employee->id, 'new_base_pay' => $base, 'new_hra' => $hra, 'line' => $line, 'code' => $code];
        }

        $created = 0;
        $unchanged = 0;
        foreach ($this->applyChanges($request, $month, $changes) as $i => $res) {
            if (! $res['ok']) {
                $errors[] = ['row' => $changes[$i]['line'], 'code' => $changes[$i]['code'], 'message' => $res['message'] ?? 'Not saved.'];
            } elseif (! empty($res['unchanged'])) {
                $unchanged++;
            } else {
                $created++;
            }
        }
        usort($errors, fn ($a, $b) => $a['row'] <=> $b['row']);

        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'import_salary_sheet', 'subject_type' => 'SalaryRevision', 'subject_id' => 0,
            'metadata' => ['month' => $month->format('Y-m'), 'created' => $created, 'unchanged' => $unchanged, 'errors' => count($errors)],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return response()->json(['created' => $created, 'unchanged' => $unchanged, 'errors' => $errors]);
    }
}
