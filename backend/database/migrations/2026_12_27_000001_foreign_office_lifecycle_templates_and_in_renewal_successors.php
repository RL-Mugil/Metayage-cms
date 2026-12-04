<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Foreign offices had no lifecycle template, so a renewal engagement (RNF/REN) or any other successor service could
 * not be created for AE, ZA, DZ, EA and the other offices the firm files in ("No approved lifecycle template ...").
 * Every such office now has: a generic list (the same stage list foreign cases already use, "Filed with IPO" meaning
 * filed at that country's office) and the year-by-year renewal list for RNF and REN. A jurisdiction '*' template is
 * the fallback for any office added later (JurisdictionLifecycleService::resolve).
 *
 * India: an Indian patent is often granted straight after the complete filing, with no examination report or hearing,
 * so a renewal service must be allowed after CPT (and the other filing services) once the application is Granted.
 * Only service codes that already have transition rules are given the new rule: a code with none is unrestricted and
 * must stay so.
 */
return new class extends Migration
{
    private const VERSION = '2026.6';

    private const OFFICES = ['AE', 'ZA', 'DZ', 'EA', 'AU', 'CA', 'NZ', 'SG', 'KR', 'CN', 'RU', 'KW', 'SA', 'ID', 'VN', 'LA', 'HK', 'GB', 'ES', 'UP', 'DE', 'FR', 'NL', 'CH', 'JP', 'EP', '*'];

    private const GENERIC = [
        'Matter Created', 'Inventor Disclosure Reviewed', 'Claims Drafted', 'Claims Shared with Client', 'Claims Approved by Client',
        'Specification Drafting Started', 'Draft Completed', 'Internal Review', 'Corrections Incorporated', 'Partner Review',
        'Draft Shared with Client', 'Client Feedback Received', 'Revised Draft Completed', 'Forms Prepared (Form 1, 2, 3)',
        'Government Fees Paid', 'Filed with IPO', 'Completed — Awaiting Publication',
    ];

    private function renewalStages(): array
    {
        $stages = ['Not renewed'];
        for ($year = 3; $year <= 20; $year++) {
            $suffix = ($year % 100 >= 11 && $year % 100 <= 13) ? 'th' : match ($year % 10) {
                1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th',
            };
            $stages[] = "Renewed till {$year}{$suffix} year";
        }

        return $stages;
    }

    private function template(string $office, string $service, string $name, array $stages): void
    {
        $exists = DB::table('jurisdiction_lifecycle_templates')->where('jurisdiction', $office)->where('service_code', $service)->where('is_active', true)->exists();
        if ($exists) {
            return;
        }
        $id = DB::table('jurisdiction_lifecycle_templates')->insertGetId([
            'jurisdiction' => $office, 'service_code' => $service, 'name' => $name, 'version' => self::VERSION,
            'effective_from' => '2026-01-01', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($stages as $i => $stage) {
            DB::table('jurisdiction_lifecycle_stages')->insert([
                'jurisdiction_lifecycle_template_id' => $id, 'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                'stage_name' => $stage, 'sequence_order' => $i, 'target_duration_days' => 0, 'gate_criteria' => json_encode([]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function up(): void
    {
        foreach (self::OFFICES as $office) {
            $label = $office === '*' ? 'Any other office' : $office;
            $this->template($office, '*', "{$label} patent service (generic)", self::GENERIC);
            $this->template($office, 'RNF', "{$label} renewal fee service", $this->renewalStages());
            $this->template($office, 'REN', "{$label} renewal fee service", $this->renewalStages());
        }

        $withRules = DB::table('service_transition_rules')->where('jurisdiction', 'IN')->where('is_active', true)->distinct()->pluck('from_service_code')->all();
        foreach (['CPT', 'CPD', 'CNV', 'NPA', 'NPE', 'DIV', 'EXR', 'AMD', 'OBJ', 'CAR', 'PBL', 'GRT'] as $from) {
            if (! in_array($from, $withRules, true)) {
                continue;
            }
            DB::table('service_transition_rules')->insertOrIgnore([
                'jurisdiction' => 'IN', 'from_service_code' => $from, 'to_service_code' => 'RNF', 'required_event_type' => null,
                'required_application_status' => 'Granted', 'description' => 'Start renewal service once the patent is granted (a patent can be granted straight after filing).',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('jurisdiction_lifecycle_templates')->where('version', self::VERSION)->whereIn('jurisdiction', self::OFFICES)->pluck('id');
        $used = DB::table('projects')->whereIn('jurisdiction_lifecycle_template_id', $ids)->pluck('jurisdiction_lifecycle_template_id')->all();
        DB::table('jurisdiction_lifecycle_templates')->whereIn('id', $ids)->whereNotIn('id', $used)->delete();
        DB::table('service_transition_rules')->where('jurisdiction', 'IN')->where('to_service_code', 'RNF')
            ->whereIn('from_service_code', ['CPT', 'CPD', 'CNV', 'NPA', 'NPE', 'DIV', 'EXR', 'AMD', 'OBJ', 'CAR', 'PBL', 'GRT'])
            ->where('description', 'like', 'Start renewal service once the patent is granted (a patent%')->delete();
    }
};
