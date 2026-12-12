<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\DeadlineRuleDefinition;
use App\Models\JurisdictionLifecycleTemplate;
use App\Models\OfficeHoliday;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalCalendar;
use App\Models\User;
use App\Services\JurisdictionLifecycleService;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RulesEditorTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $email): User
    {
        return User::create(['name' => $role, 'email' => $email, 'password' => bcrypt('x'), 'role' => $role, 'status' => 'Active']);
    }

    private function ruleBody(array $over = []): array
    {
        return array_merge(['jurisdiction' => 'au', 'service_code' => 'CPT', 'event_type' => 'granted', 'title' => 'Opposition window closes', 'legal_basis' => 'Patents Act s.59',
            'anchor_field' => 'event_date', 'offset_unit' => 'months', 'offset_value' => 3, 'adjust_rule' => 'none', 'risk_level' => 'High', 'effective_from' => '2020-01-01'], $over);
    }

    private function aCase(string $office = 'AU', string $service = 'CPT', array $app = []): Project
    {
        $client = Client::firstOrCreate(['client_code' => '940M'], ['client_type' => 'organization', 'legal_name' => 'X', 'company_name' => 'X', 'nationality' => 'India', 'status' => 'Active']);
        $application = PatentApplication::create(array_merge(['client_id' => $client->id, 'application_number' => 'A'.random_int(1000, 9999), 'jurisdiction' => $office, 'legal_status' => 'Pending', 'title' => 'T', 'filing_date' => '2024-03-15'], $app));
        static $n = 0;
        $n++;

        return Project::create(['client_id' => $client->id, 'project_name' => 'T', 'project_code' => 'PRJ-2026-96'.str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'docket_number' => '940M00'.$n.$office.$service,
            'project_type' => 'Patent', 'service_code' => $service, 'patent_office_code' => $office, 'status' => 'In Progress', 'application_number' => $application->application_number, 'patent_application_id' => $application->id]);
    }

    private function approve(int $id, string $as): void
    {
        Sanctum::actingAs($this->user('partner', $as));
        $this->patchJson('/api/docket/rules/'.$id, ['status' => 'Approved'])->assertOk();
    }

    public function test_rule_lifecycle_needs_a_second_approver_and_other_roles_are_refused(): void
    {
        Sanctum::actingAs($this->user('associate', 'assoc@t.test'));
        $this->getJson('/api/rules-editor/rules')->assertOk();
        $this->postJson('/api/rules-editor/rules', $this->ruleBody())->assertForbidden();

        $author = $this->user('partner', 'author@t.test');
        Sanctum::actingAs($author);
        $id = $this->postJson('/api/rules-editor/rules', $this->ruleBody())->assertCreated()->json('id');
        $this->assertDatabaseHas('deadline_rule_definitions', ['id' => $id, 'status' => 'Draft', 'jurisdiction' => 'AU', 'rule_code' => 'AU.CPT.GRANTED.01']);
        $this->putJson('/api/rules-editor/rules/'.$id, $this->ruleBody(['offset_value' => 4]))->assertOk();
        $this->patchJson('/api/docket/rules/'.$id, ['status' => 'Approved'])->assertStatus(422);

        $this->approve($id, 'second@t.test');
        $this->putJson('/api/rules-editor/rules/'.$id, $this->ruleBody())->assertStatus(422);
        $this->deleteJson('/api/rules-editor/rules/'.$id)->assertStatus(422);
        $this->assertDatabaseHas('audit_logs', ['action' => 'create_deadline_rule']);
    }

    public function test_every_staff_role_can_read_the_rules_but_only_super_admin_and_partner_can_change_them(): void
    {
        Sanctum::actingAs($this->user('associate', 'reader@t.test'));
        $this->getJson('/api/rules-editor/rules')->assertOk();
        $this->getJson('/api/rules-editor/rules/builtin?office=IN')->assertOk()->assertJsonStructure([['title', 'legal_basis', 'note']]);
        $this->getJson('/api/rules-editor/calendars')->assertOk();
        $this->getJson('/api/rules-editor/statuses')->assertOk();
        $this->postJson('/api/rules-editor/holidays', ['jurisdiction' => 'IN', 'holiday_date' => '2027-01-26', 'name' => 'Republic Day'])->assertForbidden();
        $this->assertTrue(\Illuminate\Support\Facades\Gate::forUser($this->user('client', 'c@t.test'))->denies('view-rules'));
    }

    public function test_an_approved_rule_creates_a_deadline_only_for_its_service_and_shifts_to_a_business_day(): void
    {
        $author = $this->user('partner', 'a@t.test');
        Sanctum::actingAs($author);
        // 2026-05-30 + 3 months = Sunday 2026-08-30; Monday 2026-08-31 is a listed holiday, so the next business day is Tuesday 2026-09-01
        $id = $this->postJson('/api/rules-editor/rules', $this->ruleBody(['adjust_rule' => 'next_business_day', 'effective_from' => '2020-01-01']))->json('id');
        $this->postJson('/api/rules-editor/holidays', ['office' => 'AU', 'holiday_date' => '2026-08-31', 'name' => 'Test holiday'])->assertCreated();
        $this->approve($id, 'b@t.test');

        $cpt = $this->aCase('AU', 'CPT');
        $other = $this->aCase('AU', 'FER');
        $d1 = DocketRules::recordEvent('granted', Carbon::parse('2026-05-30'), $cpt->id, $cpt->patent_application_id, 't')->deadlines()->where('title', 'Opposition window closes')->first();
        $this->assertNotNull($d1);
        $this->assertSame('2026-09-01', $d1->due_date->toDateString());
        $this->assertSame('2026-08-30', $d1->statutory_due_date->toDateString());
        $this->assertSame('System Rule', $d1->source_type);
        $this->assertNull(DocketRules::recordEvent('granted', Carbon::parse('2026-05-30'), $other->id, $other->patent_application_id, 't')->deadlines()->where('title', 'Opposition window closes')->first());
    }

    public function test_a_rule_can_count_from_the_filing_date_and_skips_when_that_date_is_unknown(): void
    {
        Sanctum::actingAs($this->user('partner', 'a@t.test'));
        $id = $this->postJson('/api/rules-editor/rules', $this->ruleBody(['jurisdiction' => 'KR', 'event_type' => 'published', 'title' => 'Request examination', 'anchor_field' => 'filing_date', 'offset_unit' => 'years', 'offset_value' => 3]))->json('id');
        $this->approve($id, 'b@t.test');
        $with = $this->aCase('KR', 'CPT', ['filing_date' => '2024-03-15']);
        $d = DocketRules::recordEvent('published', Carbon::parse('2025-09-15'), $with->id, $with->patent_application_id, 't')->deadlines()->where('title', 'Request examination')->first();
        $this->assertSame('2027-03-15', $d->due_date->toDateString());
        $without = $this->aCase('KR', 'CPT', ['filing_date' => null]);
        $this->assertNull(DocketRules::recordEvent('published', Carbon::parse('2025-09-15'), $without->id, $without->patent_application_id, 't')->deadlines()->where('title', 'Request examination')->first());
    }

    public function test_an_approved_rule_can_switch_a_built_in_deadline_off(): void
    {
        $in = $this->aCase('IN', 'FER');
        $before = DocketRules::recordEvent('fer_received', Carbon::parse('2026-01-10'), $in->id, $in->patent_application_id, 't')->deadlines()->pluck('title')->all();
        $this->assertNotEmpty($before);
        $title = $before[0];

        Sanctum::actingAs($this->user('partner', 'a@t.test'));
        $id = $this->postJson('/api/rules-editor/rules', $this->ruleBody(['jurisdiction' => 'IN', 'service_code' => null, 'event_type' => 'fer_received', 'title' => $title, 'suppress_builtin' => true]))->assertCreated()->json('id');
        $this->approve($id, 'b@t.test');
        $in2 = $this->aCase('IN', 'FER');
        $after = DocketRules::recordEvent('fer_received', Carbon::parse('2026-01-10'), $in2->id, $in2->patent_application_id, 't')->deadlines()->pluck('title')->all();
        $this->assertNotContains($title, $after);
    }

    public function test_workflow_template_draft_approval_and_resolution(): void
    {
        $author = $this->user('partner', 'a@t.test');
        Sanctum::actingAs($author);
        $body = ['jurisdiction' => 'kr', 'service_code' => 'CPT', 'name' => 'Korea filing', 'stages' => [
            ['stage_name' => 'Instructions', 'project_status' => 'Open'],
            ['stage_name' => 'Filed at KIPO', 'project_status' => 'In Progress', 'advances_on_event_types' => ['application_filed']],
            ['stage_name' => 'Awaiting examination', 'project_status' => 'On Hold'],
        ]];
        $id = $this->postJson('/api/rules-editor/templates', $body)->assertCreated()->json('id');
        $this->postJson('/api/rules-editor/templates/'.$id.'/approve')->assertStatus(422); // author
        $this->postJson('/api/rules-editor/templates', array_merge($body, ['stages' => [['stage_name' => 'X', 'project_status' => 'Nonsense']]]))->assertStatus(422);

        Sanctum::actingAs($this->user('super_admin', 'b@t.test'));
        $this->postJson('/api/rules-editor/templates/'.$id.'/approve')->assertOk()->assertJsonPath('status', 'Active');
        $t = app(JurisdictionLifecycleService::class)->resolve('KR', 'CPT');
        $this->assertSame($id, $t->id);
        $this->assertSame(['application_filed'], $t->stages[1]->gate_criteria['advances_on_event_types']);
        $this->putJson('/api/rules-editor/templates/'.$id, $body)->assertStatus(422); // approved: immutable
    }

    public function test_a_second_version_supersedes_the_first_and_cases_are_restaged_and_reverted(): void
    {
        $a = $this->user('partner', 'a@t.test');
        $b = $this->user('partner', 'b@t.test');
        $svc = app(JurisdictionLifecycleService::class);
        $mk = fn (array $names) => ['jurisdiction' => 'KR', 'service_code' => 'CPT', 'name' => 'Korea', 'stages' => array_map(fn ($n) => ['stage_name' => $n, 'project_status' => 'In Progress'], $names)];

        Sanctum::actingAs($a);
        $v1 = $this->postJson('/api/rules-editor/templates', $mk(['One', 'Two']))->json('id');
        Sanctum::actingAs($b);
        $this->postJson('/api/rules-editor/templates/'.$v1.'/approve')->assertOk();
        $p = $this->aCase('KR', 'CPT');
        $p->stages()->delete();
        $svc->apply($p, $svc->resolve('KR', 'CPT'));
        $this->assertSame(['One', 'Two'], $p->stages()->orderBy('sequence_order')->pluck('stage_name')->all());

        Sanctum::actingAs($a);
        $v2 = $this->postJson('/api/rules-editor/templates', $mk(['Alpha', 'Beta', 'Gamma']))->json('id');
        Sanctum::actingAs($b);
        $this->postJson('/api/rules-editor/templates/'.$v2.'/approve')->assertOk();
        $this->assertFalse(JurisdictionLifecycleTemplate::find($v1)->is_active);
        $this->assertSame('Superseded', collect($this->getJson('/api/rules-editor/templates?office=KR')->json())->firstWhere('id', $v1)['status']);
        $this->assertSame(['One', 'Two'], $p->stages()->orderBy('sequence_order')->pluck('stage_name')->all(), 'an approval never changes existing cases');

        $preview = $this->getJson('/api/rules-editor/templates/'.$v2.'/restage')->assertOk()->json();
        $this->assertSame([$p->id], array_column($preview, 'project_id'));
        $out = $this->postJson('/api/rules-editor/templates/'.$v2.'/restage', ['project_ids' => [$p->id]])->assertOk();
        $this->assertSame(1, $out->json('moved'));
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $p->stages()->orderBy('sequence_order')->pluck('stage_name')->all());
        $this->postJson('/api/rules-editor/restage/revert', ['migration_version' => $out->json('migration_version'), 'project_ids' => [$p->id]])->assertOk()->assertJsonPath('reverted', 1);
        $this->assertSame(['One', 'Two'], $p->stages()->orderBy('sequence_order')->pluck('stage_name')->all());
        $this->assertSame($v1, (int) $p->fresh()->jurisdiction_lifecycle_template_id);
    }

    public function test_approving_can_move_the_open_cases_in_the_same_step_and_leaves_finished_ones_alone(): void
    {
        $a = $this->user('partner', 'a@t.test');
        $b = $this->user('partner', 'b@t.test');
        $svc = app(JurisdictionLifecycleService::class);
        $mk = fn (array $names) => ['jurisdiction' => 'KR', 'service_code' => 'CPT', 'name' => 'Korea', 'stages' => array_map(fn ($n) => ['stage_name' => $n, 'project_status' => 'In Progress'], $names)];

        Sanctum::actingAs($a);
        $v1 = $this->postJson('/api/rules-editor/templates', $mk(['One', 'Two']))->json('id');
        Sanctum::actingAs($b);
        $this->postJson('/api/rules-editor/templates/'.$v1.'/approve')->assertOk();
        $open = $this->aCase('KR', 'CPT');
        $done = $this->aCase('KR', 'CPT');
        foreach ([$open, $done] as $p) {
            $p->stages()->delete();
            $svc->apply($p, $svc->resolve('KR', 'CPT'));
        }
        $done->update(['status' => 'Granted']);

        Sanctum::actingAs($a);
        $v2 = $this->postJson('/api/rules-editor/templates', $mk(['Alpha', 'Beta', 'Gamma']))->json('id');
        Sanctum::actingAs($b);
        // without the option nothing moves, as before
        $plain = $this->postJson('/api/rules-editor/templates/'.$v2.'/approve')->assertOk();
        $this->assertSame(0, $plain->json('moved'));
        $this->assertSame(['One', 'Two'], $open->stages()->orderBy('sequence_order')->pluck('stage_name')->all());

        Sanctum::actingAs($a);
        $v3 = $this->postJson('/api/rules-editor/templates', $mk(['Red', 'Green', 'Blue', 'Black']))->json('id');
        Sanctum::actingAs($b);
        $out = $this->postJson('/api/rules-editor/templates/'.$v3.'/approve', ['move_existing_cases' => true])->assertOk();
        $this->assertSame(1, $out->json('moved'));
        $this->assertSame([$open->id], $out->json('project_ids'));
        $this->assertSame(['Red', 'Green', 'Blue', 'Black'], $open->stages()->orderBy('sequence_order')->pluck('stage_name')->all());
        $this->assertSame(['One', 'Two'], $done->stages()->orderBy('sequence_order')->pluck('stage_name')->all(), 'a finished case keeps its record');
        $this->assertDatabaseHas('audit_logs', ['action' => 'restage_cases']);

        $this->postJson('/api/rules-editor/restage/revert', ['migration_version' => $out->json('migration_version'), 'project_ids' => $out->json('project_ids')])->assertOk()->assertJsonPath('reverted', 1);
        $this->assertSame(['One', 'Two'], $open->stages()->orderBy('sequence_order')->pluck('stage_name')->all());
    }

    public function test_calendar_changes_wait_for_a_second_person_and_a_new_office_drives_the_schedule(): void
    {
        $this->assertSame(4, RenewalCalendar::configFor('GB')['first']);
        $a = $this->user('partner', 'a@t.test');
        Sanctum::actingAs($a);
        $gb = RenewalCalendar::where('office', 'GB')->first();
        $body = ['first_year' => 5, 'last_year' => 20, 'early_months' => 3, 'grace_months' => 6, 'stop_at_grant' => false, 'source' => 'test'];
        $this->putJson('/api/rules-editor/calendars/'.$gb->id, $body)->assertOk();
        $this->assertSame(4, RenewalCalendar::configFor('GB')['first'], 'a pending change is not used');
        $this->postJson('/api/rules-editor/calendars/'.$gb->id.'/approve')->assertStatus(422);
        $this->postJson('/api/rules-editor/calendars/'.$gb->id.'/simulate', ['filing_date' => '2024-03-15'])->assertOk()->assertJsonPath('0.year', 5);

        Sanctum::actingAs($this->user('partner', 'b@t.test'));
        $this->postJson('/api/rules-editor/calendars/'.$gb->id.'/approve')->assertOk();
        $this->assertSame(5, RenewalCalendar::configFor('GB')['first']);

        $this->postJson('/api/rules-editor/calendars', ['office' => 'mx'] + $body)->assertCreated();
        $this->assertNull(RenewalCalendar::configFor('MX'), 'a draft calendar is not used');
        $mxId = RenewalCalendar::where('office', 'MX')->value('id');
        Sanctum::actingAs($a);
        $this->postJson('/api/rules-editor/calendars/'.$mxId.'/approve')->assertOk();
        $app = $this->aCase('MX', 'CPT', ['filing_date' => Carbon::today()->subYear()->toDateString()])->patentApplication;
        DocketRules::generateCalendarRenewals($app, 'MX');
        $this->assertSame(Carbon::today()->addYears(4)->toDateString(), $app->renewals()->where('renewal_year', 5)->first()->due_date->toDateString());
    }

    public function test_the_builtin_rules_are_listed_and_holidays_can_be_removed(): void
    {
        Sanctum::actingAs($this->user('super_admin', 'a@t.test'));
        $this->assertNotEmpty($this->getJson('/api/rules-editor/rules/builtin?office=IN')->assertOk()->json());
        $h = $this->postJson('/api/rules-editor/holidays', ['office' => 'IN', 'holiday_date' => '2026-01-26', 'name' => 'Republic Day'])->assertCreated()->json('id');
        $this->deleteJson('/api/rules-editor/holidays/'.$h)->assertOk();
        $this->assertSame(0, OfficeHoliday::count());
    }
}
