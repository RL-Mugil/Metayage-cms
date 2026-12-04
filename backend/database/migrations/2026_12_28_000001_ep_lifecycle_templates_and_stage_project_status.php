<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 1. Narrows the 2026.6 foreign-office templates: a complete-filing list (CPT) and the renewal lists (RNF, REN) per office.
 *    Any-service ('*') templates would have replaced the existing lists of search, opinion and other services, and the
 *    any-office fallback could have caught unknown Indian codes, so both are removed.
 * 2. EP lifecycle per service code, from the EPO grant-process chart. Each stage carries gate_criteria:
 *    advances_on_event_types (a docket event proves the stage) and project_status (the status the project takes while
 *    the stage is the active one; see ProjectStatusSync).
 * 3. The generic foreign list gets the same project_status mapping (also on existing foreign cases' stages).
 * 4. New service codes LIM and TPO; EP added to the offices of the EP service codes.
 */
return new class extends Migration
{
    private const VERSION = '2026.7';

    private const OFFICES = ['AE', 'ZA', 'DZ', 'EA', 'AU', 'CA', 'NZ', 'SG', 'KR', 'CN', 'RU', 'KW', 'SA', 'ID', 'VN', 'LA', 'HK', 'GB', 'ES', 'UP', 'DE', 'FR', 'NL', 'CH', 'JP'];

    private const GENERIC = [
        'Matter Created', 'Inventor Disclosure Reviewed', 'Claims Drafted', 'Claims Shared with Client', 'Claims Approved by Client',
        'Specification Drafting Started', 'Draft Completed', 'Internal Review', 'Corrections Incorporated', 'Partner Review',
        'Draft Shared with Client', 'Client Feedback Received', 'Revised Draft Completed', 'Forms Prepared (Form 1, 2, 3)',
        'Government Fees Paid', 'Filed with IPO', 'Completed — Awaiting Publication',
    ];

    /** @return array<int,array{0:string,1:string,2?:array<int,string>}> [stage name, project status, events] */
    private function genericStages(): array
    {
        $out = [];
        foreach (self::GENERIC as $i => $name) {
            $out[] = [$name, $i === 0 ? 'Open' : ($i === count(self::GENERIC) - 1 ? 'Completed' : 'In Progress'), $name === 'Filed with IPO' ? ['application_filed'] : []];
        }

        return $out;
    }

    /** EP service code => [template name, stages]. */
    private function ep(): array
    {
        return [
            'CPT' => ['EP filing and formalities', [
                ['Instructions and fee authority', 'Open'], ['Documents and translation prepared', 'In Progress'],
                ['Filed, filing and search fees paid', 'In Progress', ['application_filed']], ['Formalities examination at EPO', 'On Hold'],
                ['Deficiency reply / loss-of-rights check', 'In Progress'], ['Filing confirmed', 'Completed'],
            ]],
            'NPE' => ['Euro-PCT regional phase entry (Rule 159)', [
                ['Instructions and fee authority', 'Open'], ['Rule 159 documents and translation prepared', 'In Progress'],
                ['Regional phase entered, fees paid', 'In Progress', ['national_phase_entered']], ['Formalities / supplementary search', 'On Hold'], ['Regional phase confirmed', 'Completed'],
            ]],
            'EXR' => ['EP search report, publication and examination request', [
                ['Search report and written opinion received', 'In Progress', ['search_report_received']], ['Analysed, client advised', 'In Progress'],
                ['Awaiting client instructions', 'On Hold'], ['Reply / amendments filed', 'In Progress', ['response_filed']],
                ['Examination requested, fee paid', 'In Progress', ['rfe_filed']], ['Publication at 18 months monitored', 'On Hold', ['published']], ['Closed', 'Completed'],
            ]],
            'FER' => ['EP substantive examination response', $this->exam('fer_received')],
            'SER' => ['EP substantive examination response', $this->exam('ser_received')],
            'TER' => ['EP substantive examination response', $this->exam('ter_received')],
            'AMD' => ['EP voluntary amendments', [
                ['Instructions', 'Open'], ['Amendments drafted', 'In Progress'], ['Attorney review', 'In Progress'], ['Client approval', 'On Hold'],
                ['Amendments filed', 'In Progress', ['response_filed']], ['Closed', 'Completed'],
            ]],
            'HRG' => ['EP oral proceedings', [
                ['Summons docketed', 'In Progress', ['hearing_notice']], ['Written submissions prepared', 'In Progress'], ['Attorney review', 'In Progress'],
                ['Client approval', 'On Hold'], ['Submissions filed', 'In Progress'], ['Proceedings attended', 'In Progress', ['hearing_held']], ['Decision awaited', 'On Hold'],
            ]],
            'GRT' => ['EP grant', [
                ['Intention to grant received', 'In Progress', ['acceptance_received']], ['Text and claims checked with client', 'In Progress'], ['Client approval of text', 'On Hold'],
                ['Grant and printing fees, claim translations filed', 'In Progress', ['grant_fee_paid']], ['Decision to grant awaited', 'On Hold'],
                ['Patent granted, specification published', 'Granted', ['granted']], ['Opposition period (9 months) monitored', 'Granted'],
            ]],
            'LAP' => ['EP loss of rights: further processing / refusal', [
                ['Loss of rights or refusal received', 'In Progress', ['deemed_withdrawn']], ['Remedy chosen (further processing, re-establishment, appeal)', 'In Progress'],
                ['Request and fee filed', 'In Progress'], ['Decision awaited', 'On Hold'], ['Outcome recorded', 'Completed'],
            ]],
            'REI' => ['EP re-establishment of rights', [
                ['Loss of rights docketed', 'In Progress', ['deemed_withdrawn']], ['Request and evidence prepared', 'In Progress'], ['Request and fee filed', 'In Progress'],
                ['Decision awaited', 'On Hold'], ['Outcome recorded', 'Completed'],
            ]],
            'APL' => ['EP appeal (applicant)', $this->appeal()],
            'APR' => ['EP appeal (reply)', $this->appeal()],
            'POG' => ['EP opposition (we oppose)', $this->opposition('Opposition drafted')],
            'POR' => ['EP opposition (client\'s patent opposed)', $this->opposition('Response with auxiliary requests drafted')],
            'LIM' => ['EP limitation or revocation (Art. 105a)', [
                ['Instructions', 'Open'], ['Request prepared', 'In Progress'], ['Request and fee filed', 'In Progress'], ['Decision awaited', 'On Hold'], ['Patent limited / revoked', 'Completed'],
            ]],
            'TPO' => ['EP third-party observations (Art. 115)', [
                ['Observations received or prepared', 'Open'], ['Analysed', 'In Progress'], ['Client advised', 'In Progress'], ['Filed / answered', 'Completed'],
            ]],
            'WTH' => ['EP withdrawal', [['Instruction', 'Open'], ['Withdrawal filed', 'In Progress'], ['Confirmed', 'Abandoned']]],
        ];
    }

    private function exam(string $event): array
    {
        return [
            ['Communication docketed', 'In Progress', [$event]], ['Objections analysed', 'In Progress'], ['Amendments and arguments drafted', 'In Progress'],
            ['Attorney review', 'In Progress'], ['Client approval', 'On Hold'], ['Response filed', 'In Progress', ['response_filed']], ['Awaiting EPO', 'On Hold'], ['Closed', 'Completed'],
        ];
    }

    private function appeal(): array
    {
        return [
            ['Decision received', 'Open'], ['Strategy advised', 'In Progress'], ['Notice of appeal and fee filed', 'In Progress', ['appeal_filed']],
            ['Statement of grounds', 'In Progress'], ['Board proceedings', 'On Hold'], ['Decision recorded', 'Completed'],
        ];
    }

    private function opposition(string $drafted): array
    {
        return [
            ['Notice of opposition filed / received', 'In Progress', ['opposition_filed']], ['Grounds analysed', 'In Progress'], [$drafted, 'In Progress'],
            ['Attorney review', 'In Progress'], ['Client approval', 'On Hold'], ['Filed', 'In Progress', ['response_filed']], ['Proceedings', 'On Hold'],
            ['Decision recorded', 'Completed', ['opposition_decision']],
        ];
    }

    private function renewal(): array
    {
        return [['Reminder sent', 'Open'], ['Client authority received', 'On Hold'], ['Renewal fee paid', 'In Progress', ['renewal_fee_paid']], ['Receipt filed', 'Completed']];
    }

    private function create(string $office, string $service, string $name, array $stages): void
    {
        if (DB::table('jurisdiction_lifecycle_templates')->where('jurisdiction', $office)->where('service_code', $service)->where('is_active', true)->exists()) {
            return;
        }
        $id = DB::table('jurisdiction_lifecycle_templates')->insertGetId([
            'jurisdiction' => $office, 'service_code' => $service, 'name' => $name, 'version' => self::VERSION,
            'effective_from' => '2026-01-01', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($stages as $i => $s) {
            DB::table('jurisdiction_lifecycle_stages')->insert([
                'jurisdiction_lifecycle_template_id' => $id, 'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'stage_name' => $s[0],
                'sequence_order' => $i, 'target_duration_days' => 0,
                'gate_criteria' => json_encode(array_filter(['project_status' => $s[1], 'advances_on_event_types' => $s[2] ?? null])),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function up(): void
    {
        // 1. remove the over-broad 2026.6 templates (never one a case is using)
        $used = DB::table('projects')->whereNotNull('jurisdiction_lifecycle_template_id')->pluck('jurisdiction_lifecycle_template_id')->all();
        $broad = DB::table('jurisdiction_lifecycle_templates')->where('version', '2026.6')->where(fn ($q) => $q->where('service_code', '*')->orWhere('jurisdiction', '*'))
            ->whereNotIn('id', $used)->pluck('id');
        DB::table('jurisdiction_lifecycle_stages')->whereIn('jurisdiction_lifecycle_template_id', $broad)->delete();
        DB::table('jurisdiction_lifecycle_templates')->whereIn('id', $broad)->delete();

        // renewal lists for the new status mapping and the generic complete-filing list per foreign office
        foreach (self::OFFICES as $office) {
            $this->create($office, 'CPT', "{$office} complete filing (generic)", $this->genericStages());
        }
        foreach (array_merge(self::OFFICES, ['EP']) as $office) {
            foreach (['RNF', 'REN'] as $code) {
                $this->create($office, $code, "{$office} renewal fee service", $this->renewal());
            }
        }
        foreach ($this->ep() as $code => [$name, $stages]) {
            $this->create('EP', $code, $name, $stages);
        }

        // 3. the generic list's status mapping on existing foreign cases (stages that have none yet)
        $map = [];
        foreach ($this->genericStages() as $s) {
            $map[$s[0]] = $s[1];
        }
        DB::table('project_stages')->join('projects', 'projects.id', '=', 'project_stages.project_id')
            ->whereNotIn('projects.patent_office_code', ['IN', 'US'])->whereIn('project_stages.stage_name', array_keys($map))
            ->select('project_stages.id', 'project_stages.stage_name', 'project_stages.gate_criteria')->orderBy('project_stages.id')
            ->chunk(500, function ($rows) use ($map) {
                foreach ($rows as $r) {
                    $g = json_decode((string) $r->gate_criteria, true) ?: [];
                    if (! isset($g['project_status'])) {
                        $g['project_status'] = $map[$r->stage_name];
                        DB::table('project_stages')->where('id', $r->id)->update(['gate_criteria' => json_encode($g)]);
                    }
                }
            });

        // 4. service codes
        $row = DB::table('system_settings')->where('key', 'dropdown_service_codes')->first();
        if ($row) {
            $codes = json_decode($row->value, true) ?: [];
            $have = array_column($codes, 'code');
            foreach (['LIM' => 'LIM – Limitation / Revocation Request (EP, Art. 105a)', 'TPO' => 'TPO – Third-Party Observations (EP, Art. 115)'] as $c => $label) {
                if (! in_array($c, $have, true)) {
                    $codes[] = ['code' => $c, 'label' => $label, 'countries' => ['EP']];
                }
            }
            foreach ($codes as &$item) {
                if (in_array($item['code'], array_merge(array_keys($this->ep()), ['RNF', 'REN', 'NPV', 'PRV', 'DIV']), true) && ! empty($item['countries']) && ! in_array('EP', $item['countries'], true)) {
                    $item['countries'][] = 'EP';
                }
            }
            unset($item);
            DB::table('system_settings')->where('key', 'dropdown_service_codes')->update(['value' => json_encode($codes), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $used = DB::table('projects')->whereNotNull('jurisdiction_lifecycle_template_id')->pluck('jurisdiction_lifecycle_template_id')->all();
        $ids = DB::table('jurisdiction_lifecycle_templates')->where('version', self::VERSION)->whereNotIn('id', $used)->pluck('id');
        DB::table('jurisdiction_lifecycle_stages')->whereIn('jurisdiction_lifecycle_template_id', $ids)->delete();
        DB::table('jurisdiction_lifecycle_templates')->whereIn('id', $ids)->delete();
    }
};
