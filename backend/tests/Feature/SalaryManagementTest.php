<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\SalaryRevision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Payroll Portal → Salary Management: the sheet, bulk edits, import/export, bulk approval, effective pay by month. */
class SalaryManagementTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => ucfirst($role)." {$n}", 'email' => "{$role}{$n}@sal.test", 'password' => bcrypt('x'), 'role' => $role, 'status' => 'Active']);
    }

    private function employee(string $code, float $base, float $hra = 0, array $extra = []): Employee
    {
        $u = $this->user('associate');

        return Employee::create(array_merge(['user_id' => $u->id, 'employee_code' => $code, 'full_name' => "Emp {$code}", 'work_email' => $u->email,
            'employment_status' => 'Active', 'date_of_joining' => now()->subYear(), 'base_pay_monthly' => $base, 'hra_monthly' => $hra], $extra));
    }

    private function rev(Employee $e, float $base, ?float $hra, string $month, string $status = 'Approved'): SalaryRevision
    {
        return SalaryRevision::create(['employee_id' => $e->id, 'previous_base_pay' => $e->base_pay_monthly, 'new_base_pay' => $base, 'new_hra' => $hra,
            'effective_period' => $month.'-01', 'requested_by_id' => $this->user('finance')->id, 'status' => $status]);
    }

    public function test_effective_pay_applies_approved_revisions_in_order_and_keeps_hra_when_blank(): void
    {
        $e = $this->employee('S1', 20000, 5000);
        $this->rev($e, 25000, 6000, '2026-04');
        $this->rev($e, 30000, null, '2026-08');             // HRA left blank: keeps the 6,000 before it
        $this->rev($e, 99999, 9999, '2026-06', 'Pending');   // never applies until approved

        $at = fn (string $m) => SalaryRevision::effectiveFor($e->fresh(), \Illuminate\Support\Carbon::createFromFormat('Y-m', $m)->startOfMonth());
        $this->assertSame([20000.0, 5000.0], [$at('2026-03')['base_pay'], $at('2026-03')['hra']]);
        $this->assertSame([25000.0, 6000.0], [$at('2026-04')['base_pay'], $at('2026-04')['hra']]);
        $this->assertSame([25000.0, 6000.0], [$at('2026-07')['base_pay'], $at('2026-07')['hra']]);
        $this->assertSame([30000.0, 6000.0], [$at('2026-08')['base_pay'], $at('2026-08')['hra']]);
    }

    public function test_sheet_lists_employees_with_calculated_pay_for_the_month(): void
    {
        $e = $this->employee('S2', 20000, 5000);
        $this->rev($e, 24000, 5000, '2026-09');
        $this->employee('S3', 10000, 0, ['exclude_from_payroll' => true]);
        $this->employee('S4', 10000, 0, ['employment_status' => 'Resigned']);

        Sanctum::actingAs($this->user('finance'));
        $before = $this->getJson('/api/salary-management/sheet?month=2026-08')->assertOk();
        $this->assertSame(['S2'], array_column($before->json('rows'), 'code'), 'excluded and resigned people are not on the sheet');
        $row = $before->json('rows.0');
        $this->assertEquals(20000, $row['base_pay']);
        $this->assertEquals(1.25 * 20000 + 5000, $row['gross']);          // Basic + 25% variable + HRA
        $this->assertArrayHasKey('BASIC', $row['amounts']);
        $this->assertContains('VARIABLE_PAY', array_column($before->json('columns'), 'code'));

        $after = $this->getJson('/api/salary-management/sheet?month=2026-09')->json('rows.0');
        $this->assertEquals(24000, $after['base_pay']);
        $this->assertEquals(1.25 * 24000 + 5000, $after['gross']);
    }

    public function test_only_payroll_roles_may_use_it(): void
    {
        $e = $this->employee('S5', 20000, 5000);
        foreach (['hr', 'manager', 'associate'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/salary-management/sheet')->assertStatus(403);
            $this->postJson('/api/salary-management/bulk', ['effective_period' => '2026-10', 'changes' => [['employee_id' => $e->id, 'new_base_pay' => 30000]]])->assertStatus(403);
            $this->getJson("/api/salary-management/employee/{$e->id}")->assertStatus(403);
        }
    }

    public function test_bulk_save_creates_pending_revisions_and_reports_bad_rows_separately(): void
    {
        $a = $this->employee('S6', 20000, 5000);
        $b = $this->employee('S7', 20000, 5000);
        $c = $this->employee('S8', 20000, 5000);
        Sanctum::actingAs($this->user('finance'));

        $res = $this->postJson('/api/salary-management/bulk', ['effective_period' => '2026-10', 'changes' => [
            ['employee_id' => $a->id, 'new_base_pay' => 26000],                       // fine
            ['employee_id' => $b->id, 'new_base_pay' => 20000, 'new_hra' => 40000],   // basic far under 50% of pay
            ['employee_id' => $c->id, 'new_base_pay' => 20000],                       // no change
        ]])->assertOk();

        $this->assertSame(1, $res->json('created'));
        $this->assertSame(1, $res->json('failed'));
        $failed = collect($res->json('results'))->firstWhere('employee_id', $b->id);
        $this->assertStringContainsString('50%', $failed['message']);
        $this->assertTrue((bool) collect($res->json('results'))->firstWhere('employee_id', $c->id)['unchanged']);
        $this->assertDatabaseHas('salary_revisions', ['employee_id' => $a->id, 'status' => 'Pending', 'new_base_pay' => 26000, 'previous_base_pay' => 20000]);
        $this->assertDatabaseMissing('salary_revisions', ['employee_id' => $b->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'propose_salary_revision']);

        // A second edit for the same month replaces the open proposal instead of piling up.
        $this->postJson('/api/salary-management/bulk', ['effective_period' => '2026-10', 'changes' => [['employee_id' => $a->id, 'new_base_pay' => 27000]]])->assertOk();
        $this->assertSame(1, SalaryRevision::where('employee_id', $a->id)->count());
        $this->assertEquals(27000, (float) SalaryRevision::where('employee_id', $a->id)->value('new_base_pay'));
    }

    public function test_bulk_resolve_approves_many_and_pay_follows(): void
    {
        $a = $this->employee('S9', 20000, 5000);
        $b = $this->employee('S10', 20000, 5000);
        $ra = $this->rev($a, 26000, null, '2026-10', 'Pending');
        $rb = $this->rev($b, 27000, null, '2026-10', 'Pending');
        Sanctum::actingAs($this->user('partner'));

        $this->postJson('/api/salary-revisions/bulk-resolve', ['ids' => [$ra->id, $rb->id], 'action' => 'Approved'])->assertOk()->assertJson(['resolved' => 2]);
        $this->assertSame('Approved', $ra->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'resolve_approval', 'subject_id' => $rb->id]);
        $rows = collect($this->getJson('/api/salary-management/sheet?month=2026-10')->json('rows'));   // row order is not guaranteed
        $this->assertEquals(26000, $rows->firstWhere('id', $a->id)['base_pay']);
        $this->assertEquals(27000, $rows->firstWhere('id', $b->id)['base_pay']);

        // Already resolved ones are skipped, not re-approved.
        $this->postJson('/api/salary-revisions/bulk-resolve', ['ids' => [$ra->id], 'action' => 'Rejected'])->assertOk()->assertJson(['resolved' => 0]);
        $this->assertSame('Approved', $ra->fresh()->status);

        Sanctum::actingAs($this->user('associate'));
        $this->postJson('/api/salary-revisions/bulk-resolve', ['ids' => [$ra->id], 'action' => 'Rejected'])->assertStatus(403);
    }

    private function xlsx(array $rows): UploadedFile
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray($rows, null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'sal').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'salaries.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_import_creates_proposals_and_reports_each_bad_row_with_its_number(): void
    {
        $a = $this->employee('S11', 20000, 5000);
        $b = $this->employee('S12', 20000, 5000);
        Sanctum::actingAs($this->user('finance'));

        $file = $this->xlsx([
            ['Employee Code', 'Base Pay', 'HRA'],
            ['S11', '₹26,000', ''],            // HRA blank: unchanged
            ['NOPE', 30000, 1000],             // unknown code
            ['S12', 'abc', 100],               // bad amount
            ['s12', 22000, 5000],              // code match ignores case
        ]);
        $res = $this->post('/api/salary-management/import', ['file' => $file, 'effective_period' => '2026-11'], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(2, $res->json('created'));
        $rows = collect($res->json('errors'))->keyBy('row');
        $this->assertSame([3, 4], $rows->keys()->sort()->values()->all());
        $this->assertStringContainsString('No active employee', $rows[3]['message']);
        $this->assertStringContainsString('Base Pay', $rows[4]['message']);
        $this->assertDatabaseHas('salary_revisions', ['employee_id' => $a->id, 'new_base_pay' => 26000, 'status' => 'Pending']);
        $this->assertNull(SalaryRevision::where('employee_id', $a->id)->value('new_hra'), 'blank HRA keeps the current one');
        $this->assertDatabaseHas('salary_revisions', ['employee_id' => $b->id, 'new_base_pay' => 22000]);

        $bad = $this->xlsx([['Name', 'Salary'], ['x', 1]]);
        $this->post('/api/salary-management/import', ['file' => $bad, 'effective_period' => '2026-11'], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_export_is_a_spreadsheet_with_the_template_columns(): void
    {
        $this->employee('S13', 20000, 5000);
        Sanctum::actingAs($this->user('finance'));

        $res = $this->get('/api/salary-management/export?month=2026-10');
        $res->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('Content-Type'));
        $path = tempnam(sys_get_temp_dir(), 'exp').'.xlsx';
        file_put_contents($path, $res->streamedContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray();
        $this->assertSame(['Employee Code', 'Employee Name', 'Base Pay', 'HRA'], array_slice($rows[0], 0, 4));
        $this->assertContains('Variable Pay', $rows[0]);
        $this->assertContains('CTC (monthly)', $rows[0]);
        $this->assertSame('S13', $rows[1][0]);
        $this->assertEquals(20000, $rows[1][2]);
    }

    public function test_employee_salary_view_shows_effective_pay_and_history(): void
    {
        $e = $this->employee('S14', 20000, 5000);
        $this->rev($e, 25000, 6000, '2020-01');        // already in force
        $this->rev($e, 40000, null, '2099-01', 'Pending');
        Sanctum::actingAs($this->user('finance'));

        $res = $this->getJson("/api/salary-management/employee/{$e->id}")->assertOk();
        $this->assertEquals(25000, $res->json('base_pay'));
        $this->assertEquals(6000, $res->json('hra'));
        $this->assertCount(2, $res->json('revisions'));
        $this->assertSame('Pending', $res->json('revisions.0.status'));
    }
}
