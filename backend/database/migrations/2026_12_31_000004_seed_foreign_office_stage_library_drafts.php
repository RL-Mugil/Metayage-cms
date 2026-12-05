<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Researched workflows for the foreign offices that have cases in the portal (docs/stage-library-2026-12-05.md).
 * Stored as DRAFTS: a super admin or partner approves each in Settings -> Rules & Workflows (a second person, as for
 * every workflow edit). A draft changes nothing until approved; once approved it replaces the "Other offices" workflow
 * for that office and service for new cases (existing cases are never moved automatically).
 *
 * Periods are written into a stage name only where the period was confirmed (PCT national-phase limits from WIPO's
 * time-limit table; CN/JP 3-year examination request from the EPO and JPO; Hong Kong 6+6 months from the Patents
 * Registry guidance). Everything else is left out so a rule change never makes a stage name wrong.
 */
return new class extends Migration
{
    private const VERSION = 'LIB-1';

    /** [name, project_status|null, events[]|null] */
    private function s(string $name, ?string $status = 'In Progress', ?array $events = null): array
    {
        return [$name, $status, $events];
    }

    private function entry(array $o): array
    {
        $x = [];
        $x[] = $this->s('Instructions, priority / PCT details and fee authority received', 'Open');
        $x[] = $this->s("Entry deadline verified ({$o['entry']})");
        $x[] = $this->s($o['agent'] ?? 'Local agent appointed and power of attorney collected');
        if (! empty($o['lang'])) {
            $x[] = $this->s("Translation into {$o['lang']} prepared");
        }
        $x[] = $this->s('Application, claims and forms prepared');
        $x[] = $this->s('Client approval of filing');
        $x[] = $this->s("Filed at {$o['office']}, fees paid", 'In Progress', ['national_phase_entered', 'application_filed']);
        $x[] = $this->s('Filing receipt and application number recorded');
        $x[] = $this->s('Formalities check and replies');

        return $x;
    }

    private function npv(array $o): array
    {
        $x = $this->entry($o);
        foreach ($o['middle'] as $m) {
            $x[] = $m;
        }
        $x[] = $this->s('Patent granted, certificate recorded', 'Granted', ['granted']);
        $x[] = $this->s('Annual fee schedule set (renewal service takes over)', 'Completed');

        return $x;
    }

    /** the usual examining-office middle: examination request, report, response, allowance, grant fee */
    private function examining(string $request, string $report = 'Examination report received and reported to the client', string $allow = 'Allowance / acceptance received', string $fee = 'Grant fee paid'): array
    {
        return [
            $this->s($request, 'In Progress', ['rfe_filed']),
            $this->s($report, 'In Progress', ['fer_received', 'search_report_received']),
            $this->s('Response and amendments filed', 'In Progress', ['response_filed']),
            $this->s($allow, 'In Progress', ['acceptance_received']),
            $this->s($fee, 'In Progress', ['grant_fee_paid']),
        ];
    }

    private function oar(string $office): array
    {
        return [
            $this->s("Action from {$office} received and response deadline docketed", 'Open', ['fer_received']),
            $this->s('Objections analysed'),
            $this->s('Response strategy agreed with the client'),
            $this->s('Amendments and arguments drafted'),
            $this->s('Internal review'),
            $this->s('Client approval'),
            $this->s('Response filed', 'In Progress', ['response_filed']),
            $this->s('Awaiting the office', 'On Hold'),
            $this->s('Decision / acceptance recorded', 'Completed', ['acceptance_received', 'granted']),
        ];
    }

    private function exr(string $office, string $period): array
    {
        return [
            $this->s("Instructions received and request deadline verified{$period}", 'Open'),
            $this->s('Client approval and fee authority'),
            $this->s("Examination request filed at {$office}, fee paid", 'In Progress', ['rfe_filed']),
            $this->s('Request recorded, examination awaited', 'Completed'),
        ];
    }

    private function library(): array
    {
        $offices = [
            'AU' => ['IP Australia', '31 months from priority', null, null, [
                $this->s('Examination requested', 'In Progress', ['rfe_filed']),
                $this->s('First examination report received', 'In Progress', ['fer_received']),
                $this->s('Response filed to put the application in order for acceptance', 'In Progress', ['response_filed']),
                $this->s('Acceptance advertised, 3-month opposition period monitored', 'In Progress', ['acceptance_received']),
                $this->s('Patent sealed', 'In Progress', ['grant_fee_paid']),
            ]],
            'CA' => ['CIPO', '30 months from priority', 'Canadian patent agent appointed (an agent is required)', null, $this->examining('Examination requested', "Examiner's report received and reported to the client", 'Notice of allowance received', 'Final fee paid')],
            'ZA' => ['CIPC', '31 months from priority', null, null, [
                $this->s('Formal examination (South Africa grants after formalities and search, without substantive examination)'),
                $this->s('Acceptance of the application', 'In Progress', ['acceptance_received']),
                $this->s('Grant published', 'In Progress', ['grant_fee_paid']),
            ]],
            'SG' => ['IPOS', '30 months from priority', 'Address for service in Singapore appointed', null, [
                $this->s('Search and / or examination requested', 'In Progress', ['rfe_filed']),
                $this->s('Search / examination report received', 'In Progress', ['fer_received', 'search_report_received']),
                $this->s('Response and amendments filed', 'In Progress', ['response_filed']),
                $this->s('Notice of eventual grant received', 'In Progress', ['acceptance_received']),
                $this->s('Grant fee paid', 'In Progress', ['grant_fee_paid']),
            ]],
            'GB' => ['UKIPO', '31 months from priority', null, null, [
                $this->s('Search requested', 'In Progress'),
                $this->s('Search report received', 'In Progress', ['search_report_received']),
                $this->s('Publication at 18 months monitored', 'In Progress', ['published']),
                $this->s('Substantive examination requested', 'In Progress', ['rfe_filed']),
                $this->s('Examination report received', 'In Progress', ['fer_received']),
                $this->s('Response and amendments filed within the compliance period', 'In Progress', ['response_filed']),
                $this->s('Notice of grant received', 'In Progress', ['acceptance_received']),
            ]],
            'ES' => ['OEPM', '30 months from priority', null, 'Spanish', [
                $this->s('Search report and written opinion received', 'In Progress', ['search_report_received']),
                $this->s('Publication monitored', 'In Progress', ['published']),
                $this->s('Substantive examination requested', 'In Progress', ['rfe_filed']),
                $this->s('Examination report received', 'In Progress', ['fer_received']),
                $this->s('Response and amendments filed', 'In Progress', ['response_filed']),
                $this->s('Grant decision received', 'In Progress', ['acceptance_received']),
            ]],
            'CN' => ['CNIPA', '30 months from priority, 32 months with the late-entry fee', 'Chinese patent agent appointed (an agent is required)', 'Chinese', [
                $this->s('Preliminary (formal) examination passed'),
                $this->s('Publication monitored', 'In Progress', ['published']),
                $this->s('Substantive examination requested (3 years from filing or entry)', 'In Progress', ['rfe_filed']),
                $this->s('First Office Action received', 'In Progress', ['fer_received']),
                $this->s('Response and amendments filed', 'In Progress', ['response_filed']),
                $this->s('Notice of grant and registration formalities received', 'In Progress', ['acceptance_received']),
                $this->s('Registration fee paid', 'In Progress', ['grant_fee_paid']),
            ]],
            'DE' => ['DPMA', '31 months from priority', null, 'German', [
                $this->s('Publication at 18 months monitored', 'In Progress', ['published']),
                $this->s('Examination requested', 'In Progress', ['rfe_filed']),
                $this->s('Examination report received', 'In Progress', ['fer_received']),
                $this->s('Response and amendments filed', 'In Progress', ['response_filed']),
                $this->s('Grant decision received', 'In Progress', ['acceptance_received']),
            ]],
            'KR' => ['KIPO', '31 months from priority', 'Korean patent attorney appointed', 'Korean', $this->examining('Examination requested', 'Office action received', 'Notice of allowance received', 'Registration fee paid')],
            'JP' => ['JPO', '30 months from priority', 'Japanese patent attorney appointed', 'Japanese', $this->examining('Examination requested (3 years from filing)', 'Notice of reasons for refusal received', 'Decision to grant received', 'First-year fees paid')],
        ];

        $out = [];
        foreach ($offices as $code => [$office, $entry, $agent, $lang, $middle]) {
            $o = ['office' => $office, 'entry' => $entry, 'agent' => $agent, 'lang' => $lang, 'middle' => $middle];
            $out[] = [$code, 'NPV', "{$code} national filing ({$office})", $this->npv($o)];
            if (! in_array($code, ['ZA'], true)) {
                $out[] = [$code, 'OAR', "{$code} office action response ({$office})", $this->oar($office)];
            }
        }
        foreach (['AU' => ['IP Australia', ''], 'CA' => ['CIPO', ''], 'CN' => ['CNIPA', ' (3 years from filing)'], 'DE' => ['DPMA', ''], 'GB' => ['UKIPO', ''], 'JP' => ['JPO', ' (3 years from filing)'], 'KR' => ['KIPO', ''], 'ES' => ['OEPM', '']] as $code => [$office, $period]) {
            $out[] = [$code, 'EXR', "{$code} examination request ({$office})", $this->exr($office, $period)];
        }

        // Hong Kong: two requests, each within 6 months (Patents Registry guidance).
        $out[] = ['HK', 'NPV', 'HK standard patent (HKIPD)', [
            $this->s('Instructions received, route chosen (designated CN / EP / UK application)', 'Open'),
            $this->s('Local agent appointed and power of attorney collected'),
            $this->s('Request to record prepared (6 months from publication of the designated application)'),
            $this->s('Client approval'),
            $this->s('Request to record filed, fee paid', 'In Progress', ['application_filed']),
            $this->s('Recording published'),
            $this->s('Request for registration and grant filed (6 months from grant or from the recording publication, whichever is later)'),
            $this->s('Standard patent granted', 'Granted', ['granted']),
            $this->s('Annual fee schedule set (renewal service takes over)', 'Completed'),
        ]];

        // NL, CH, FR: national validation of a granted European patent.
        foreach (['NL' => 'RVO Netherlands', 'CH' => 'IGE / IPI', 'FR' => 'INPI'] as $code => $office) {
            $out[] = [$code, 'NPV', "{$code} validation of the European patent ({$office})", [
                $this->s('Instructions received, European grant noted', 'Open'),
                $this->s('Validation deadline verified (3 months from the grant mention in the European Patent Bulletin)'),
                $this->s('Local representative appointed if required'),
                $this->s('Translation prepared if required'),
                $this->s('Client approval'),
                $this->s("Validation filed at {$office}, fees paid", 'In Progress', ['national_phase_entered']),
                $this->s('Validation recorded', 'Granted', ['granted']),
                $this->s('Annual fee schedule set (renewal service takes over)', 'Completed'),
            ]];
        }

        // AU divisional and convention filings.
        $out[] = ['AU', 'DIV', 'AU divisional application (IP Australia)', [
            $this->s('Parent identified and right to divide checked', 'Open'),
            $this->s('Divisional claims prepared'),
            $this->s('Client approval'),
            $this->s('Divisional filed before the parent is accepted', 'In Progress', ['application_filed']),
            $this->s('Examination requested', 'In Progress', ['rfe_filed']),
            $this->s('Examination report received', 'In Progress', ['fer_received']),
            $this->s('Response filed', 'In Progress', ['response_filed']),
            $this->s('Acceptance advertised', 'In Progress', ['acceptance_received']),
            $this->s('Patent granted', 'Granted', ['granted']),
        ]];
        $out[] = ['AU', 'CVP', 'AU convention filing (IP Australia)', [
            $this->s('Priority documents received and priority date verified (12 months)', 'Open'),
            $this->s('Application, claims and forms prepared'),
            $this->s('Client approval'),
            $this->s('Filed claiming priority', 'In Progress', ['application_filed']),
            $this->s('Examination requested', 'In Progress', ['rfe_filed']),
            $this->s('Examination report received', 'In Progress', ['fer_received']),
            $this->s('Response filed', 'In Progress', ['response_filed']),
            $this->s('Acceptance advertised', 'In Progress', ['acceptance_received']),
            $this->s('Patent granted', 'Granted', ['granted']),
        ]];

        // PCT at WIPO.
        $out[] = ['WO', 'PCT', 'PCT international application (WIPO)', [
            $this->s('Instructions received, priority date verified (12 months)', 'Open'),
            $this->s('International application prepared'),
            $this->s('Receiving Office chosen'),
            $this->s('Client approval'),
            $this->s('Filed, international filing date and number recorded', 'In Progress', ['pct_filed']),
            $this->s('Transmittal, search and international fees paid'),
            $this->s('Formalities check by the Receiving Office'),
            $this->s('International Search Report and Written Opinion received', 'In Progress', ['search_report_received']),
            $this->s('Client advised on the search report'),
            $this->s('Article 19 amendments and Chapter II demand decided'),
            $this->s('International publication at 18 months monitored', 'In Progress', ['published']),
            $this->s('National phase entries and deadlines docketed (30 or 31 months, by office)'),
            $this->s('Closed, national phase service opened', 'Completed'),
        ]];

        return $out;
    }

    public function up(): void
    {
        foreach ($this->library() as [$office, $service, $name, $stages]) {
            if (DB::table('jurisdiction_lifecycle_templates')->where(['jurisdiction' => $office, 'service_code' => $service, 'version' => self::VERSION])->exists()) {
                continue;
            }
            $id = DB::table('jurisdiction_lifecycle_templates')->insertGetId([
                'jurisdiction' => $office, 'service_code' => $service, 'name' => $name, 'version' => self::VERSION,
                'effective_from' => '2026-12-05', 'is_active' => false,
                'notes' => 'Draft from docs/stage-library-2026-12-05.md. Review, then approve (a second person) to replace the "Other offices" workflow for new cases.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (array_values($stages) as $i => [$stage, $status, $events]) {
                DB::table('jurisdiction_lifecycle_stages')->insert([
                    'jurisdiction_lifecycle_template_id' => $id,
                    'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                    'stage_name' => $stage, 'sequence_order' => $i, 'target_duration_days' => 15,
                    'gate_criteria' => json_encode(array_filter(['project_status' => $status, 'advances_on_event_types' => $events ?: null])),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('jurisdiction_lifecycle_templates')->where(['version' => self::VERSION, 'is_active' => false])->pluck('id');
        DB::table('jurisdiction_lifecycle_stages')->whereIn('jurisdiction_lifecycle_template_id', $ids)->delete();
        DB::table('jurisdiction_lifecycle_templates')->whereIn('id', $ids)->delete();
    }
};
