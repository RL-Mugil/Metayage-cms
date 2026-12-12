<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Draft workflows for the offices where the firm holds cases and the codes actually used there: convention filing (CVP) and
 * divisional (DIV) for CA, ZA, SG, GB, ES, CN, DE, KR and JP; appeal (APL) and appeal response (APR) for Hong Kong; and the
 * unitary patent (UP), which is a request for unitary effect after the European patent is granted. Stored inactive like
 * 2026_12_31_000004: a second super admin or partner approves each.
 *
 * Periods written into stage names: priority 12 months (Paris Convention) and, for the unitary patent, one month from the
 * mention of the European grant (UPC rules, an attorney must confirm). Examination-request periods, divisional timing and
 * appeal periods are left out.
 */
return new class extends Migration
{
    private const VERSION = 'LIB-13';

    private function s(string $name, ?string $status = 'In Progress', ?array $events = null): array
    {
        return [$name, $status, $events];
    }

    private function library(): array
    {
        // code => [office, translation language|null, agent stage|null, examines substantively]
        $offices = [
            'CA' => ['CIPO', null, 'Canadian patent agent appointed (an agent is required)', true],
            'ZA' => ['CIPC', null, null, false],
            'SG' => ['IPOS', null, 'Address for service in Singapore appointed', true],
            'GB' => ['UKIPO', null, null, true],
            'ES' => ['OEPM', 'Spanish', null, true],
            'CN' => ['CNIPA', 'Chinese', 'Chinese patent agent appointed (an agent is required)', true],
            'DE' => ['DPMA', 'German', null, true],
            'KR' => ['KIPO', 'Korean', 'Korean patent attorney appointed', true],
            'JP' => ['JPO', 'Japanese', 'Japanese patent attorney appointed', true],
        ];

        $out = [];
        foreach ($offices as $code => [$office, $lang, $agent, $examines]) {
            $tail = $examines
                ? [
                    $this->s('Publication monitored', 'In Progress', ['published']),
                    $this->s('Examination requested', 'In Progress', ['rfe_filed']),
                    $this->s('Examination report received and reported to the client', 'In Progress', ['fer_received', 'search_report_received']),
                    $this->s('Response and amendments filed', 'In Progress', ['response_filed']),
                    $this->s('Allowance / acceptance received', 'In Progress', ['acceptance_received']),
                    $this->s('Grant fee paid', 'In Progress', ['grant_fee_paid']),
                ]
                : [
                    $this->s('Formal examination and acceptance of the application', 'In Progress', ['acceptance_received']),
                    $this->s('Grant published', 'In Progress', ['grant_fee_paid']),
                ];
            $end = [
                $this->s('Patent granted, certificate recorded', 'Granted', ['granted']),
                $this->s('Annual fee schedule set (renewal service takes over)', 'Completed'),
            ];

            $cvp = [$this->s('Priority documents received and priority date verified (12 months)', 'Open')];
            if ($agent) {
                $cvp[] = $this->s($agent);
            }
            if ($lang) {
                $cvp[] = $this->s("Translation into {$lang} prepared");
            }
            array_push($cvp,
                $this->s('Application, claims and forms prepared'),
                $this->s('Client approval of filing'),
                $this->s("Filed at {$office} claiming priority, fees paid", 'In Progress', ['application_filed']),
                $this->s('Filing receipt and application number recorded'),
                $this->s('Formalities check and replies'),
                ...$tail,
                ...$end,
            );
            $out[] = [$code, 'CVP', "{$code} convention filing ({$office})", $cvp];

            $div = [$this->s('Parent application identified and right to divide checked', 'Open')];
            if ($agent) {
                $div[] = $this->s($agent);
            }
            if ($lang) {
                $div[] = $this->s("Translation into {$lang} prepared");
            }
            array_push($div,
                $this->s('Divisional claims prepared'),
                $this->s('Client approval'),
                $this->s("Divisional filed at {$office}, fees paid", 'In Progress', ['application_filed']),
                $this->s('Filing receipt and application number recorded'),
                ...$tail,
                ...$end,
            );
            $out[] = [$code, 'DIV', "{$code} divisional application ({$office})", $div];
        }

        $body = 'Court of First Instance (appeal from the Registrar decision)';
        $out[] = ['HK', 'APL', "HK appeal ({$body})", [
            $this->s('Registrar decision received and appeal deadline docketed', 'Open', ['refused']),
            $this->s('Grounds analysed and options advised to the client'),
            $this->s("Client instructions and fee authority for the appeal ({$body})"),
            $this->s('Appeal papers drafted'),
            $this->s('Internal review'),
            $this->s('Client approval'),
            $this->s('Appeal filed, fees paid', 'In Progress', ['appeal_filed']),
            $this->s('Further submissions and evidence filed', 'In Progress', ['response_filed']),
            $this->s('Hearing attended if one is held', 'In Progress', ['hearing_held']),
            $this->s('Decision awaited', 'On Hold'),
            $this->s('Decision received and client advised', 'Completed', ['granted', 'refused']),
        ]];
        $out[] = ['HK', 'APR', "HK appeal response ({$body})", [
            $this->s('Appeal papers received and response deadline docketed', 'Open', ['appeal_filed']),
            $this->s('Grounds of appeal analysed'),
            $this->s('Response strategy agreed with the client'),
            $this->s('Response and evidence drafted'),
            $this->s('Internal review'),
            $this->s('Client approval'),
            $this->s('Response filed', 'In Progress', ['response_filed']),
            $this->s('Hearing attended if one is held', 'In Progress', ['hearing_held']),
            $this->s('Decision awaited', 'On Hold'),
            $this->s('Decision received and client advised', 'Completed', ['granted', 'refused']),
        ]];

        // Unitary patent: request for unitary effect after the European patent is granted.
        $up = [
            $this->s('Instructions received, European grant and its mention in the Patent Bulletin noted', 'Open'),
            $this->s('Request deadline verified (1 month from the mention of the grant; an attorney confirms)'),
            $this->s('Eligibility checked (same set of contracting states for all designations, language of the proceedings)'),
            $this->s('Translation prepared if required'),
            $this->s('Client approval and fee authority'),
            $this->s('Request for unitary effect filed at the EPO', 'In Progress', ['application_filed']),
            $this->s('Unitary effect registered', 'Granted', ['granted']),
            $this->s('Renewal fees to the EPO scheduled (renewal service takes over)', 'Completed'),
        ];
        $out[] = ['UP', 'NPV', 'UP unitary effect request (EPO)', $up];
        $out[] = ['UP', 'CPT', 'UP unitary effect request (EPO)', $up];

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
                'effective_from' => '2026-12-06', 'is_active' => false,
                'notes' => 'Draft. Review, then approve (a second person) to replace the "Other offices" workflow for new cases.',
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
