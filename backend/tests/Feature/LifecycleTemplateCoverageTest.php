<?php

namespace Tests\Feature;

use App\Services\JurisdictionLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Coverage-regression guard: every India/US service code
 * the old built-in stage lists understood must also resolve a
 * DB-driven JurisdictionLifecycleTemplate, now that
 * ProjectController::createProjectWithCodes() prefers the DB-driven system
 * and only falls back to the hardcoded list when no template matches. If a
 * future service code is added to one list without the other, project
 * creation for it silently regresses to the legacy stage list — this test
 * catches that before it ships.
 */
class LifecycleTemplateCoverageTest extends TestCase
{
    use RefreshDatabase;

    public const IN_SERVICE_CODES = [
        'PRV', 'CPT', 'CPD', 'FER', 'SER', 'TER', 'HRG', 'RNF',
        'PAS', 'SRH', 'PAT', 'FTO', 'CPE', 'CVP', 'PCT', 'NAP', 'NPE', 'NAF', 'NPA',
        'DVA', 'PAD', '9EP', '98A', '18F', '18A', 'GRT', 'RPO', 'ABN', 'PGO', 'WDR',
        'OPP', '27F', 'ROA', 'ERH', '24F',
    ];

    public const US_SERVICE_CODES = [
        'PRV', 'NPV', 'NPD', 'NPP', 'NPS', 'CNS', 'DIV', 'CIP', 'OAR', 'AFT', 'RCE',
        'APP', 'ISF', 'M35', 'M75', 'M15', 'REI', 'XPR', 'REV', 'IPR', 'PGR',
        // The firm's own codes on US cases (2026_11_27_000002).
        'PRD', 'PIA', 'NPE', 'CON', 'FMP', 'IDS', 'TRC', 'RRT', 'NFO', 'FOA', 'QOA', 'EXI', 'APL', 'NOA', 'MFE', 'REN', 'PGV',
    ];

    public function test_every_india_service_code_resolves_a_lifecycle_template(): void
    {
        $service = app(JurisdictionLifecycleService::class);
        foreach (self::IN_SERVICE_CODES as $code) {
            try {
                $template = $service->resolve('IN', $code);
            } catch (ValidationException $e) {
                $this->fail("No IN lifecycle template resolves for service code {$code}: ".$e->getMessage());
            }
            $this->assertNotEmpty($template->stages, "IN template for {$code} has no stages.");
        }
    }

    public function test_every_us_service_code_resolves_a_lifecycle_template(): void
    {
        $service = app(JurisdictionLifecycleService::class);
        foreach (self::US_SERVICE_CODES as $code) {
            try {
                $template = $service->resolve('US', $code);
            } catch (ValidationException $e) {
                $this->fail("No US lifecycle template resolves for service code {$code}: ".$e->getMessage());
            }
            $this->assertNotEmpty($template->stages, "US template for {$code} has no stages.");
        }
    }

    public function test_offices_without_their_own_workflow_get_exactly_the_old_built_in_lists(): void
    {
        $service = app(JurisdictionLifecycleService::class);
        $legacy = require database_path('data/legacy_stage_lists.php');

        foreach ($legacy['patent'] as $code => $names) {
            // AU has no workflow of its own for these (it only has CPT, REN and RNF), so the "Other offices" one applies.
            if (in_array($code, ['CPT'], true)) {
                continue;
            }
            $template = $service->resolve('AU', $code);
            $this->assertSame('*', $template->jurisdiction, "AU {$code} should use the Other-offices workflow.");
            $this->assertSame($names, $template->stages->pluck('stage_name')->all(), "AU {$code} stage list differs from the old built-in list.");
        }
        foreach ($legacy['trademark'] as $code => [$name, $names]) {
            $this->assertSame($names, $service->resolve('AU', $code)->stages->pluck('stage_name')->all(), "AU {$code} trademark list differs.");
        }
        // any service nobody listed: the generic default
        $this->assertSame($legacy['default'], $service->resolve('CA', 'NPV')->stages->pluck('stage_name')->all());
        $this->assertSame($legacy['default'], $service->resolve('KR', 'ZZZ')->stages->pluck('stage_name')->all());
    }

    public function test_an_office_workflow_always_wins_over_the_other_offices_one(): void
    {
        $service = app(JurisdictionLifecycleService::class);
        $this->assertSame('IN', $service->resolve('IN', 'CVP')->jurisdiction);
        $this->assertSame('US', $service->resolve('US', 'PRV')->jurisdiction);
        $this->assertSame('EP', $service->resolve('EP', 'CVP')->jurisdiction); // EP's own "any service" workflow, as before
    }

    public function test_an_existing_case_is_never_moved_onto_an_other_offices_workflow(): void
    {
        $client = \App\Models\Client::create(['client_code' => '941M', 'client_type' => 'organization', 'legal_name' => 'X', 'company_name' => 'X', 'nationality' => 'India', 'status' => 'Active']);
        $project = \App\Models\Project::create(['client_id' => $client->id, 'project_name' => 'T', 'project_code' => 'PRJ-2026-98001', 'docket_number' => '941M001AUCVP',
            'project_type' => 'Patent', 'service_code' => 'CVP', 'patent_office_code' => 'AU', 'status' => 'Open']);
        $this->assertNull(app(\App\Services\LifecycleReapplyService::class)->plan($project));
    }

    public function test_researched_foreign_office_workflows_are_drafts_until_approved(): void
    {
        $drafts = \App\Models\JurisdictionLifecycleTemplate::whereIn('version', ['LIB-1', 'LIB-2', 'LIB-3', 'LIB-4', 'LIB-5', 'LIB-6', 'LIB-7', 'LIB-8', 'LIB-9', 'LIB-10', 'LIB-11', 'LIB-12', 'LIB-13'])->with('stages')->get();
        $this->assertGreaterThan(250, $drafts->count());
        $events = array_keys(\App\Support\DocketRules::allEventTypes());
        foreach ($drafts as $t) {
            $this->assertFalse($t->is_active, "{$t->jurisdiction} {$t->service_code} must be a draft.");
            $this->assertGreaterThanOrEqual(4, $t->stages->count());
            foreach ($t->stages as $s) {
                $this->assertLessThanOrEqual(255, mb_strlen($s->stage_name));
                foreach ($s->gate_criteria['advances_on_event_types'] ?? [] as $e) {
                    $this->assertContains($e, $events, "Unknown docket event {$e} in {$t->jurisdiction} {$t->service_code}.");
                }
            }
        }
        // a draft changes nothing: cases still resolve the Other-offices workflow
        $this->assertSame('*', app(JurisdictionLifecycleService::class)->resolve('CA', 'NPV')->jurisdiction);
    }
}
