<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Draft workflows for Chile (INAPI), Colombia (SIC), Peru (INDECOPI) and Argentina (INPI): national filing (NPV), office action
 * response (OAR), grant (GRT), appeal (APL), appeal response (APR) and a request-for-examination workflow (EXR) for
 * Colombia, Peru and Argentina. Stored inactive like 2026_12_31_000004: a second super admin or partner approves each.
 *
 * Period written into a stage name: Argentina 18 months from filing to request examination (one law-firm filing guide;
 * an attorney must confirm). Chile has no EXR workflow: INAPI asks for the examination fee after the opposition period
 * (60 working days per one secondary source) rather than for a request. Colombia and Peru are given an EXR workflow without
 * a period because no source for the period was found; whether a separate request exists must be confirmed. Colombia's PCT
 * entry is 31 months (not 30) per WIPO, which is why entry periods stay with the WIPO table. Appeal periods are left out.
 */
return new class extends Migration
{
    private const VERSION = 'LIB-9';

    private function s(string $name, ?string $status = 'In Progress', ?array $events = null): array
    {
        return [$name, $status, $events];
    }

    private function library(): array
    {
        // code => [office, translation language|null, agent stage, appeal body, examination request period]
        $offices = [
            'CL' => ['INAPI Chile', 'Spanish', 'Chilean agent appointed and power of attorney collected', 'INAPI appeal, then the courts', null, ''],
            'CO' => ['SIC Colombia', 'Spanish', 'Colombian agent appointed and power of attorney collected', 'SIC appeal, then the administrative courts', '', ''],
            'PE' => ['INDECOPI', 'Spanish', 'Peruvian agent appointed and power of attorney collected', 'INDECOPI appeal, then the courts', '', ''],
            'AR' => ['INPI Argentina', 'Spanish', 'Argentine agent appointed and power of attorney collected', 'INPI appeal, then the courts', ' (18 months from filing)', ''],
        ];

        $out = [];
        foreach ($offices as $code => [$office, $lang, $agent, $appealBody, $period, $grantPeriod]) {
            $examines = $period !== null;
            $period = (string) $period;
            $filing = [
                $this->s('Instructions, priority / PCT details and fee authority received', 'Open'),
                $this->s('Entry deadline verified against the WIPO national-phase table'),
                $this->s($agent),
            ];
            if ($lang) {
                $filing[] = $this->s("Translation into {$lang} prepared");
            }
            array_push($filing,
                $this->s('Application, claims and forms prepared'),
                $this->s('Client approval of filing'),
                $this->s("Filed at {$office}, fees paid", 'In Progress', ['national_phase_entered', 'application_filed']),
                $this->s('Filing receipt and application number recorded'),
                $this->s('Formalities check and replies'),
                $this->s('Publication monitored', 'In Progress', ['published']),
            );
            if ($examines) {
                $filing[] = $this->s("Examination requested{$period}", 'In Progress', ['rfe_filed']);
            }
            $filing[] = $this->s('Examination report / office action received and reported to the client', 'In Progress', ['fer_received', 'search_report_received']);
            $filing[] = $this->s('Response and amendments filed', 'In Progress', ['response_filed']);
            $filing[] = $this->s('Allowance / grant decision received', 'In Progress', ['acceptance_received']);
            $filing[] = $this->s("Grant fees paid{$grantPeriod}", 'In Progress', ['grant_fee_paid']);
            $filing[] = $this->s('Patent granted, certificate recorded', 'Granted', ['granted']);
            $filing[] = $this->s('Annual fee schedule set (renewal service takes over)', 'Completed');
            $out[] = [$code, 'NPV', "{$code} national filing ({$office})", $filing];

            $out[] = [$code, 'OAR', "{$code} office action response ({$office})", [
                $this->s("Action from {$office} received and response deadline docketed", 'Open', ['fer_received']),
                $this->s('Objections analysed'),
                $this->s('Response strategy agreed with the client'),
                $this->s('Amendments and arguments drafted'),
                $this->s('Internal review'),
                $this->s('Client approval'),
                $this->s('Response filed', 'In Progress', ['response_filed']),
                $this->s('Awaiting the office', 'On Hold'),
                $this->s('Decision / acceptance recorded', 'Completed', ['acceptance_received', 'granted']),
            ]];

            if ($examines) {
                $out[] = [$code, 'EXR', "{$code} examination request ({$office})", [
                    $this->s("Instructions received and request deadline verified{$period}", 'Open'),
                    $this->s('Client approval and fee authority'),
                    $this->s("Examination request filed at {$office}, fee paid", 'In Progress', ['rfe_filed']),
                    $this->s('Request recorded, examination awaited', 'Completed'),
                ]];
            }

            $out[] = [$code, 'GRT', "{$code} grant ({$office})", [
                $this->s("Allowance or grant notice from {$office} expected, instructions confirmed", 'Open'),
                $this->s('Allowance / grant decision received', 'In Progress', ['acceptance_received']),
                $this->s('Client approval of the grant fees'),
                $this->s("Grant fees paid{$grantPeriod}", 'In Progress', ['grant_fee_paid']),
                $this->s('Patent granted, certificate recorded', 'Granted', ['granted']),
                $this->s('Certificate and grant details sent to the client'),
                $this->s('Annual fee schedule set (renewal service takes over)', 'Completed'),
            ]];

            $out[] = [$code, 'APL', "{$code} appeal ({$appealBody})", [
                $this->s('Refusal / decision received and appeal deadline docketed', 'Open', ['refused']),
                $this->s('Grounds analysed and options advised to the client'),
                $this->s("Client instructions and fee authority for the appeal ({$appealBody})"),
                $this->s('Appeal and grounds drafted'),
                $this->s('Internal review'),
                $this->s('Client approval'),
                $this->s('Appeal filed, fees paid', 'In Progress', ['appeal_filed']),
                $this->s('Further submissions and evidence filed', 'In Progress', ['response_filed']),
                $this->s('Hearing attended if one is held', 'In Progress', ['hearing_held']),
                $this->s('Decision awaited', 'On Hold'),
                $this->s('Decision received and client advised', 'Completed', ['granted', 'refused']),
            ]];
            $out[] = [$code, 'APR', "{$code} appeal response ({$appealBody})", [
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
        }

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
