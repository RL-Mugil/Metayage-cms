<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\JurisdictionLifecycleTemplate;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\ProjectStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StageListEditorTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::firstOrCreate(['email' => $role.'@t.test'], ['name' => $role, 'password' => bcrypt('x'), 'role' => $role, 'status' => 'Active']);
    }

    /** A case at KR / PRV on the stages One, Two, Three, Four with Two in progress. */
    private function aCase(string $status = 'In Progress'): Project
    {
        static $n = 0;
        $n++;
        $client = Client::firstOrCreate(['client_code' => '940M'], ['client_type' => 'organization', 'legal_name' => 'X', 'company_name' => 'X', 'nationality' => 'India', 'status' => 'Active']);
        $app = PatentApplication::create(['client_id' => $client->id, 'application_number' => 'K'.$n, 'jurisdiction' => 'KR', 'legal_status' => 'Pending', 'title' => 'T']);
        $p = Project::create(['client_id' => $client->id, 'project_name' => 'T', 'project_code' => 'PRJ-2026-97'.str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'docket_number' => '940M0'.$n.'KRPRV',
            'project_type' => 'Patent', 'service_code' => 'PRV', 'patent_office_code' => 'KR', 'status' => $status, 'application_number' => 'K'.$n, 'patent_application_id' => $app->id]);
        foreach (['One' => 'Completed', 'Two' => 'In Progress', 'Three' => 'Pending', 'Four' => 'Pending'] as $name => $st) {
            ProjectStage::create(['project_id' => $p->id, 'stage_name' => $name, 'status' => $st, 'sequence_order' => count($p->stages), 'duration_days' => 0]);
            $p->unsetRelation('stages');
        }

        return $p;
    }

    private function names(Project $p): array
    {
        return $p->stages()->orderBy('sequence_order')->pluck('stage_name')->all();
    }

    private function rows(array $spec): array
    {
        return array_map(fn ($s) => is_array($s) ? ['name' => $s[0], 'from' => $s[1]] : ['name' => $s, 'from' => $s], $spec);
    }

    public function test_a_stage_added_for_one_case_leaves_other_cases_alone_and_keeps_progress(): void
    {
        $a = $this->aCase();
        $b = $this->aCase();
        Sanctum::actingAs($this->user('partner'));
        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'case', 'rows' => $this->rows(['One', 'Two', ['Drawings reviewed', null], 'Three', 'Four'])])->assertOk();
        $this->assertSame(['One', 'Two', 'Drawings reviewed', 'Three', 'Four'], $this->names($a));
        $this->assertSame(['One', 'Two', 'Three', 'Four'], $this->names($b));
        $this->assertSame('In Progress', $a->stages()->where('stage_name', 'Two')->value('status'));
        $this->assertSame('Pending', $a->stages()->where('stage_name', 'Drawings reviewed')->value('status'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'stage_list_changed']);
    }

    public function test_a_stage_for_all_cases_updates_open_cases_only_saves_a_template_and_can_be_undone(): void
    {
        $a = $this->aCase();
        $b = $this->aCase();
        $granted = $this->aCase('Granted');
        $user = $this->user('super_admin');
        Sanctum::actingAs($user);
        $this->getJson('/api/projects/'.$a->id.'/stage-list')->assertOk()->assertJsonPath('cases', 2)->assertJsonPath('on_stage.Two', 2);
        // a new stage before the one the cases are on counts as already done for them
        $res = $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'all', 'rows' => $this->rows(['One', ['Intro call', null], 'Two', 'Three', ['Filed at KIPO', null], 'Four'])])->assertOk();
        foreach ([$a, $b] as $p) {
            $this->assertSame(['One', 'Intro call', 'Two', 'Three', 'Filed at KIPO', 'Four'], $this->names($p));
            $this->assertSame('In Progress', $p->stages()->where('stage_name', 'Two')->value('status'), 'progress is kept');
            $this->assertSame('Completed', $p->stages()->where('stage_name', 'Intro call')->value('status'));
            $this->assertSame('Pending', $p->stages()->where('stage_name', 'Filed at KIPO')->value('status'));
        }
        $this->assertSame(['One', 'Two', 'Three', 'Four'], $this->names($granted), 'closed cases are left alone');
        $template = JurisdictionLifecycleTemplate::where('jurisdiction', 'KR')->where('service_code', 'PRV')->where('is_active', true)->first();
        $this->assertNotNull($template);
        $this->assertSame(6, $template->stages()->count());
        $this->assertSame($template->id, (int) $a->fresh()->jurisdiction_lifecycle_template_id);

        $this->postJson('/api/projects/'.$a->id.'/stage-list/undo', ['version' => $res->json('version')])->assertOk()->assertJsonPath('reverted', 2);
        $this->assertSame(['One', 'Two', 'Three', 'Four'], $this->names($a));
        $this->assertSame(['One', 'Two', 'Three', 'Four'], $this->names($b));
        $this->assertFalse($template->fresh()->is_active);
        $this->assertSame('In Progress', $a->stages()->where('stage_name', 'Two')->value('status'));
    }

    public function test_rename_remove_and_reorder_and_removing_the_current_stage_moves_the_case_on(): void
    {
        $a = $this->aCase();
        Sanctum::actingAs($this->user('partner'));
        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'case', 'rows' => $this->rows(['One', ['Second step', 'Two'], 'Four', 'Three'])])->assertOk();
        $this->assertSame(['One', 'Second step', 'Four', 'Three'], $this->names($a));
        $this->assertSame('In Progress', $a->stages()->where('stage_name', 'Second step')->value('status'));

        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'case', 'rows' => $this->rows(['One', 'Four', 'Three'])])->assertOk();
        $this->assertSame(['One', 'Four', 'Three'], $this->names($a));
        $this->assertSame('Four', $a->stages()->where('status', 'In Progress')->value('stage_name'), 'the next stage takes over');
        $this->assertSame('Completed', $a->stages()->where('stage_name', 'One')->value('status'));
    }

    public function test_status_and_events_can_be_set_on_a_stage_and_status_follows(): void
    {
        $a = $this->aCase('Open');
        Sanctum::actingAs($this->user('partner'));
        $rows = $this->rows(['One', 'Two', 'Three', 'Four']);
        $rows[2]['project_status'] = 'On Hold';
        $rows[2]['advances_on_event_types'] = ['response_filed'];
        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'case', 'rows' => $rows])->assertOk();
        $gate = $a->stages()->where('stage_name', 'Three')->first()->gate_criteria;
        $this->assertSame('On Hold', $gate['project_status']);
        $this->assertSame(['response_filed'], $gate['advances_on_event_types']);
    }

    public function test_only_super_admin_and_partner_and_bad_lists_are_refused(): void
    {
        $a = $this->aCase();
        Sanctum::actingAs($this->user('associate'));
        $this->getJson('/api/projects/'.$a->id.'/stage-list')->assertForbidden();
        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'case', 'rows' => $this->rows(['One'])])->assertForbidden();

        Sanctum::actingAs($this->user('partner'));
        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'case', 'rows' => $this->rows(['One', ['one', null]])])->assertStatus(422);
        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'nope', 'rows' => $this->rows(['One'])])->assertStatus(422);
        $this->assertSame(['One', 'Two', 'Three', 'Four'], $this->names($a));
    }

    public function test_picking_a_stage_not_in_the_case_never_deletes_its_stages(): void
    {
        $a = $this->aCase();
        Sanctum::actingAs($this->user('partner'));
        $this->postJson('/api/projects/'.$a->id.'/stage', ['stage_name' => 'Not a real stage'])->assertStatus(422);
        $this->assertSame(['One', 'Two', 'Three', 'Four'], $this->names($a));
        $this->assertSame('In Progress', $a->stages()->where('stage_name', 'Two')->value('status'));
    }

    public function test_a_wildcard_office_template_is_the_fallback_for_an_office_with_no_template_of_its_own(): void
    {
        $t = JurisdictionLifecycleTemplate::create(['jurisdiction' => '*', 'service_code' => 'ZZZ', 'name' => 'Any office', 'version' => 'T1', 'effective_from' => '2020-01-01', 'is_active' => true]);
        $this->assertSame($t->id, app(\App\Services\JurisdictionLifecycleService::class)->resolve('XX', 'ZZZ')->id);
    }

    public function test_status_can_be_set_to_any_listed_status_and_the_vocabulary_lists_them(): void
    {
        $a = $this->aCase();
        Sanctum::actingAs($this->user('partner'));
        $this->postJson('/api/projects/'.$a->id.'/stage', ['status' => 'Refused'])->assertOk();
        $this->assertSame('Refused', $a->fresh()->status);
        $names = collect($this->getJson('/api/vocabulary')->assertOk()->json('statuses'))->pluck('name');
        $this->assertTrue($names->contains('Granted') && $names->contains('Closed'));
    }

    public function test_rules_and_workflows_accept_five_character_service_codes(): void
    {
        Sanctum::actingAs($this->user('partner'));
        $this->postJson('/api/rules-editor/templates', ['jurisdiction' => 'IN', 'service_code' => 'TMINF', 'name' => 'Five', 'stages' => [['stage_name' => 'A'], ['stage_name' => 'B']]])->assertStatus(201);
    }

    public function test_a_firm_event_type_can_be_added_recorded_and_used_in_a_rule_and_cannot_be_removed_when_in_use(): void
    {
        $a = $this->aCase();
        Sanctum::actingAs($this->user('partner'));
        $res = $this->putJson('/api/rules-editor/event-types', ['custom' => [['label' => 'Client instructions received', 'offices' => ['KR']]]])->assertOk();
        $key = $res->json('custom.0.key');
        $this->assertSame('x_client_instructions_received', $key);
        $this->assertArrayHasKey($key, \App\Support\DocketRules::eventTypesFor('KR'));
        $this->assertArrayNotHasKey($key, \App\Support\DocketRules::eventTypesFor('IN'));
        $this->postJson('/api/projects/'.$a->id.'/docket/events', ['event_type' => $key, 'event_date' => '2026-01-05'])->assertSuccessful();
        $this->putJson('/api/rules-editor/event-types', ['custom' => []])->assertStatus(422);
        $this->putJson('/api/rules-editor/event-types', ['custom' => [['label' => 'Granted', 'key' => 'granted']]])->assertStatus(422);
    }

    public function test_stage_settings_drive_the_document_prompt_the_pending_wording_and_the_owner(): void
    {
        $a = $this->aCase();
        Sanctum::actingAs($this->user('partner'));
        $rows = $this->rows(['One', 'Two', 'Three', 'Four']);
        $rows[1]['requires_document'] = 'Forms';
        $rows[1]['pending_action'] = 'Awaiting drawings from the client';
        $rows[1]['owner'] = 'client';
        $rows[2]['requires_document'] = 'none';
        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'case', 'rows' => $rows])->assertOk();

        $docs = collect($this->getJson('/api/projects')->assertOk()->json('data'))->firstWhere('id', $a->id)['stage_docs'] ?? [];
        $this->assertSame('Forms', $docs['Two'] ?? null);
        $this->assertArrayNotHasKey('Three', $docs);
        $this->assertSame('Draft Document', \App\Support\StageRules::documentCategory('Claims Drafted', null));
        $this->assertNull(\App\Support\StageRules::documentCategory('Claims Drafted', ['requires_document' => 'none']));

        $a->update(['urgency' => 'Low']);
        $a->load(['stages' => fn ($q) => $q->where('status', 'In Progress')]);
        $item = app(\App\Services\ActionItemService::class)->mapProject($a);
        $this->assertSame('Awaiting drawings from the client', $item['pending_action']);
        $this->assertSame('client', $item['owner']);
    }

    public function test_next_services_can_be_added_changed_and_removed_and_branching_follows_them(): void
    {
        Sanctum::actingAs($this->user('partner'));
        $res = $this->postJson('/api/rules-editor/transitions', ['jurisdiction' => 'kr', 'from_service_code' => 'prv', 'to_service_code' => 'CPTX', 'required_event_type' => 'granted'])->assertStatus(201);
        $this->assertSame('KR', $res->json('jurisdiction'));
        $this->assertSame('CPTX', $res->json('to_service_code'));
        $this->postJson('/api/rules-editor/transitions', ['jurisdiction' => 'KR', 'from_service_code' => 'PRV', 'to_service_code' => 'CPTX'])->assertStatus(422);
        $this->postJson('/api/rules-editor/transitions', ['jurisdiction' => 'KR', 'from_service_code' => 'PRV', 'to_service_code' => 'PRV'])->assertStatus(422);
        $a = $this->aCase();
        $available = app(\App\Services\ServiceTransitionService::class)->available($a);
        $this->assertSame(['CPTX'], $available->pluck('to_service_code')->all());
        $this->assertFalse((bool) $available->first()['eligible']);
        $this->putJson('/api/rules-editor/transitions/'.$res->json('id'), ['jurisdiction' => 'KR', 'from_service_code' => 'PRV', 'to_service_code' => 'CPTX', 'is_active' => false])->assertOk();
        $this->assertCount(0, app(\App\Services\ServiceTransitionService::class)->available($a));
        $this->deleteJson('/api/rules-editor/transitions/'.$res->json('id'))->assertOk();
        Sanctum::actingAs($this->user('associate'));
        $this->getJson('/api/rules-editor/transitions')->assertOk();
        $this->deleteJson('/api/rules-editor/transitions/'.$res->json('id'))->assertForbidden();
    }

    public function test_lifecycle_box_assignments_are_shared_and_only_admins_change_them(): void
    {
        Sanctum::actingAs($this->user('associate'));
        $this->putJson('/api/lifecycle-node-codes', ['codes' => ['fer' => ['FER']]])->assertForbidden();
        Sanctum::actingAs($this->user('partner'));
        $this->putJson('/api/lifecycle-node-codes', ['codes' => ['fer' => ['fer', 'SER', 'FER']]])->assertOk()->assertJsonPath('codes.fer', ['FER', 'SER']);
        Sanctum::actingAs($this->user('associate'));
        $this->getJson('/api/lifecycle-node-codes')->assertOk()->assertJsonPath('codes.fer', ['FER', 'SER']);
        Sanctum::actingAs($this->user('super_admin'));
        $this->putJson('/api/lifecycle-node-codes', ['codes' => []])->assertOk();
        $this->assertSame([], $this->getJson('/api/lifecycle-node-codes')->json('codes'));
    }

    public function test_firm_statuses_can_be_added_used_and_marked_as_ending_a_case(): void
    {
        $a = $this->aCase();
        $b = $this->aCase();
        Sanctum::actingAs($this->user('partner'));
        $this->putJson('/api/rules-editor/statuses', ['custom' => [['name' => 'Awaiting client', 'finished' => false, 'colour' => 'amber'], ['name' => 'Under appeal', 'finished' => true, 'colour' => 'purple']]])->assertOk();
        $this->postJson('/api/projects/'.$a->id.'/stage', ['status' => 'Awaiting client'])->assertOk();
        $this->assertSame('Awaiting client', $a->fresh()->status);
        $this->assertTrue(\App\Support\CaseStatuses::isFinished('Under appeal'));
        $this->assertFalse(\App\Support\CaseStatuses::isFinished('Awaiting client'));
        $names = collect($this->getJson('/api/vocabulary')->json('statuses'))->pluck('name');
        $this->assertTrue($names->contains('Awaiting client') && $names->contains('Under appeal'));

        // a status that ends the case takes the case out of "all cases" stage changes
        $b->update(['status' => 'Under appeal']);
        $this->getJson('/api/projects/'.$a->id.'/stage-list')->assertOk()->assertJsonPath('cases', 1);

        $this->putJson('/api/rules-editor/statuses', ['custom' => [['name' => 'Under appeal', 'finished' => true, 'colour' => 'purple']]])->assertStatus(422);
        $this->putJson('/api/rules-editor/statuses', ['custom' => [['name' => 'Granted']]])->assertStatus(422);
    }

    public function test_a_firm_status_that_ends_the_case_leaves_it_alone_in_tracker_and_open_lists(): void
    {
        Sanctum::actingAs($this->user('partner'));
        $this->putJson('/api/rules-editor/statuses', ['custom' => [['name' => 'Under appeal', 'finished' => true, 'colour' => 'purple']]])->assertOk();
        $a = $this->aCase();
        $a->update(['status' => 'Under appeal']);
        $this->assertTrue(\App\Support\CaseStatuses::isFinished($a->fresh()->status));
        $this->getJson('/api/projects/stats')->assertOk();
    }

    public function test_a_stage_can_be_marked_as_needing_the_trademark_mark_image(): void
    {
        $a = $this->aCase();
        Sanctum::actingAs($this->user('partner'));
        $rows = $this->rows(['One', 'Two', 'Three', 'Four']);
        $rows[2]['requires_mark_image'] = true;
        $this->putJson('/api/projects/'.$a->id.'/stage-list', ['scope' => 'case', 'rows' => $rows])->assertOk();
        $this->assertTrue((bool) ($a->stages()->where('stage_name', 'Three')->first()->gate_criteria['requires_mark_image'] ?? false));
        $this->assertTrue((bool) collect($this->getJson('/api/projects/'.$a->id.'/stage-list')->assertOk()->json('stages'))->firstWhere('name', 'Three')['requires_mark_image']);
    }
}
